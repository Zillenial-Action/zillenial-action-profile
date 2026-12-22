<?php

namespace Tests\Feature;

use App\Exceptions\CheckoutRejectedException;
use App\Models\Customer;
use App\Models\Event;
use App\Models\KodeVoucher;
use App\Models\Payment;
use App\Models\Transaksi;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\MidtransService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class ChangePaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private KodeVoucher $voucher;

    private Payment $va;

    private Payment $qris;

    private Transaksi $lama;

    /** Midtrans palsu: mencatat pembatalan dan bisa diatur per test. */
    private MidtransService $midtrans;

    protected function setUp(): void
    {
        parent::setUp();

        $this->midtrans = new class extends MidtransService
        {
            /** @var array<int, string> */
            public array $cancelled = [];

            public string $cancelResult = MidtransService::CANCEL_DIBATALKAN;

            public ?\Closure $onCancel = null;

            public bool $chargeFails = false;

            public function __construct() {}

            public function charge(Transaksi $transaksi, Payment $payment): array
            {
                if ($this->chargeFails) {
                    throw new RuntimeException('Midtrans menolak.');
                }

                return $payment->midtrans_payment_type === 'qris'
                    ? ['qr_url' => 'https://midtrans.test/qr/'.$transaksi->invoice]
                    : ['bank' => 'bni', 'va_number' => '9881234567'];
            }

            public function paymentStatus(string $invoice): ?string
            {
                return 'Failed';
            }

            public function cancelCharge(string $invoice): string
            {
                $this->cancelled[] = $invoice;
                if ($this->onCancel) {
                    ($this->onCancel)($invoice);
                }

                return $this->cancelResult;
            }
        };
        $this->app->instance(MidtransService::class, $this->midtrans);

        $this->event = Event::factory()->create([
            'slug' => 'social-trip', 'status' => true, 'jumlah_tiket' => 10, 'harga' => 549000,
        ]);
        $this->voucher = KodeVoucher::factory()->create([
            'id_event' => $this->event->id, 'kode' => 'SOCIALTRIP', 'nilai_diskon' => 150000, 'kuota' => 5,
        ]);
        $this->va = Payment::factory()->create([
            'status' => true, 'type' => 'midtrans', 'midtrans_payment_type' => 'bank_transfer', 'midtrans_bank' => 'bni',
            'biaya_layanan_tipe' => 'fixed', 'biaya_layanan_nilai' => 4400,
        ]);
        $this->qris = Payment::factory()->create([
            'status' => true, 'type' => 'midtrans', 'midtrans_payment_type' => 'qris',
            'biaya_layanan_tipe' => 'percent', 'biaya_layanan_nilai' => 0.7,
        ]);

        $this->checkout()->assertOk();
        $this->lama = Transaksi::firstOrFail();
    }

    private function checkout(): TestResponse
    {
        return $this->postJson('/api/checkout', [
            'event_slug' => 'social-trip',
            'jumlah_tiket' => 1,
            'payment_method_id' => $this->va->id,
            'voucher_code' => 'SOCIALTRIP',
            'pengunjung' => [
                ['name' => 'Budi Santoso', 'telepon' => '81234567890', 'email' => 'budi@gmail.com', 'domisili' => 'Bandung'],
            ],
        ]);
    }

    private function change(?string $token = null, ?int $paymentId = null): TestResponse
    {
        return $this->postJson("/api/transaksi/{$this->lama->invoice}/payment-method", [
            'token' => $token ?? $this->lama->public_token,
            'payment_method_id' => $paymentId ?? $this->qris->id,
        ]);
    }

    private function assertReserved(int $stok, int $digunakan): void
    {
        $this->assertSame([$stok, $digunakan], [$this->event->fresh()->jumlah_tiket, $this->voucher->fresh()->digunakan]);
    }

    private function assertLamaMasihBerlaku(): void
    {
        $this->assertSame('Pending', $this->lama->fresh()->status_pembayaran);
        $this->assertSame(1, Transaksi::where('status_pembayaran', 'Pending')->count());
        $this->assertReserved(9, 1);
    }

    /** Meniru webhook "cancel" yang tiba sebelum penggantian selesai. */
    private function releaseLama(): void
    {
        DB::transaction(function () {
            $fresh = $this->lama->fresh();
            app(CheckoutService::class)->releaseReservation($fresh);
            $fresh->update(['status_pembayaran' => 'Failed']);
        });
    }

    public function test_order_moves_to_the_new_method_without_touching_stock_or_quota(): void
    {
        $this->lama->update(['utm_source' => 'ig', 'komisi_fundraiser' => 5000]);

        $response = $this->change()->assertOk()->assertJsonPath('payment_channel', 'qris');

        $baru = Transaksi::where('invoice', $response->json('order_id'))->firstOrFail();
        $this->assertNotSame($this->lama->invoice, $baru->invoice);
        $this->assertNotSame($this->lama->public_token, $baru->public_token);
        $this->assertSame($baru->public_token, $response->json('access_token'));
        $this->assertSame('Pending', $baru->status_pembayaran);
        // 399.000 x 0,7% = 2.793
        $this->assertSame([399000, 2793, 401793], [$baru->subtotal, $baru->biaya_layanan, $baru->total_pembayaran]);
        $this->assertSame($this->lama->pengunjung_data, $baru->pengunjung_data);
        $this->assertSame([$this->voucher->id, 'budi@gmail.com', 'ig', 5000], [$baru->id_voucher, $baru->email, $baru->utm_source, $baru->komisi_fundraiser]);

        $this->assertSame('Failed', $this->lama->fresh()->status_pembayaran);
        $this->assertSame([$this->lama->invoice], $this->midtrans->cancelled);
        $this->assertReserved(9, 1);
    }

    public function test_expiry_of_the_replacement_releases_the_reservation_once(): void
    {
        $this->change()->assertOk();
        Transaksi::where('status_pembayaran', 'Pending')->update(['payment_instructions' => ['expiry_time' => now()->subHour()->toDateTimeString()]]);

        $this->artisan('transaksi:expire-pending')->assertSuccessful();

        $this->assertReserved(10, 0);
    }

    public function test_only_the_order_token_proves_ownership(): void
    {
        $this->change('token-orang-lain')->assertNotFound();
        $this->postJson("/api/transaksi/{$this->lama->invoice}/payment-method", ['payment_method_id' => $this->qris->id])
            ->assertUnprocessable();

        // Transaksi lama tanpa token tidak boleh diubah siapa pun.
        Transaksi::query()->update(['public_token' => null]);
        $this->change('apa-saja')->assertNotFound();

        $this->assertSame([], $this->midtrans->cancelled);
        $this->assertLamaMasihBerlaku();
    }

    public function test_failed_charge_keeps_the_current_order(): void
    {
        $this->midtrans->chargeFails = true;

        $this->change()->assertStatus(409)
            ->assertJsonPath('message', 'Metode pembayaran ini sedang bermasalah. Pesananmu yang sekarang masih berlaku, atau pilih metode lain.');

        $this->assertNotContains($this->lama->invoice, $this->midtrans->cancelled);
        $this->assertLamaMasihBerlaku();
        $this->assertSame(1, Transaksi::withTrashed()->count());
    }

    public function test_paid_order_cannot_be_changed(): void
    {
        $this->midtrans->cancelResult = MidtransService::CANCEL_LUNAS;

        $this->change()->assertStatus(409)
            ->assertJsonPath('message', 'Pembayaran pesanan ini sudah diterima, jadi metodenya tidak bisa diganti.');

        // Tagihan pengganti ikut dibatalkan supaya tidak bisa terbayar dua kali.
        $this->assertCount(2, $this->midtrans->cancelled);
        $this->assertLamaMasihBerlaku();

        $this->lama->update(['status_pembayaran' => 'Success']);
        $this->change()->assertStatus(409);
        $this->assertSame('Success', $this->lama->fresh()->status_pembayaran);
    }

    public function test_settlement_arriving_during_the_change_wins(): void
    {
        $this->midtrans->onCancel = fn () => $this->lama->fresh()->update(['status_pembayaran' => 'Success']);

        $this->change()->assertStatus(409);

        $this->assertSame('Success', $this->lama->fresh()->status_pembayaran);
        $this->assertSame(0, Transaksi::where('status_pembayaran', 'Pending')->count());
        $this->assertReserved(9, 1);
    }

    public function test_unconfirmed_cancellation_keeps_the_current_order(): void
    {
        $this->midtrans->cancelResult = MidtransService::CANCEL_GAGAL;
        $this->lama->update(['meta_tracking' => ['ip' => '1.2.3.4', 'user_agent' => 'UA']]);

        $this->change()->assertStatus(409);

        $this->assertLamaMasihBerlaku();
        // Tagihan pengganti mungkin masih bisa dibayar, jadi barisnya tetap ada untuk webhook, tanpa IP.
        $this->assertNull(Transaksi::where('status_pembayaran', 'Failed')->sole()->meta_tracking);
    }

    public function test_cancel_webhook_arriving_first_does_not_lose_the_reservation(): void
    {
        $this->midtrans->onCancel = fn () => $this->releaseLama();

        $this->change()->assertOk();

        $this->assertSame(1, Transaksi::where('status_pembayaran', 'Pending')->count());
        $this->assertReserved(9, 1);
    }

    public function test_replacement_is_dropped_when_the_released_stock_is_gone(): void
    {
        $this->midtrans->onCancel = function (string $invoice) {
            if ($invoice === $this->lama->invoice) {
                $this->releaseLama();
                $this->event->fresh()->update(['jumlah_tiket' => 0]);
            }
        };

        $this->change()->assertStatus(409)
            ->assertJsonPath('message', 'Pesanan lama sudah dibatalkan, tetapi penggantinya gagal dibuat. Silakan buat pesanan baru.');

        $this->assertSame(0, Transaksi::where('status_pembayaran', 'Pending')->count());
        $this->assertReserved(0, 0);
    }

    public function test_repeated_request_returns_the_same_replacement(): void
    {
        $first = $this->change()->assertOk();

        $this->change()->assertOk()
            ->assertJsonPath('order_id', $first->json('order_id'))
            ->assertJsonPath('access_token', $first->json('access_token'));

        $this->assertSame(2, Transaksi::count());
        $this->assertReserved(9, 1);
    }

    public function test_concurrent_request_is_rejected(): void
    {
        $lock = Cache::lock('ganti-metode:'.$this->lama->id, 60);
        $this->assertTrue($lock->get());

        $this->change()->assertStatus(409)->assertJsonPath('message', 'Permintaan sebelumnya masih diproses. Tunggu sebentar.')
            ->assertJsonPath('code', 'in_progress');
        $this->assertLamaMasihBerlaku();

        $lock->release();
        $this->change()->assertOk();
    }

    public function test_unavailable_or_current_method_is_rejected(): void
    {
        $this->change(paymentId: $this->va->id)->assertStatus(409);

        $this->qris->update(['status' => false]);
        $this->change()->assertUnprocessable();

        $snap = Payment::factory()->create(['status' => true, 'type' => 'midtrans', 'midtrans_payment_type' => null]);
        $this->change(paymentId: $snap->id)->assertStatus(409);

        $this->assertSame([], $this->midtrans->cancelled);
        $this->assertLamaMasihBerlaku();
    }

    public function test_external_voucher_is_not_redeemed_again(): void
    {
        Http::fake();
        $this->voucher->update(['is_external' => true]);

        $this->change()->assertOk();

        Http::assertNothingSent();
        $this->assertReserved(9, 1);
    }

    public function test_replacement_can_be_paid(): void
    {
        $invoice = $this->change()->assertOk()->json('order_id');

        config(['midtrans.server_key' => 'server-test-key']);
        $this->postJson('/midtrans/notification', [
            'order_id' => $invoice, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
            'gross_amount' => '401793.00', 'status_code' => '200',
            'signature_key' => hash('sha512', $invoice.'200401793.00server-test-key'),
        ])->assertOk();

        $baru = Transaksi::where('invoice', $invoice)->firstOrFail();
        $this->assertSame('Success', $baru->status_pembayaran);
        $this->assertSame(1, $baru->volunteers()->count());
        $this->assertReserved(9, 1);
    }

    public function test_second_replacement_is_refused_even_without_the_lock(): void
    {
        $service = app(CheckoutService::class);
        $salinan = $this->lama->fresh();

        $service->changePaymentMethod($this->lama->fresh(), $this->qris);

        try {
            $service->changePaymentMethod($salinan, $this->qris);
            $this->fail('Penggantian kedua seharusnya ditolak.');
        } catch (CheckoutRejectedException $e) {
            $this->assertSame('Metode pembayaran pesanan ini sudah diganti.', $e->getMessage());
        }

        $this->assertSame(2, Transaksi::count());
        $this->assertReserved(9, 1);
    }

    public function test_replacement_is_dropped_when_the_voucher_was_taken_by_another_order(): void
    {
        $this->midtrans->onCancel = function (string $invoice) {
            if ($invoice === $this->lama->invoice) {
                $this->releaseLama();
                $this->checkout()->assertOk();
            }
        };

        $this->change()->assertStatus(409);

        $this->assertSame(1, Transaksi::where('status_pembayaran', 'Pending')->count());
        $this->assertReserved(9, 1);
    }

    public function test_order_cannot_be_held_forever_by_switching_back_and_forth(): void
    {
        $this->travel(40)->minutes();
        $baru = Transaksi::where('invoice', $this->change()->assertOk()->json('order_id'))->firstOrFail();

        $this->travel(21)->minutes();
        $this->postJson("/api/transaksi/{$baru->invoice}/payment-method", [
            'token' => $baru->public_token, 'payment_method_id' => $this->va->id,
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Batas waktu mengganti metode sudah lewat. Selesaikan pembayaran dengan metode yang sekarang.');

        $this->assertSame('Pending', $baru->fresh()->status_pembayaran);
    }

    public function test_expired_order_or_closed_event_cannot_be_changed(): void
    {
        $instruksi = $this->lama->payment_instructions;
        $this->lama->update(['payment_instructions' => $instruksi + ['expiry_time' => now()->subMinute()->toDateTimeString()]]);
        $this->change()->assertStatus(409)
            ->assertJsonPath('message', 'Waktu pembayaran pesanan ini sudah habis. Silakan buat pesanan baru.');

        $this->lama->update(['payment_instructions' => $instruksi + ['expiry_time' => now()->addMinute()->toDateTimeString()]]);
        $this->event->update(['status' => false]);
        $this->change()->assertStatus(409)
            ->assertJsonPath('message', 'Event ini sudah ditutup, jadi metode pembayarannya tidak bisa diganti.');

        $this->assertSame([], $this->midtrans->cancelled);
        $this->assertLamaMasihBerlaku();
    }

    public function test_tracking_for_the_purchase_event_moves_to_the_replacement(): void
    {
        $tracking = ['ip' => '1.2.3.4', 'user_agent' => 'UA', 'fbp' => 'fb.1.2.3'];
        $this->lama->update(['meta_tracking' => $tracking]);

        $this->change()->assertOk();

        $this->assertNull($this->lama->fresh()->meta_tracking);
        $this->assertEquals($tracking, Transaksi::where('status_pembayaran', 'Pending')->sole()->meta_tracking);
    }

    public function test_status_of_a_replaced_order_points_to_the_latest_replacement(): void
    {
        $url = "/api/transaksi/{$this->lama->invoice}?token=";
        $this->getJson($url.$this->lama->public_token)->assertOk()
            ->assertJsonPath('data.pengganti', null)->assertJsonPath('data.hasil_ganti_metode', false);

        $kedua = $this->change()->assertOk();
        $ketiga = $this->postJson("/api/transaksi/{$kedua->json('order_id')}/payment-method", [
            'token' => $kedua->json('access_token'), 'payment_method_id' => $this->va->id,
        ])->assertOk();

        $this->getJson($url.$this->lama->public_token)->assertOk()->assertJsonPath('data.pengganti', [
            'order_id' => $ketiga->json('order_id'), 'access_token' => $ketiga->json('access_token'),
        ]);
        $this->getJson("/api/transaksi/{$ketiga->json('order_id')}?token={$ketiga->json('access_token')}")->assertOk()
            ->assertJsonPath('data.pengganti', null)->assertJsonPath('data.hasil_ganti_metode', true);
        $this->getJson($url.'salah')->assertForbidden()->assertJsonMissing(['access_token' => $ketiga->json('access_token')]);
    }

    public function test_replaced_order_is_not_counted_as_a_failed_order(): void
    {
        $customer = Customer::factory()->create();
        $this->lama->update(['utm_source' => 'ig', 'id_customer' => $customer->id]);
        $invoice = $this->change()->assertOk()->json('order_id');

        $this->actingAs($customer, 'customer')->getJson('/api/account/orders')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.invoice', $invoice);

        $this->actingAs(User::factory()->admin()->create());
        $this->assertEquals(1, $this->get(route('utm.index'))->assertOk()->viewData('total')->transaksi);
        $dashboard = $this->get(route('dashboard'))->assertOk();
        $this->assertSame(1, $dashboard->viewData('stats')['transaksi_total']);
        $this->assertSame([$invoice], $dashboard->viewData('recent')->pluck('invoice')->all());

        // Admin tetap bisa menemukan nomor lama, dengan keterangan penggantinya.
        $this->get(route('transaksi.index'))->assertOk()
            ->assertSee($this->lama->invoice)->assertSee("Ganti metode, lanjut ke {$invoice}");

        // Bila pembayaran pesanan lama ternyata masuk, ia kembali dihitung.
        $this->lama->fresh()->update(['status_pembayaran' => 'Success']);
        $this->assertEquals(2, $this->get(route('utm.index'))->viewData('total')->transaksi);
    }

    public function test_voucher_rejection_is_marked_for_the_frontend(): void
    {
        $this->checkout()->assertStatus(409)->assertJsonPath('code', 'voucher_pending');
    }

    public function test_status_exposes_the_current_method(): void
    {
        $this->getJson("/api/transaksi/{$this->lama->invoice}?token={$this->lama->public_token}")
            ->assertOk()
            ->assertJsonPath('data.payment_method_id', $this->va->id);
    }
}
