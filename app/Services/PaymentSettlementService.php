<?php

namespace App\Services;

use App\Mail\SendTicket;
use App\Models\Transaksi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Menyelesaikan pesanan yang uangnya sudah diterima Midtrans.
 *
 * Dipakai webhook dan transaksi:expire-pending, supaya pembayaran diproses dengan aturan yang sama
 * dari mana pun kabarnya datang.
 */
class PaymentSettlementService
{
    public function __construct(
        private CheckoutService $checkoutService,
        private MetaConversionsService $meta,
    ) {}

    /**
     * Jadikan pesanan Success, lalu kirim tiket dan event Purchase.
     *
     * @return bool false bila pesanannya sudah Success atau tidak ada, jadi tidak ada yang dikerjakan.
     *
     * @throws \Throwable Status gagal disimpan; pesanan tidak berubah dan boleh dicoba lagi.
     */
    public function markPaid(string $invoice): bool
    {
        // Kunci baris & baca ulang status di dalam transaction agar webhook ganda
        // (Midtrans dapat mengirim/retry notifikasi bersamaan) tidak memproses dua kali.
        $processed = DB::transaction(function () use ($invoice) {
            $fresh = Transaksi::where('invoice', $invoice)
                ->lockForUpdate()
                ->first();

            if (! $fresh || $fresh->status_pembayaran === 'Success') {
                return null;
            }

            // Pembayaran telat: transaksi sudah di-expire/Failed dan stok tiket & kuota
            // voucher sudah dilepas. Ambil lagi supaya tiket tidak terjual dua kali.
            if ($fresh->status_pembayaran === 'Failed') {
                $this->reclaimReservationForLatePayment($fresh);
            }

            $fresh->update([
                'status_pembayaran' => 'Success',
                'tanggal_pembayaran' => now(),
            ]);

            $this->checkoutService->materializeVolunteers($fresh);

            // Dimuat sebelum commit: bila gagal, status ikut batal dan pesanan bisa dicoba lagi,
            // bukan menjadi Success tanpa tiket.
            return $fresh->load(['volunteers', 'event']);
        });

        if ($processed === null) {
            return false;
        }

        // Kirim email tiket TERPISAH dari status pembayaran. Pembayaran sudah sukses
        // dan tidak boleh dibatalkan hanya karena email gagal terkirim.
        $this->dispatchTickets($processed);

        // Purchase ke Meta dikirim dari sini, bukan dari halaman sukses: pembeli VA/QRIS
        // sering tidak kembali ke situs setelah membayar.
        $this->meta->purchase($processed);

        Log::info('Midtrans: transaksi berhasil', ['invoice' => $invoice]);

        return true;
    }

    /**
     * Uang sudah diterima Midtrans, jadi transaksi tetap harus jadi Success walau stok/kuota
     * voucher sudah habis dipakai transaksi lain. Reservasi diambil lewat savepoint agar
     * semua-atau-tidak-sama-sekali; jika gagal, catat untuk penanganan manual (refund/kursi tambahan).
     */
    private function reclaimReservationForLatePayment(Transaksi $transaksi): void
    {
        try {
            DB::transaction(fn () => $this->checkoutService->reserveReservation($transaksi));
        } catch (\Exception $e) {
            Log::error('Midtrans: pembayaran telat untuk transaksi Failed, stok/kuota tidak cukup; perlu penanganan manual', [
                'invoice' => $transaksi->invoice,
                'event_id' => $transaksi->id_event,
                'ticket_count' => $transaksi->jumlah_tiket,
                'voucher_id' => $transaksi->id_voucher,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Antrikan email tiket ke seluruh volunteer. Kegagalan tiap email dicatat, tidak dilempar,
     * agar tidak memengaruhi status pembayaran yang sudah final.
     */
    private function dispatchTickets(Transaksi $transaksi): void
    {
        foreach ($transaksi->volunteers as $volunteer) {
            try {
                Mail::to($volunteer->email)->queue(
                    new SendTicket(
                        $transaksi->invoice,
                        $this->ticketUrl($transaksi)
                    )
                );
            } catch (\Throwable $e) {
                Log::error('Midtrans: gagal mengantrikan email tiket', [
                    'invoice' => $transaksi->invoice,
                    'volunteer_email' => $volunteer->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function ticketUrl(Transaksi $transaksi): string
    {
        $url = url('/tiket/'.$transaksi->invoice);

        if (! empty($transaksi->public_token)) {
            $url .= '?token='.urlencode($transaksi->public_token);
        }

        return $url;
    }
}
