<?php

namespace Tests\Unit;

use App\Services\MidtransService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MidtransCancelChargeTest extends TestCase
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
     * @param  array<string, string>  $cancel
     * @param  array<string, string>  $status
     */
    #[DataProvider('responses')]
    public function test_result_follows_what_midtrans_confirms(array $cancel, array $status, string $expected): void
    {
        // Library membaca isi jawaban lebih dari sekali, jadi jawabannya dipilih dari URL, bukan urutan baca.
        \Midtrans\MT_Tests::$stubHttpResponse = new class($cancel, $status) implements \Stringable
        {
            public function __construct(private array $cancel, private array $status) {}

            public function __toString(): string
            {
                $url = \Midtrans\MT_Tests::$lastHttpRequest['url'];

                return (string) json_encode(str_ends_with($url, '/INV-001/cancel') ? $this->cancel : $this->status);
            }
        };

        $this->assertSame($expected, (new MidtransService)->cancelCharge('INV-001'));
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>, string}>
     */
    public static function responses(): array
    {
        $ditolak = ['status_code' => '412', 'status_message' => 'Transaction status cannot be updated.'];
        $status = fn (string $status) => ['status_code' => '200', 'transaction_status' => $status];

        return [
            'berhasil dibatalkan' => [$status('cancel'), [], MidtransService::CANCEL_DIBATALKAN],
            'sudah kedaluwarsa' => [$ditolak, ['status_code' => '407', 'transaction_status' => 'expire'], MidtransService::CANCEL_DIBATALKAN],
            'sudah dibatalkan sebelumnya' => [$ditolak, $status('cancel'), MidtransService::CANCEL_DIBATALKAN],
            'sudah dibayar' => [$ditolak, $status('settlement'), MidtransService::CANCEL_LUNAS],
            'masih pending' => [$ditolak, $status('pending'), MidtransService::CANCEL_GAGAL],
            'tidak ditemukan' => [['status_code' => '404'], ['status_code' => '404'], MidtransService::CANCEL_TIDAK_ADA],
            'midtrans tidak menjawab' => [[], [], MidtransService::CANCEL_GAGAL],
        ];
    }
}
