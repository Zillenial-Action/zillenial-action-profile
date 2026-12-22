<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\KodeVoucher;
use App\Models\Payment;
use App\Models\Transaksi;
use App\Services\CheckoutService;
use App\Services\MidtransService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class CheckoutVoucherReuseTest extends TestCase
{
    use RefreshDatabase;

    private const PESAN_PENDING = 'Masih ada pesanan belum dibayar dengan voucher ini. Selesaikan pembayarannya, atau coba lagi setelah pesanan itu otomatis dibatalkan.';

    private Event $event;

    private KodeVoucher $voucher;

    private Payment $payment;

    /** @var array<int, array{level: string, message: string}> */
    private array $logs = [];

    /** @var array<int, array<string, mixed>> */
    private array $logContexts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeMidtrans(fn () => ['qr_url' => 'https://midtrans.test/qr']);

        $this->event = Event::factory()->create([
            'slug' => 'social-trip', 'status' => true, 'jumlah_tiket' => 10, 'harga' => 549000,
        ]);
        $this->voucher = KodeVoucher::factory()->create([
            'id_event' => $this->event->id, 'kode' => 'SOCIALTRIP', 'nilai_diskon' => 150000, 'kuota' => 5,
        ]);
        $this->payment = Payment::factory()->create([
            'status' => true, 'type' => 'midtrans', 'midtrans_payment_type' => 'qris',
        ]);

        EventFacade::listen(MessageLogged::class, function (MessageLogged $log) {
            $this->logs[] = ['level' => $log->level, 'message' => $log->message];
            $this->logContexts[] = $log->context;
        });
    }

    private function fakeMidtrans(\Closure $charge): void
    {
        $this->app->instance(MidtransService::class, new class($charge) extends MidtransService
        {
            public function __construct(private \Closure $fake) {}

            public function charge(Transaksi $transaksi, Payment $payment): array
            {
                return ($this->fake)();
            }
        });
    }

    private function checkout(string $email = 'budi@gmail.com', string $voucherCode = 'SOCIALTRIP'): TestResponse
    {
        return $this->postJson('/api/checkout', [
            'event_slug' => 'social-trip',
            'jumlah_tiket' => 1,
            'payment_method_id' => $this->payment->id,
            'voucher_code' => $voucherCode,
            'pengunjung' => [
                ['name' => 'Budi Santoso', 'telepon' => '81234567890', 'email' => $email, 'domisili' => 'Bandung'],
            ],
        ]);
    }

    private function logCount(string $level): int
    {
        return count(array_filter($this->logs, fn (array $log) => $log['level'] === $level));
    }

    public function test_pending_order_explains_why_voucher_is_locked(): void
    {
        $this->checkout()->assertOk();
        $this->logs = [];

        $this->checkout()
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'message' => self::PESAN_PENDING, 'code' => 'voucher_pending']);

        $this->assertDatabaseCount('transaksis', 1);
        $this->assertSame(9, $this->event->fresh()->jumlah_tiket);
        $this->assertSame(1, $this->voucher->fresh()->digunakan);
    }

    public function test_pending_order_message_wins_when_it_holds_the_last_quota(): void
    {
        $this->voucher->update(['kuota' => 1]);
        $this->checkout()->assertOk();

        $this->checkout()->assertStatus(409)->assertJsonPath('message', self::PESAN_PENDING);

        $this->checkout('sari@gmail.com')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Kuota voucher tidak mencukupi. Tersisa 0 kuota, dibutuhkan 1.');
    }

    public function test_external_voucher_message_does_not_suggest_retrying(): void
    {
        $this->voucher->update(['is_external' => true, 'kuota' => 1, 'digunakan' => 1]);
        Transaksi::factory()->create([
            'id_event' => $this->event->id, 'id_voucher' => $this->voucher->id,
            'email' => 'budi@gmail.com', 'status_pembayaran' => 'Pending',
        ]);

        $this->checkout()
            ->assertStatus(409)
            ->assertJsonPath('message', 'Masih ada pesanan belum dibayar dengan voucher ini. Selesaikan pembayarannya.');
    }

    public function test_voucher_code_cannot_forge_log_entries(): void
    {
        $this->event->update(['status' => false]);

        $this->checkout(voucherCode: "A\n[2026-12-17 00:00:00] production.ERROR: palsu")->assertStatus(409);

        $this->assertSame('A2026-12-17000000productionERRORpalsu', end($this->logContexts)['voucher_code']);
    }

    public function test_rejection_is_logged_once_as_info(): void
    {
        $this->checkout()->assertOk();
        $this->logs = [];

        $this->checkout()->assertStatus(409);

        $this->assertSame([['level' => 'info', 'message' => 'API checkout ditolak']], $this->logs);
    }

    public function test_paid_order_still_blocks_voucher_even_with_newer_pending(): void
    {
        $this->checkout()->assertOk();
        Transaksi::query()->update(['status_pembayaran' => 'Success']);
        Transaksi::factory()->create([
            'id_event' => $this->event->id, 'id_voucher' => $this->voucher->id,
            'email' => 'budi@gmail.com', 'status_pembayaran' => 'Pending',
        ]);

        $this->checkout()
            ->assertStatus(409)
            ->assertJsonPath('message', 'Voucher ini sudah pernah digunakan oleh email budi@gmail.com.');
    }

    public function test_voucher_can_be_used_again_after_order_expires(): void
    {
        $this->checkout()->assertOk();
        $transaksi = Transaksi::firstOrFail();
        DB::transaction(function () use ($transaksi) {
            app(CheckoutService::class)->releaseReservation($transaksi);
            $transaksi->update(['status_pembayaran' => 'Failed']);
        });

        $this->checkout()->assertOk();

        $this->assertSame(9, $this->event->fresh()->jumlah_tiket);
        $this->assertSame(1, $this->voucher->fresh()->digunakan);
    }

    public function test_other_email_is_not_blocked_by_pending_order(): void
    {
        $this->checkout()->assertOk();

        $this->checkout('sari@gmail.com')->assertOk();
    }

    public function test_system_failure_is_still_logged_as_error(): void
    {
        $this->fakeMidtrans(fn () => throw new RuntimeException('Midtrans unavailable.'));

        $this->checkout()->assertStatus(409);

        $this->assertGreaterThan(0, $this->logCount('error'));
    }

    public function test_database_failure_is_logged_as_error_and_restores_stock(): void
    {
        Transaksi::creating(fn () => throw new RuntimeException('DB rusak.'));

        $this->checkout()->assertStatus(409);

        $this->assertSame([
            ['level' => 'error', 'message' => 'Checkout process gagal (fase DB): DB rusak.'],
            ['level' => 'error', 'message' => 'API checkout failed'],
        ], $this->logs);
        $this->assertSame(10, $this->event->fresh()->jumlah_tiket);
        $this->assertSame(0, $this->voucher->fresh()->digunakan);
    }

    public function test_portal_rejection_is_logged_once_as_info(): void
    {
        Payment::factory()->create(['status' => true, 'type' => 'midtrans', 'midtrans_payment_type' => null]);
        Transaksi::factory()->create([
            'id_event' => $this->event->id, 'id_voucher' => $this->voucher->id,
            'email' => 'budi@gmail.com', 'status_pembayaran' => 'Pending',
        ]);
        $this->logs = [];

        $this->post('/transaksi/post/social-trip', [
            'jumlah_tiket' => 1,
            'voucher_code' => 'SOCIALTRIP',
            'pengunjung' => [['name' => 'Budi Santoso', 'telepon' => '81234567890', 'email' => 'budi@gmail.com']],
        ])->assertRedirect()->assertSessionHas('error', self::PESAN_PENDING);

        $this->assertSame([['level' => 'info', 'message' => 'Checkout portal ditolak']], $this->logs);
    }
}
