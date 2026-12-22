<?php

namespace App\Console\Commands;

use App\Models\Transaksi;
use App\Services\CheckoutService;
use App\Services\MidtransService;
use App\Services\PaymentSettlementService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fallback jika webhook dari Midtrans tidak pernah sampai: tanyakan status transaksi Pending
 * yang sudah lewat batas waktu ke Midtrans. Yang ternyata lunas diselesaikan seperti biasa;
 * sisanya ditandai Failed dan stok tiket serta kuota vouchernya dikembalikan.
 *
 * Batas waktu disinkronkan dengan expiry asli Midtrans (payment_instructions.expiry_time)
 * yang juga dipakai timer di frontend — ditambah grace period agar tidak pernah melepas
 * stok saat pembayaran masih mungkin berhasil. Bila expiry_time tidak tersedia, dipakai
 * TTL flat yang lebih panjang dari masa berlaku maksimum Midtrans (default VA 24 jam).
 */
class ExpirePendingTransaksi extends Command
{
    protected $signature = 'transaksi:expire-pending
        {--hours= : TTL fallback (jam) bila expiry_time tidak tersedia}
        {--grace= : Grace period (menit) setelah expiry_time sebelum stok dilepas}';

    protected $description = 'Expire transaksi Pending yang sudah lewat batas bayar dan kembalikan stok tiket serta kuota voucher.';

    /** Midtrans yang lambat tidak boleh membuat command ini masih berjalan saat jadwal berikutnya tiba. */
    private const BATAS_MENIT = 10;

    public function handle(CheckoutService $checkoutService, MidtransService $midtrans, PaymentSettlementService $settlement): int
    {
        $fallbackHours = (int) ($this->option('hours') ?: config('midtrans.pending_ttl_hours', 25));
        $graceMinutes  = (int) ($this->option('grace') ?: config('midtrans.expiry_grace_minutes', 15));

        $now      = now();
        $berhenti = $now->copy()->addMinutes(self::BATAS_MENIT);
        $jumlah   = ['expired' => 0, 'paid' => 0, 'ditunda' => 0];

        Transaksi::where('status_pembayaran', 'Pending')
            ->orderBy('id')
            ->chunkById(200, function ($transaksis) use ($checkoutService, $midtrans, $settlement, $now, $berhenti, $fallbackHours, $graceMinutes, &$jumlah) {
                foreach ($transaksis as $transaksi) {
                    // Belum lewat batas bayar → jangan sentuh (pembayaran masih mungkin berhasil).
                    if ($now->lessThan($this->resolveDeadline($transaksi, $fallbackHours, $graceMinutes))) {
                        continue;
                    }

                    if (now()->greaterThanOrEqualTo($berhenti)) {
                        Log::warning('Expire pending transaksi dihentikan karena terlalu lama; sisanya dilanjutkan jadwal berikutnya');

                        return false;
                    }

                    try {
                        $status = $midtrans->paymentStatus($transaksi->invoice);

                        if ($status === 'Success') {
                            $jumlah['paid'] += (int) $settlement->markPaid($transaksi->invoice);
                        } elseif ($status === 'Failed') {
                            $jumlah['expired'] += (int) $this->expire($transaksi, $checkoutService);
                        } else {
                            // Belum pasti: menggagalkan pesanan yang mungkin sudah dibayar lebih buruk
                            // daripada menahan stoknya sampai jadwal berikutnya.
                            $jumlah['ditunda']++;
                        }
                    } catch (\Throwable $e) {
                        $jumlah['ditunda']++;
                        // Pesan error database memuat nilai kolomnya, termasuk email dan telepon peserta.
                        Log::error('Expire pending transaksi gagal untuk satu pesanan', [
                            'invoice' => $transaksi->invoice,
                            'error'   => $e::class,
                            'kode'    => $e->getCode(),
                            'lokasi'  => $e->getFile().':'.$e->getLine(),
                        ]);
                    }
                }
            });

        Log::info('Expire pending transaksi selesai', $jumlah + [
            'fallback_hours' => $fallbackHours,
            'grace_minutes'  => $graceMinutes,
        ]);

        $this->info("Selesai. {$jumlah['expired']} transaksi Pending di-expire, {$jumlah['paid']} ternyata lunas, {$jumlah['ditunda']} ditunda.");

        return self::SUCCESS;
    }

    private function expire(Transaksi $transaksi, CheckoutService $checkoutService): bool
    {
        return DB::transaction(function () use ($transaksi, $checkoutService) {
            // Kunci baris & pastikan masih Pending untuk menghindari balapan dengan webhook.
            $fresh = Transaksi::whereKey($transaksi->id)
                ->where('status_pembayaran', 'Pending')
                ->lockForUpdate()
                ->first();

            if (! $fresh) {
                return false;
            }

            $checkoutService->releaseReservation($fresh);

            // IP & user agent hanya disimpan untuk event Purchase; transaksi yang
            // kedaluwarsa tidak membutuhkannya lagi.
            $tracking = is_array($fresh->meta_tracking) ? $fresh->meta_tracking : [];
            unset($tracking['ip'], $tracking['user_agent']);

            $fresh->update([
                'status_pembayaran' => 'Failed',
                'meta_tracking' => $tracking === [] ? null : $tracking,
            ]);

            return true;
        });
    }

    /**
     * Batas waktu efektif sebelum stok boleh dilepas.
     * Prioritaskan expiry_time asli Midtrans (+ grace) agar sinkron dengan timer frontend.
     */
    private function resolveDeadline(Transaksi $transaksi, int $fallbackHours, int $graceMinutes): Carbon
    {
        $expiry = Arr::get((array) $transaksi->payment_instructions, 'expiry_time');

        if (! empty($expiry)) {
            try {
                // expiry_time Midtrans dalam zona waktu aplikasi (Asia/Jakarta), tanpa offset.
                return Carbon::parse($expiry)->addMinutes($graceMinutes);
            } catch (\Throwable $e) {
                Log::warning('Gagal parse expiry_time, pakai TTL fallback', [
                    'invoice' => $transaksi->invoice,
                    'expiry'  => $expiry,
                ]);
            }
        }

        $base = $transaksi->created_at ?? $transaksi->tanggal_register ?? now();

        return Carbon::parse($base)->addHours($fallbackHours);
    }
}
