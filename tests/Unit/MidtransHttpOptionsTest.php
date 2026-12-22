<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Models\Transaksi;
use App\Services\MidtransService;
use Tests\TestCase;

/**
 * Library Midtrans menggabungkan Config::$curlOptions dengan opsinya sendiri. Batas waktu kita tidak boleh
 * menghilangkan header otorisasi, baik untuk Core API maupun Snap.
 */
class MidtransHttpOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // ApiRequestor Midtrans memakai class ini, bila ada, sebagai pengganti panggilan HTTP.
        if (! class_exists('Midtrans\MT_Tests')) {
            class_alias(MidtransHttpStub::class, 'Midtrans\MT_Tests');
        }

        config(['midtrans.server_key' => 'server-test-key', 'midtrans.is_production' => false]);
        MidtransHttpStub::$stubHttp = true;
    }

    protected function tearDown(): void
    {
        MidtransHttpStub::$stubHttp = false;

        parent::tearDown();
    }

    private function transaksi(): Transaksi
    {
        $transaksi = new Transaksi(['invoice' => 'INV-001', 'total_pembayaran' => 303400, 'jumlah_tiket' => 1]);

        return $transaksi->setRelation('event', null);
    }

    private function assertTimeoutAndAuthorizationAreSent(): void
    {
        $curl = MidtransHttpStub::$lastHttpRequest['curl'];

        $this->assertSame(30, $curl[CURLOPT_TIMEOUT]);
        $this->assertSame(10, $curl[CURLOPT_CONNECTTIMEOUT]);
        $this->assertContains('Content-Type: application/json', $curl[CURLOPT_HTTPHEADER]);
        $this->assertContains('Authorization: Basic '.base64_encode('server-test-key:'), $curl[CURLOPT_HTTPHEADER]);
    }

    public function test_core_api_charge(): void
    {
        MidtransHttpStub::$stubHttpResponse = (string) json_encode([
            'status_code' => '201', 'transaction_status' => 'pending',
            'va_numbers' => [['bank' => 'bni', 'va_number' => '9881234567']],
        ]);

        (new MidtransService)->charge($this->transaksi(), new Payment([
            'type' => 'midtrans', 'midtrans_payment_type' => 'bank_transfer', 'midtrans_bank' => 'bni',
        ]));

        $this->assertTimeoutAndAuthorizationAreSent();
    }

    public function test_snap_token(): void
    {
        MidtransHttpStub::$stubHttpResponse = '{"token":"snap-token"}';

        $this->assertSame('snap-token', (new MidtransService)->createSnapToken($this->transaksi()));
        $this->assertTimeoutAndAuthorizationAreSent();
    }
}
