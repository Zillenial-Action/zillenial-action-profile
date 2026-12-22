<?php

namespace Tests\Feature;

use App\Mail\SendTicket;
use App\Models\Event;
use App\Models\KodeVoucher;
use App\Models\Transaksi;
use App\Services\CheckoutService;
use App\Services\MidtransService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ExpirePendingTransaksiTest extends TestCase
{
    use RefreshDatabase;

    /** Midtrans palsu: menjawab status per invoice dan mencatat invoice yang ditanyakan. */
    private MidtransService $midtrans;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->midtrans = new class extends MidtransService
        {
            /** @var array<int, string> */
            public array $asked = [];

            /** @var array<string, string|\Closure|null> */
            public array $statuses = [];

            public function __construct() {}

            public function paymentStatus(string $invoice): ?string
            {
                $this->asked[] = $invoice;
                $status = array_key_exists($invoice, $this->statuses) ? $this->statuses[$invoice] : 'Failed';

                return $status instanceof \Closure ? $status() : $status;
            }
        };
        $this->app->instance(MidtransService::class, $this->midtrans);
    }

    /** Pesanan 2 tiket yang batas bayarnya sudah lewat; stok event tersisa 8. */
    private function overdue(?Event $event = null): Transaksi
    {
        return Transaksi::factory()->create([
            'id_event' => ($event ?? Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]))->id,
            'id_voucher' => null,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
            'tanggal_pembayaran' => null,
            'payment_instructions' => ['expiry_time' => now()->subMinutes(20)->format('Y-m-d H:i:s')],
            'pengunjung_data' => [
                ['name' => 'Budi', 'email' => 'budi@gmail.com', 'telepon' => '+6281234567890'],
            ],
        ]);
    }

    public function test_order_paid_without_a_webhook_becomes_success_once(): void
    {
        config(['midtrans.server_key' => 'server-test-key']);
        $order = $this->overdue();
        $this->midtrans->statuses[$order->invoice] = 'Success';

        $this->artisan('transaksi:expire-pending')->assertSuccessful();
        $this->artisan('transaksi:expire-pending')->assertSuccessful();
        // Notifikasi yang ternyata hanya terlambat.
        $this->postJson('/midtrans/notification', [
            'order_id' => $order->invoice,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '100000.00',
            'signature_key' => hash('sha512', $order->invoice.'200100000.00server-test-key'),
        ])->assertOk();

        $order->refresh();
        $this->assertSame('Success', $order->status_pembayaran);
        $this->assertNotNull($order->tanggal_pembayaran);
        $this->assertSame(8, $order->event->jumlah_tiket, 'Stok pesanan lunas tidak boleh dilepas.');
        $this->assertSame(1, $order->volunteers()->count());
        Mail::assertQueuedCount(1);
        Mail::assertQueued(SendTicket::class, fn (SendTicket $mail) => $mail->hasTo('budi@gmail.com')
            && $mail->ticketUrl === config('app.url').'/tiket/'.$order->invoice.'?token='.$order->public_token);
    }

    #[TestWith([null])]
    #[TestWith(['Pending'])]
    public function test_order_is_kept_until_midtrans_is_certain(?string $status): void
    {
        $order = $this->overdue();
        $this->midtrans->statuses[$order->invoice] = $status;

        $this->artisan('transaksi:expire-pending')->assertSuccessful();
        $this->assertSame('Pending', $order->fresh()->status_pembayaran);
        $this->assertSame(8, $order->event->fresh()->jumlah_tiket);

        $this->midtrans->statuses[$order->invoice] = 'Failed';
        $this->artisan('transaksi:expire-pending')->assertSuccessful();
        $this->assertSame('Failed', $order->fresh()->status_pembayaran);
        $this->assertSame(10, $order->event->fresh()->jumlah_tiket);
    }

    public function test_one_broken_order_does_not_stop_the_others(): void
    {
        $broken = $this->overdue();
        $normal = $this->overdue();
        $this->midtrans->statuses[$broken->invoice] = fn () => throw new \RuntimeException('Rusak.');

        $this->artisan('transaksi:expire-pending')->assertSuccessful();

        $this->assertSame('Pending', $broken->fresh()->status_pembayaran);
        $this->assertSame('Failed', $normal->fresh()->status_pembayaran);
    }

    public function test_failed_save_keeps_the_order_and_logs_no_personal_data(): void
    {
        $order = $this->overdue();
        $this->midtrans->statuses[$order->invoice] = 'Success';
        $this->partialMock(CheckoutService::class, function ($mock) {
            $mock->shouldReceive('materializeVolunteers')->andThrow(
                new QueryException('mysql', 'insert into volunteers values (?)', ['budi@gmail.com'], new \RuntimeException('Gagal.'))
            );
        });
        $log = Log::spy();

        $this->artisan('transaksi:expire-pending')->assertSuccessful();

        $this->assertSame('Pending', $order->fresh()->status_pembayaran);
        Mail::assertNothingQueued();
        $log->shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context) => $context['invoice'] === $order->invoice
                && $context['error'] === QueryException::class
                && ! str_contains((string) json_encode($context), 'budi@gmail.com')
        );
    }

    public function test_schedule_lock_does_not_outlive_the_next_run(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'transaksi:expire-pending'));

        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(15, $event->expiresAt);
    }

    public function test_webhook_arriving_during_the_check_is_not_overwritten(): void
    {
        $order = $this->overdue();
        $this->midtrans->statuses[$order->invoice] = function () use ($order) {
            $order->fresh()->update(['status_pembayaran' => 'Success']);

            return 'Failed';
        };

        $this->artisan('transaksi:expire-pending')->assertSuccessful();

        $this->assertSame('Success', $order->fresh()->status_pembayaran);
        $this->assertSame(8, $order->event->fresh()->jumlah_tiket);
    }

    public function test_run_stops_when_midtrans_is_too_slow(): void
    {
        $this->freezeTime();
        $first = $this->overdue();
        $second = $this->overdue();
        $this->midtrans->statuses[$first->invoice] = function () {
            $this->travel(11)->minutes();

            return null;
        };

        $this->artisan('transaksi:expire-pending')->assertSuccessful();

        $this->assertSame([$first->invoice], $this->midtrans->asked);
        $this->assertSame('Pending', $second->fresh()->status_pembayaran);
    }

    public function test_expires_stale_pending_and_restores_stock_and_voucher(): void
    {
        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        $voucher = KodeVoucher::factory()->create([
            'id_event' => $event->id,
            'kuota' => 5,
            'digunakan' => 2,
        ]);

        $stale = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => $voucher->id,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
        ]);
        $stale->created_at = now()->subHours(30);
        $stale->save();

        $this->artisan('transaksi:expire-pending')->assertExitCode(0);

        $this->assertSame('Failed', $stale->fresh()->status_pembayaran);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_does_not_expire_recent_pending(): void
    {
        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        $recent = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => null,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
        ]);
        $recent->created_at = now()->subHour();
        $recent->save();

        $this->artisan('transaksi:expire-pending')->assertExitCode(0);

        $this->assertSame([], $this->midtrans->asked, 'Pesanan yang belum lewat batas tidak perlu ditanyakan.');
        $this->assertSame('Pending', $recent->fresh()->status_pembayaran);
        $this->assertSame(8, $event->fresh()->jumlah_tiket);
    }

    public function test_expires_short_channel_using_expiry_time_after_grace(): void
    {
        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        // QRIS baru dibuat 20 menit lalu, tapi expiry_time-nya 20 menit lalu (sudah lewat + grace 15 mnt).
        $qris = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => null,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
            'payment_instructions' => ['expiry_time' => now()->subMinutes(20)->format('Y-m-d H:i:s')],
        ]);
        $qris->created_at = now()->subMinutes(20);
        $qris->save();

        $this->artisan('transaksi:expire-pending')->assertExitCode(0);

        $this->assertSame('Failed', $qris->fresh()->status_pembayaran);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
    }

    public function test_does_not_expire_before_expiry_time_plus_grace(): void
    {
        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        // expiry_time baru saja lewat, tapi masih dalam grace period → jangan dilepas.
        $qris = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => null,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
            'payment_instructions' => ['expiry_time' => now()->subMinutes(2)->format('Y-m-d H:i:s')],
        ]);
        $qris->created_at = now()->subMinutes(17);
        $qris->save();

        $this->artisan('transaksi:expire-pending')->assertExitCode(0);

        $this->assertSame('Pending', $qris->fresh()->status_pembayaran);
        $this->assertSame(8, $event->fresh()->jumlah_tiket);
    }
}
