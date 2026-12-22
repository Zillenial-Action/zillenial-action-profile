<?php

namespace App\Http\Controllers;

use App\Models\Transaksi;
use App\Services\CheckoutService;
use App\Services\MidtransService;
use App\Services\PaymentSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Class MidtransController
 *
 * Menangani webhook notifikasi dari Midtrans dan halaman finish setelah pembayaran.
 */
class MidtransController extends Controller
{
    protected MidtransService $midtransService;

    protected CheckoutService $checkoutService;

    protected PaymentSettlementService $settlement;

    public function __construct(MidtransService $midtransService, CheckoutService $checkoutService, PaymentSettlementService $settlement)
    {
        $this->midtransService = $midtransService;
        $this->checkoutService = $checkoutService;
        $this->settlement = $settlement;
    }

    /**
     * Halaman finish setelah user selesai di popup Midtrans Snap.
     * GET /midtrans/finish/{invoice}
     *
     * Tampilkan halaman "Pembayaran Berhasil" dengan detail transaksi.
     */
    public function finish(string $invoice)
    {
        $transaksi = Transaksi::with(['event', 'payment', 'volunteers'])
            ->where('invoice', $invoice)
            ->first();

        if (! $transaksi) {
            return redirect('/')->with('error', 'Transaksi tidak ditemukan.');
        }

        if (! empty($transaksi->public_token)) {
            $token = request()->query('token', '');
            if (! hash_equals($transaksi->public_token, (string) $token)) {
                abort(403);
            }
        }

        return view('portal.payment-success', ['data' => $transaksi]);
    }

    /**
     * Endpoint webhook notifikasi Midtrans.
     * POST /midtrans/notification — exempt dari CSRF.
     *
     * Midtrans mengirim HTTP POST ke sini setiap kali status pembayaran berubah.
     */
    public function notification(Request $request): JsonResponse
    {
        try {
            $notif = $this->midtransService->parseNotification($request);

            $invoice = $notif['order_id'];
            $transactionStatus = $notif['transaction_status'];
            $fraudStatus = $notif['fraud_status'];

            $newStatus = $this->midtransService->resolveStatus($transactionStatus, $fraudStatus);

            if ($newStatus === null) {
                Log::info('Midtrans: status tidak dikenali, diabaikan', [
                    'invoice' => $invoice,
                    'transaction_status' => $transactionStatus,
                ]);

                return response()->json(['message' => 'Status not handled'], 200);
            }

            $transaksi = Transaksi::with(['volunteers', 'event'])->where('invoice', $invoice)->first();

            if (! $transaksi) {
                Log::warning('Midtrans notification: transaksi tidak ditemukan', [
                    'invoice' => $invoice,
                ]);

                return response()->json(['message' => 'Transaction not found'], 404);
            }

            // Jangan proses ulang jika status sudah final
            if ($transaksi->status_pembayaran === 'Success' && $newStatus !== 'Success') {
                Log::info('Midtrans: transaksi sudah Success, notifikasi diabaikan', [
                    'invoice' => $invoice,
                ]);

                return response()->json(['message' => 'Already processed'], 200);
            }

            if ($newStatus === 'Success') {
                try {
                    $processed = $this->settlement->markPaid($invoice);
                } catch (\Throwable $e) {
                    Log::error('Midtrans: gagal menyimpan status Success', [
                        'invoice' => $invoice,
                        'error' => $e->getMessage(),
                    ]);

                    return $this->cobaLagi();
                }

                if (! $processed) {
                    Log::info('Midtrans: transaksi sudah Success, notifikasi diabaikan', [
                        'invoice' => $invoice,
                    ]);

                    return response()->json(['message' => 'Already processed'], 200);
                }

                return response()->json(['message' => 'Notification processed', 'status' => $newStatus], 200);
            }

            if ($newStatus === 'Failed') {
                try {
                    $released = DB::transaction(function () use ($invoice) {
                        // Kunci baris & pastikan masih Pending untuk menghindari balapan dengan
                        // webhook ganda maupun command expire (dobel-restore stok tiket/voucher).
                        $fresh = Transaksi::where('invoice', $invoice)
                            ->where('status_pembayaran', 'Pending')
                            ->lockForUpdate()
                            ->first();

                        if (! $fresh) {
                            return false;
                        }

                        // Kembalikan stok tiket dan kuota voucher yang direservasi saat checkout.
                        $this->checkoutService->releaseReservation($fresh);
                        $fresh->update(['status_pembayaran' => 'Failed']);

                        return true;
                    });
                } catch (\Throwable $e) {
                    Log::error('Midtrans: gagal memproses transaksi gagal', [
                        'invoice' => $invoice,
                        'error' => $e->getMessage(),
                    ]);

                    return $this->cobaLagi();
                }

                if ($released) {
                    Log::info('Midtrans: transaksi gagal, reservasi dikembalikan', ['invoice' => $invoice]);
                }

                return response()->json(['message' => 'Notification processed', 'status' => $newStatus], 200);
            }

            // Pending atau tidak ada perubahan status yang perlu diproses.
            return response()->json(['message' => 'No state change', 'status' => $newStatus], 200);

        } catch (InvalidArgumentException $e) {
            Log::error('Midtrans: gagal parse notifikasi', [
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Failed to parse notification'], 400);
        } catch (\Throwable $e) {
            Log::error('Midtrans: gagal memproses notifikasi', [
                'error' => $e->getMessage(),
            ]);

            return $this->cobaLagi();
        }
    }

    /**
     * Gangguan di sisi kita, bukan pada notifikasinya. Midtrans mengulang 503 sampai empat kali,
     * sedangkan 500 hanya sekali.
     */
    private function cobaLagi(): JsonResponse
    {
        return response()->json(['message' => 'Temporarily unavailable'], 503);
    }
}
