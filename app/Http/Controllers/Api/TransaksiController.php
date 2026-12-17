<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CheckoutRejectedException;
use App\Http\Controllers\Controller;
use App\Http\Resources\TransaksiStatusResource;
use App\Models\Payment;
use App\Models\Transaksi;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TransaksiController extends Controller
{
    public function show(Request $request, string $invoice): JsonResponse
    {
        $transaksi = Transaksi::with(['event', 'payment'])
            ->where('invoice', $invoice)
            ->first();

        if (!$transaksi) {
            return response()->json(['success' => false, 'message' => 'Transaksi tidak ditemukan.'], 404);
        }

        if (! empty($transaksi->public_token)) {
            $token = (string) $request->query('token', '');

            if (! $transaksi->hasPublicToken($token)) {
                return response()->json(['success' => false, 'message' => 'Token transaksi tidak valid.'], 403);
            }
        } else {
            Log::info('Legacy invoice-only transaction status access', [
                'invoice' => $transaksi->invoice,
                'ip' => $request->ip(),
            ]);
        }

        return response()->json(['data' => new TransaksiStatusResource($transaksi)]);
    }

    /**
     * Ganti metode pembayaran pesanan yang belum dibayar. Token pesanan adalah bukti kepemilikan:
     * nomor invoice atau email saja tidak cukup.
     */
    public function changePaymentMethod(Request $request, string $invoice, CheckoutService $checkoutService): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string|max:100',
            'payment_method_id' => ['required', 'integer', Rule::exists('payments', 'id')
                ->where('status', true)->where('type', 'midtrans')->whereNull('deleted_at')],
        ], [
            'payment_method_id.exists' => 'Metode pembayaran tidak tersedia.',
        ]);

        $transaksi = Transaksi::where('invoice', $invoice)->first();
        if (! $transaksi || ! $transaksi->hasPublicToken($data['token'])) {
            return $this->gagal('Pesanan tidak ditemukan.', 404);
        }

        // Klik ganda atau dua tab tidak boleh membuat dua pengganti. Masa berlaku lock hanya
        // jaring pengaman bila proses mati; normalnya dilepas di finally.
        $lock = Cache::lock('ganti-metode:'.$transaksi->id, 300);
        if (! $lock->get()) {
            return $this->gagal('Permintaan sebelumnya masih diproses. Tunggu sebentar.', 409);
        }

        try {
            $transaksi->refresh();

            $pengganti = $this->penggantiSebelumnya($transaksi);
            if (! $pengganti) {
                $pengganti = $checkoutService->changePaymentMethod($transaksi, Payment::findOrFail($data['payment_method_id']));
                Cache::put($this->penggantiKey($transaksi), $pengganti->id, now()->addHour());
            }

            return response()->json([
                'success' => true,
                'order_id' => $pengganti->invoice,
                'access_token' => $pengganti->public_token,
                'payment_channel' => $pengganti->payment?->midtrans_payment_type,
                'payment_instructions' => $pengganti->payment_instructions,
            ]);
        } catch (CheckoutRejectedException $e) {
            Log::info('Ganti metode pembayaran ditolak', [
                'invoice' => $transaksi->invoice,
                'alasan' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            return $this->gagal($e->getMessage(), 409);
        } catch (\Throwable $e) {
            Log::error('Ganti metode pembayaran gagal', [
                'invoice' => $transaksi->invoice,
                'error' => $e->getMessage(),
            ]);

            return $this->gagal('Metode pembayaran belum bisa diganti. Coba lagi sebentar lagi.', 500);
        } finally {
            $lock->release();
        }
    }

    /**
     * Pengganti yang sudah dibuat permintaan sebelumnya. Dipakai saat jawaban pertama tidak sampai
     * ke browser, supaya pembeli yang mencoba lagi tetap mendapat pesanan barunya.
     */
    private function penggantiSebelumnya(Transaksi $transaksi): ?Transaksi
    {
        if ($transaksi->status_pembayaran !== 'Failed') {
            return null;
        }

        return Transaksi::whereKey(Cache::get($this->penggantiKey($transaksi)))
            ->where('status_pembayaran', 'Pending')
            ->first();
    }

    private function penggantiKey(Transaksi $transaksi): string
    {
        return 'pengganti-transaksi:'.$transaksi->id;
    }

    private function gagal(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
