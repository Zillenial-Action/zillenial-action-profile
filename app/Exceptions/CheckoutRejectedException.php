<?php

namespace App\Exceptions;

/**
 * Checkout ditolak oleh aturan bisnis (stok habis, kuota atau pemakaian voucher), bukan karena
 * sistem gagal. Pesannya ditujukan untuk pembeli dan tidak dicatat sebagai error.
 */
class CheckoutRejectedException extends \Exception
{
    /** Voucher masih dipegang pesanan Pending milik email yang sama. */
    public const VOUCHER_PENDING = 'voucher_pending';

    /**
     * @param  string|null  $kode  Penanda untuk frontend bila penolakan ini punya tindak lanjut khusus.
     */
    public function __construct(string $message, public readonly ?string $kode = null)
    {
        parent::__construct($message);
    }
}
