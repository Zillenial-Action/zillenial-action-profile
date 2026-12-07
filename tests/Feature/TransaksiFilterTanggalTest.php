<?php

namespace Tests\Feature;

use App\Models\Transaksi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TransaksiFilterTanggalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        foreach ([
            'INV-SEBELUM' => '2026-10-31 23:59:59',
            'INV-AWAL' => '2026-11-01 00:00:00',
            'INV-AKHIR' => '2026-11-30 23:59:59',
            'INV-SESUDAH' => '2026-12-01 00:00:00',
        ] as $invoice => $tanggal) {
            Transaksi::factory()->create(['invoice' => $invoice, 'tanggal_register' => $tanggal]);
        }
    }

    /**
     * @param  array<string, string>  $query
     * @return array<int, string>
     */
    private function invoiceTerfilter(array $query): array
    {
        $response = $this->get(route('transaksi.filter', $query))->assertOk();

        return $response->viewData('data')->pluck('invoice')->sort()->values()->all();
    }

    public function test_rentang_tanggal_mencakup_seluruh_hari_akhir(): void
    {
        $this->assertSame(
            ['INV-AKHIR', 'INV-AWAL'],
            $this->invoiceTerfilter(['tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2026-11-30'])
        );
    }

    public function test_hanya_tanggal_awal_memfilter_satu_hari(): void
    {
        $this->assertSame(['INV-AWAL'], $this->invoiceTerfilter(['tanggal_awal' => '2026-11-01']));
    }

    public function test_tanggal_tidak_valid_diabaikan_tanpa_error(): void
    {
        $this->assertCount(4, $this->invoiceTerfilter(['tanggal_awal' => '2026-02-31', 'tanggal_akhir' => 'bukan-tanggal']));
    }

    public function test_index_baru_ada_dan_index_duplikat_sudah_dihapus(): void
    {
        $nama = fn (string $tabel) => collect(Schema::getIndexes($tabel))->pluck('name');

        $this->assertTrue($nama('transaksis')->contains('transaksis_created_at_index'));
        $this->assertTrue($nama('transaksis')->contains('transaksis_tanggal_register_index'));
        $this->assertTrue($nama('transaksis')->contains('transaksis_id_event_status_pembayaran_created_at_index'));
        $this->assertTrue($nama('sent_ticket_emails')->contains('sent_ticket_emails_sent_at_index'));
        $this->assertTrue($nama('volunteers')->contains('volunteers_created_at_index'));

        $this->assertFalse($nama('transaksis')->contains('transaksis_invoice_index'));
        $this->assertFalse($nama('events')->contains('events_slug_index'));
        $this->assertFalse($nama('kode_vouchers')->contains('kode_vouchers_kode_id_event_index'));
    }
}
