<?php

namespace Tests\Feature;

use App\Mail\SendTicket;
use App\Models\Event;
use App\Models\KodeVoucher;
use App\Models\Payment;
use App\Models\Transaksi;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MidtransNotificationReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function notify(string $invoice, string $transactionStatus, string $statusCode, string $gross): \Illuminate\Testing\TestResponse
    {
        $serverKey = 'server-test-key';
        config(['midtrans.server_key' => $serverKey]);

        $signature = hash('sha512', $invoice.$statusCode.$gross.$serverKey);

        return $this->postJson('/midtrans/notification', [
            'order_id' => $invoice,
            'transaction_status' => $transactionStatus,
            'status_code' => $statusCode,
            'gross_amount' => $gross,
            'signature_key' => $signature,
            'fraud_status' => 'accept',
        ]);
    }

    public function test_failed_notification_restores_ticket_stock_and_voucher_quota(): void
    {
        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        $voucher = KodeVoucher::factory()->create([
            'id_event' => $event->id,
            'kuota' => 5,
            'digunakan' => 2, // 2 sudah terpakai oleh transaksi ini
        ]);
        $transaksi = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => $voucher->id,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
        ]);

        $this->notify($transaksi->invoice, 'expire', '202', '100000.00')
            ->assertStatus(200);

        $this->assertSame('Failed', $transaksi->fresh()->status_pembayaran);
        $this->assertSame(10, $event->fresh()->jumlah_tiket, 'Stok tiket harus dikembalikan.');
        $this->assertSame(0, $voucher->fresh()->digunakan, 'Kuota voucher harus dikembalikan.');
    }

    public function test_failed_notification_is_idempotent_and_does_not_double_restore(): void
    {
        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        $transaksi = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => null,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
        ]);

        $this->notify($transaksi->invoice, 'expire', '202', '100000.00')->assertStatus(200);
        // Notifikasi kedua tidak boleh menambah stok lagi.
        $this->notify($transaksi->invoice, 'cancel', '202', '100000.00')->assertStatus(200);

        $this->assertSame(10, $event->fresh()->jumlah_tiket);
    }

    public function test_success_notification_marks_success_and_queues_ticket_email(): void
    {
        Mail::fake();

        $event = Event::factory()->create(['jumlah_tiket' => 8, 'status' => true]);
        $transaksi = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => null,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Pending',
            'pengunjung_data' => [
                ['name' => 'Budi', 'email' => 'budi@gmail.com', 'telepon' => '+6281234567890'],
            ],
        ]);

        $this->notify($transaksi->invoice, 'settlement', '200', '100000.00')
            ->assertStatus(200);

        $transaksi->refresh();
        $this->assertSame('Success', $transaksi->status_pembayaran);
        $this->assertNotNull($transaksi->tanggal_pembayaran);
        // Volunteer baru dibuat sekarang, setelah status Success.
        $this->assertSame(1, $transaksi->volunteers()->count());
        $this->assertDatabaseHas('volunteers', ['email' => 'budi@gmail.com']);
        // Stok TIDAK dikembalikan saat sukses.
        $this->assertSame(8, $event->fresh()->jumlah_tiket);
        Mail::assertQueued(SendTicket::class);
    }

    public function test_late_settlement_on_failed_transaction_reclaims_stock_and_voucher_quota(): void
    {
        Mail::fake();

        // Transaksi sudah di-expire: stok 10 & kuota voucher 0 sudah dikembalikan.
        $event = Event::factory()->create(['jumlah_tiket' => 10, 'status' => true]);
        $voucher = KodeVoucher::factory()->create([
            'id_event' => $event->id,
            'kuota' => 5,
            'digunakan' => 0,
        ]);
        $transaksi = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => $voucher->id,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Failed',
            'pengunjung_data' => [
                ['name' => 'Budi', 'email' => 'budi@gmail.com', 'telepon' => '+6281234567890'],
            ],
        ]);

        $this->notify($transaksi->invoice, 'settlement', '200', '100000.00')->assertStatus(200);

        $this->assertSame('Success', $transaksi->fresh()->status_pembayaran);
        $this->assertSame(8, $event->fresh()->jumlah_tiket, 'Stok tiket harus dipotong lagi.');
        $this->assertSame(2, $voucher->fresh()->digunakan, 'Kuota voucher harus dipakai lagi.');
        Mail::assertQueued(SendTicket::class);
    }

    public function test_late_settlement_without_stock_left_still_marks_success_without_partial_reclaim(): void
    {
        Mail::fake();

        // Stok cukup, tapi kuota voucher sudah habis dipakai transaksi lain.
        $event = Event::factory()->create(['jumlah_tiket' => 10, 'status' => true]);
        $voucher = KodeVoucher::factory()->create([
            'id_event' => $event->id,
            'kuota' => 5,
            'digunakan' => 5,
        ]);
        $transaksi = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => $voucher->id,
            'jumlah_tiket' => 2,
            'status_pembayaran' => 'Failed',
            'pengunjung_data' => [
                ['name' => 'Budi', 'email' => 'budi@gmail.com', 'telepon' => '+6281234567890'],
            ],
        ]);

        $this->notify($transaksi->invoice, 'settlement', '200', '100000.00')->assertStatus(200);

        // Uang sudah masuk: tetap Success, tapi stok tidak terpotong sebagian (savepoint di-rollback).
        $this->assertSame('Success', $transaksi->fresh()->status_pembayaran);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(5, $voucher->fresh()->digunakan);
    }

    #[TestWith(['settlement', '200', \RuntimeException::class])]
    #[TestWith(['settlement', '200', \TypeError::class])]
    #[TestWith(['expire', '202', \RuntimeException::class])]
    public function test_failure_on_our_side_asks_midtrans_to_retry(string $status, string $code, string $error): void
    {
        $transaksi = Transaksi::factory()->create([
            'id_event' => Event::factory()->create(['jumlah_tiket' => 8, 'status' => true])->id,
            'status_pembayaran' => 'Pending',
        ]);
        $this->mock(CheckoutService::class, function ($mock) use ($error) {
            $mock->shouldReceive('materializeVolunteers', 'releaseReservation')->andThrow(new $error('Gagal.'));
        });

        $this->notify($transaksi->invoice, $status, $code, '100000.00')->assertStatus(503);

        $this->assertSame('Pending', $transaksi->fresh()->status_pembayaran);
    }

    #[TestWith([['signature_key' => 'palsu']])]
    #[TestWith([['order_id' => ['x']]])]
    #[TestWith([['signature_key' => ['x']]])]
    public function test_invalid_notification_is_rejected_without_asking_for_more_retries(array $fields): void
    {
        $transaksi = Transaksi::factory()->create(['status_pembayaran' => 'Pending']);
        config(['midtrans.server_key' => 'server-test-key']);

        $this->postJson('/midtrans/notification', $fields + [
            'order_id' => $transaksi->invoice,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '100000.00',
            'signature_key' => hash('sha512', $transaksi->invoice.'200100000.00server-test-key'),
        ])->assertStatus(400);

        $this->assertSame('Pending', $transaksi->fresh()->status_pembayaran);
    }
}
