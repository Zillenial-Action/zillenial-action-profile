<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Transaksi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Midtrans\Config;
use Midtrans\CoreApi;
use Midtrans\Snap;
use Midtrans\Transaction;

/**
 * Class MidtransService
 *
 * Mengelola integrasi dengan Midtrans Payment Gateway.
 * Handles: Snap token creation, payment notification verification.
 */
class MidtransService
{
    public const CANCEL_DIBATALKAN = 'dibatalkan';

    public const CANCEL_LUNAS = 'lunas';

    public const CANCEL_GAGAL = 'gagal';

    public const CANCEL_TIDAK_ADA = 'tidak_ada';

    /** Detik. Satu penggantian metode memakai sampai 5 panggilan dan harus selesai sebelum lock-nya habis. */
    private const BATAS_WAKTU_HTTP = 30;

    public function __construct()
    {
        Config::$serverKey = config('midtrans.server_key');
        Config::$clientKey = config('midtrans.client_key');
        Config::$isProduction = config('midtrans.is_production');
        Config::$isSanitized = config('midtrans.is_sanitized');
        Config::$is3ds = config('midtrans.is_3ds');
        // Library membaca CURLOPT_HTTPHEADER tanpa isset(), jadi kuncinya harus ada.
        Config::$curlOptions = [
            CURLOPT_HTTPHEADER => [],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::BATAS_WAKTU_HTTP,
        ];
    }

    /**
     * Buat Snap token untuk transaksi yang diberikan.
     * Kembalikan string token atau lempar exception jika gagal.
     *
     * @throws \Exception
     */
    public function createSnapToken(Transaksi $transaksi): string
    {
        $params = [
            'transaction_details' => [
                'order_id' => $transaksi->invoice,
                'gross_amount' => (int) $transaksi->total_pembayaran,
            ],
            'customer_details' => [
                'first_name' => $transaksi->name,
                'email' => $transaksi->email,
                'phone' => $transaksi->telepon,
            ],
            'item_details' => $this->itemDetails($transaksi),
        ];

        // FRONTEND_URL kosong menghasilkan '' (bukan null), jadi default config() tidak terpakai dan
        // URL finish jadi relatif. Tanpa callbacks, Midtrans memakai Finish URL di dashboard.
        $frontendUrl = rtrim((string) config('midtrans.frontend_url'), '/');
        if ($frontendUrl !== '') {
            $params['callbacks'] = [
                'finish' => $frontendUrl . '/payment/success?order_id=' . rawurlencode($transaksi->invoice),
            ];
        } else {
            Log::warning('FRONTEND_URL kosong; Snap memakai Finish URL dari dashboard Midtrans', [
                'invoice' => $transaksi->invoice,
            ]);
        }

        $snapToken = Snap::getSnapToken($params);

        Log::info('Midtrans Snap token created', [
            'invoice' => $transaksi->invoice,
            'order_id' => $transaksi->invoice,
            'gross_amount' => $transaksi->total_pembayaran,
        ]);

        return $snapToken;
    }

    /**
     * Buat charge Core API untuk channel spesifik (VA, QRIS, e-wallet).
     * Kembalikan instruksi pembayaran ternormalisasi untuk dirender di UI sendiri.
     *
     * @throws \Exception
     */
    public function charge(Transaksi $transaksi, Payment $payment): array
    {
        $params = [
            'transaction_details' => [
                'order_id' => $transaksi->invoice,
                'gross_amount' => (int) $transaksi->total_pembayaran,
            ],
            'customer_details' => [
                'first_name' => $transaksi->name,
                'email' => $transaksi->email,
                'phone' => $transaksi->telepon,
            ],
            // Batas waktu pembayaran seragam untuk semua channel (default 15 menit).
            // Midtrans akan mengembalikan expiry_time yang dipakai timer frontend & release stok.
            'custom_expiry' => [
                'expiry_duration' => (int) config('midtrans.payment_expiry_minutes', 15),
                'unit' => 'minute',
            ],
        ];

        switch ($payment->midtrans_payment_type) {
            case 'bank_transfer':
                $params['payment_type'] = 'bank_transfer';
                $params['bank_transfer'] = ['bank' => $payment->midtrans_bank];
                break;
            case 'echannel':
                $params['payment_type'] = 'echannel';
                $params['echannel'] = [
                    'bill_info1' => 'Pembayaran',
                    'bill_info2' => 'Tiket '.($transaksi->event?->name ?? 'Event'),
                ];
                break;
            case 'gopay':
            case 'shopeepay':
            case 'qris':
                $params['payment_type'] = $payment->midtrans_payment_type;
                break;
            default:
                throw new InvalidArgumentException(
                    "Channel Midtrans tidak didukung: {$payment->midtrans_payment_type}."
                );
        }

        $response = (array) CoreApi::charge($params);

        $instructions = $this->normalizeChargeResponse($response);

        Log::info('Midtrans Core API charge created', [
            'invoice' => $transaksi->invoice,
            'payment_type' => $payment->midtrans_payment_type,
        ]);

        return $instructions;
    }

    /**
     * Batalkan tagihan yang belum dibayar supaya tidak bisa dibayar lagi.
     *
     * Bila Midtrans menolak atau jawabannya tidak sampai, status transaksi ditanyakan ulang:
     * hasilnya CANCEL_DIBATALKAN hanya jika Midtrans memastikan tagihannya memang sudah mati,
     * dan CANCEL_TIDAK_ADA jika Midtrans tidak mengenal order_id-nya.
     *
     * @return self::CANCEL_*
     */
    public function cancelCharge(string $invoice): string
    {
        $kodeCancel = null;

        try {
            $kodeCancel = (string) Transaction::cancel($invoice);
            if ($kodeCancel === '200') {
                return self::CANCEL_DIBATALKAN;
            }
        } catch (\Throwable $e) {
            $kodeCancel = (string) $e->getCode();
        }

        try {
            $status = Transaction::status($invoice)->transaction_status ?? null;
        } catch (\Throwable $e) {
            if ((int) $e->getCode() === 404) {
                return self::CANCEL_TIDAK_ADA;
            }

            $status = null;
        }

        if (in_array($status, ['cancel', 'expire', 'deny', 'failure'], true)) {
            return self::CANCEL_DIBATALKAN;
        }

        if (in_array($status, ['settlement', 'capture'], true)) {
            return self::CANCEL_LUNAS;
        }

        Log::warning('Midtrans: tagihan belum bisa dibatalkan', [
            'invoice'     => $invoice,
            'kode_cancel' => $kodeCancel,
            'status'      => $status,
        ]);

        return self::CANCEL_GAGAL;
    }

    /**
     * Status pembayaran menurut Midtrans, untuk pesanan yang notifikasinya tidak sampai.
     *
     * @return string|null Success, Failed, atau Pending; null bila belum bisa dipastikan.
     */
    public function paymentStatus(string $invoice): ?string
    {
        try {
            $response = Transaction::status($invoice);
        } catch (\Throwable $e) {
            // Tidak dikenal Midtrans: tagihannya tidak pernah ada, jadi tidak mungkin sudah dibayar.
            if ((int) $e->getCode() === 404) {
                return 'Failed';
            }

            Log::warning('Midtrans: status pembayaran tidak bisa dicek', [
                'invoice' => $invoice,
                'kode'    => $e->getCode(),
            ]);

            return null;
        }

        $transactionStatus = (string) ($response->transaction_status ?? '');
        $fraudStatus = $response->fraud_status ?? null;

        // Kartu masih ditinjau: bisa disetujui nanti.
        if ($transactionStatus === 'capture' && $fraudStatus === 'challenge') {
            return 'Pending';
        }

        // Uangnya sudah dikembalikan seluruhnya, jadi stoknya boleh dilepas.
        if ($transactionStatus === 'refund') {
            return 'Failed';
        }

        $status = $this->resolveStatus($transactionStatus, $fraudStatus);

        if ($status === null) {
            Log::error('Midtrans: status pembayaran tidak dikenali; pesanan tetap Pending dan perlu penanganan manual', [
                'invoice'            => $invoice,
                'transaction_status' => $transactionStatus,
            ]);
        }

        return $status;
    }

    /**
     * Rincian item Snap. Midtrans menolak transaksi bila jumlah price x quantity tidak sama
     * dengan gross_amount, jadi tiket = total dikurangi biaya layanan.
     *
     * @return array<int, array{id: string, price: int, quantity: int, name: string}>
     */
    private function itemDetails(Transaksi $transaksi): array
    {
        $total = (int) $transaksi->total_pembayaran;
        $fee = min(max(0, (int) $transaksi->biaya_layanan), $total);

        $items = [[
            'id'       => 'TIKET-'.$transaksi->id_event,
            'price'    => $total - $fee,
            'quantity' => 1,
            'name'     => 'Tiket '.($transaksi->event?->name ?? 'Event').' ('.$transaksi->jumlah_tiket.' tiket)',
        ]];

        if ($fee > 0) {
            $items[] = [
                'id'       => 'BIAYA-LAYANAN',
                'price'    => $fee,
                'quantity' => 1,
                'name'     => 'Biaya Layanan',
            ];
        }

        return $items;
    }

    /**
     * Normalisasi response Core API charge ke struktur konsisten untuk frontend.
     */
    private function normalizeChargeResponse(array $response): array
    {
        $instructions = [
            'expiry_time' => $response['expiry_time'] ?? null,
        ];

        if (! empty($response['va_numbers'][0])) {
            $va = (array) $response['va_numbers'][0];
            $instructions['bank'] = $va['bank'] ?? null;
            $instructions['va_number'] = $va['va_number'] ?? null;
        } elseif (! empty($response['permata_va_number'])) {
            // Permata tidak memakai va_numbers; nomornya ada di field tersendiri tanpa nama bank.
            $instructions['bank'] = 'permata';
            $instructions['va_number'] = $response['permata_va_number'];
        }

        if (! empty($response['bill_key'])) {
            $instructions['bill_key'] = $response['bill_key'];
            $instructions['biller_code'] = $response['biller_code'] ?? null;
        }

        foreach ((array) ($response['actions'] ?? []) as $action) {
            $action = (array) $action;
            if (($action['name'] ?? null) === 'generate-qr-code') {
                $instructions['qr_url'] = $action['url'] ?? null;
            }
            if (($action['name'] ?? null) === 'deeplink-redirect') {
                $instructions['deeplink_url'] = $action['url'] ?? null;
            }
        }

        return $instructions;
    }

    /**
     * Verifikasi dan parsing notifikasi dari Midtrans.
     * Kembalikan array dengan order_id, transaction_status, fraud_status.
     *
     * @throws \Exception
     */
    public function parseNotification(Request $request): array
    {
        $payload = $request->json()->all();

        if (empty($payload)) {
            $payload = $request->all();
        }

        foreach (['order_id', 'transaction_status', 'gross_amount', 'status_code', 'signature_key'] as $field) {
            if (empty($payload[$field])) {
                throw new InvalidArgumentException("Missing Midtrans notification field: {$field}.");
            }

            if (! is_scalar($payload[$field])) {
                throw new InvalidArgumentException("Invalid Midtrans notification field: {$field}.");
            }
        }

        $serverKey = config('midtrans.server_key');
        if (empty($serverKey)) {
            throw new InvalidArgumentException('Midtrans server key is not configured.');
        }

        $expectedSignature = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].$serverKey
        );

        if (! hash_equals($expectedSignature, (string) $payload['signature_key'])) {
            throw new InvalidArgumentException('Invalid Midtrans signature.');
        }

        $orderId = (string) $payload['order_id'];
        $transactionStatus = (string) $payload['transaction_status'];
        $fraudStatus = $payload['fraud_status'] ?? null;
        $paymentType = $payload['payment_type'] ?? null;
        $grossAmount = (string) $payload['gross_amount'];

        Log::info('Midtrans notification received', [
            'order_id' => $orderId,
            'transaction_status' => $transactionStatus,
            'fraud_status' => $fraudStatus,
            'payment_type' => $paymentType,
        ]);

        return [
            'order_id' => $orderId,
            'transaction_status' => $transactionStatus,
            'fraud_status' => $fraudStatus,
            'payment_type' => $paymentType,
            'gross_amount' => $grossAmount,
            'status_code' => (string) $payload['status_code'],
        ];
    }

    /**
     * Tentukan status_pembayaran berdasarkan transaction_status dan fraud_status Midtrans.
     */
    public function resolveStatus(string $transactionStatus, ?string $fraudStatus): ?string
    {
        if ($transactionStatus === 'capture') {
            return $fraudStatus === 'accept' ? 'Success' : 'Failed';
        }

        if ($transactionStatus === 'settlement') {
            return 'Success';
        }

        if (in_array($transactionStatus, ['cancel', 'deny', 'expire', 'failure'])) {
            return 'Failed';
        }

        if ($transactionStatus === 'pending') {
            return 'Pending';
        }

        return null; // Status tidak dikenali, abaikan
    }
}
