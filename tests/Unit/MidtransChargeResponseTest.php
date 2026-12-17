<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Models\Transaksi;
use App\Services\MidtransService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Bentuk response charge Midtrans berbeda per metode pembayaran. Sengaja tanpa database: yang diuji hanya
 * penerjemahan response menjadi instruksi pembayaran untuk frontend.
 */
class MidtransChargeResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // ApiRequestor Midtrans memakai class ini, bila ada, sebagai pengganti panggilan HTTP.
        if (! class_exists('Midtrans\MT_Tests')) {
            class_alias(MidtransHttpStub::class, 'Midtrans\MT_Tests');
        }

        config(['midtrans.server_key' => 'server-test-key', 'midtrans.is_production' => false]);
        \Midtrans\MT_Tests::$stubHttp = true;
    }

    protected function tearDown(): void
    {
        \Midtrans\MT_Tests::$stubHttp = false;

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, string>  $expected
     */
    #[DataProvider('chargeResponses')]
    public function test_charge_returns_instructions_for_each_channel(string $type, ?string $bank, array $response, array $expected): void
    {
        \Midtrans\MT_Tests::$stubHttpResponse = json_encode($response + [
            'status_code' => '201',
            'transaction_status' => 'pending',
            'expiry_time' => '2026-12-11 09:48:35',
        ]);

        $payment = new Payment(['type' => 'midtrans', 'midtrans_payment_type' => $type, 'midtrans_bank' => $bank]);
        $transaksi = new Transaksi(['invoice' => 'INV-001', 'total_pembayaran' => 303400, 'jumlah_tiket' => 1]);
        $transaksi->setRelation('event', null);

        $instructions = (new MidtransService)->charge($transaksi, $payment);

        $this->assertEquals($expected + ['expiry_time' => '2026-12-11 09:48:35'], $instructions);
    }

    /**
     * @return array<string, array{string, ?string, array<string, mixed>, array<string, string>}>
     */
    public static function chargeResponses(): array
    {
        return [
            'permata' => [
                'bank_transfer', 'permata',
                ['permata_va_number' => '850003072869607'],
                ['bank' => 'permata', 'va_number' => '850003072869607'],
            ],
            'bca' => [
                'bank_transfer', 'bca',
                ['va_numbers' => [['bank' => 'bca', 'va_number' => '812785002530231']]],
                ['bank' => 'bca', 'va_number' => '812785002530231'],
            ],
            'bri' => [
                'bank_transfer', 'bri',
                ['va_numbers' => [['bank' => 'bri', 'va_number' => '8578000000111111']]],
                ['bank' => 'bri', 'va_number' => '8578000000111111'],
            ],
            'cimb' => [
                'bank_transfer', 'cimb',
                ['va_numbers' => [['bank' => 'cimb', 'va_number' => '2810490150230740']]],
                ['bank' => 'cimb', 'va_number' => '2810490150230740'],
            ],
            'bni' => [
                'bank_transfer', 'bni',
                ['va_numbers' => [['bank' => 'bni', 'va_number' => '9881234567']]],
                ['bank' => 'bni', 'va_number' => '9881234567'],
            ],
            'mandiri' => [
                'echannel', null,
                ['bill_key' => '990000000260', 'biller_code' => '70012'],
                ['bill_key' => '990000000260', 'biller_code' => '70012'],
            ],
            'qris' => [
                'qris', null,
                ['actions' => [['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://midtrans.test/qr']]],
                ['qr_url' => 'https://midtrans.test/qr'],
            ],
            'gopay' => [
                'gopay', null,
                ['actions' => [
                    ['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://midtrans.test/qr'],
                    ['name' => 'deeplink-redirect', 'method' => 'GET', 'url' => 'https://midtrans.test/app'],
                    ['name' => 'get-status', 'method' => 'GET', 'url' => 'https://midtrans.test/status'],
                    ['name' => 'cancel', 'method' => 'POST', 'url' => 'https://midtrans.test/cancel'],
                ]],
                ['qr_url' => 'https://midtrans.test/qr', 'deeplink_url' => 'https://midtrans.test/app'],
            ],
            'shopeepay' => [
                'shopeepay', null,
                ['actions' => [['name' => 'deeplink-redirect', 'method' => 'GET', 'url' => 'https://midtrans.test/app']]],
                ['deeplink_url' => 'https://midtrans.test/app'],
            ],
        ];
    }
}

class MidtransHttpStub
{
    public static bool $stubHttp = false;

    public static string $stubHttpResponse = '';

    /** @var array<string, mixed> */
    public static array $lastHttpRequest = [];
}
