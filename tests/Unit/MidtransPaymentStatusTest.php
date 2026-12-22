<?php

namespace Tests\Unit;

use App\Services\MidtransService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MidtransPaymentStatusTest extends TestCase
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

    #[DataProvider('responses')]
    public function test_status_is_translated_only_when_midtrans_is_clear(string|false $response, ?string $expected): void
    {
        \Midtrans\MT_Tests::$stubHttpResponse = $response;

        $this->assertSame($expected, (new MidtransService)->paymentStatus('INV-001'));
        $this->assertStringEndsWith('/v2/INV-001/status', \Midtrans\MT_Tests::$lastHttpRequest['url']);
    }

    /**
     * @return array<string, array{string|false, string|null}>
     */
    public static function responses(): array
    {
        $jawab = fn (string $code, array $isi = []) => (string) json_encode(['status_code' => $code] + $isi);

        return [
            'lunas' => [$jawab('200', ['transaction_status' => 'settlement']), 'Success'],
            'kartu diterima' => [$jawab('200', ['transaction_status' => 'capture', 'fraud_status' => 'accept']), 'Success'],
            'kedaluwarsa' => [$jawab('407', ['transaction_status' => 'expire']), 'Failed'],
            'dibatalkan' => [$jawab('200', ['transaction_status' => 'cancel']), 'Failed'],
            'belum dibayar' => [$jawab('201', ['transaction_status' => 'pending']), 'Pending'],
            'tidak dikenal' => [$jawab('404'), 'Failed'],
            'server key ditolak' => [$jawab('401'), null],
            'midtrans gangguan' => [$jawab('500'), null],
            'koneksi putus' => [false, null],
            'jawaban bukan json' => ['<html>Bad Gateway</html>', null],
            'kartu masih ditinjau' => [$jawab('201', ['transaction_status' => 'capture', 'fraud_status' => 'challenge']), 'Pending'],
            'dikembalikan seluruhnya' => [$jawab('200', ['transaction_status' => 'refund']), 'Failed'],
            'dikembalikan sebagian' => [$jawab('200', ['transaction_status' => 'partial_refund']), null],
        ];
    }
}
