<?php

namespace App\Exceptions;

/**
 * Checkout ditolak oleh aturan bisnis (stok habis, kuota atau pemakaian voucher), bukan karena
 * sistem gagal. Pesannya ditujukan untuk pembeli dan tidak dicatat sebagai error.
 */
class CheckoutRejectedException extends \Exception {}
