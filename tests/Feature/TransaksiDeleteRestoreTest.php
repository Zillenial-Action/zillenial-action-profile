<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\KodeVoucher;
use App\Models\Transaksi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransaksiDeleteRestoreTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Event, 1: KodeVoucher, 2: Transaksi}
     */
    private function transaksiDenganVoucher(string $status, int $stok = 10, int $digunakan = 2): array
    {
        $event = Event::factory()->create(['jumlah_tiket' => $stok, 'status' => true]);
        $voucher = KodeVoucher::factory()->create(['id_event' => $event->id, 'kuota' => 5, 'digunakan' => $digunakan]);
        $transaksi = Transaksi::factory()->create([
            'id_event' => $event->id,
            'id_voucher' => $voucher->id,
            'jumlah_tiket' => 2,
            'status_pembayaran' => $status,
        ]);

        return [$event, $voucher, $transaksi];
    }

    public function test_menghapus_transaksi_pending_mengembalikan_stok_dan_kuota_voucher(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Pending');

        $this->delete(route('transaksi.destroy', $transaksi))
            ->assertRedirect(route('transaksi.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted($transaksi);
        $this->assertSame(12, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_menghapus_transaksi_success_mengembalikan_stok_dan_kuota_voucher(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Success');

        $this->delete(route('transaksi.destroy', $transaksi))->assertSessionHas('success');

        $this->assertSame(12, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_menghapus_transaksi_failed_tidak_mengembalikan_stok_lagi(): void
    {
        $this->actingAs(User::factory()->create());
        // Failed: stok & kuota sudah dilepas saat transaksi gagal.
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Failed', 10, 0);

        $this->delete(route('transaksi.destroy', $transaksi))->assertSessionHas('success');

        $this->assertSoftDeleted($transaksi);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_menghapus_mencatat_apa_yang_dilepas(): void
    {
        $this->actingAs(User::factory()->create());
        [, , $pending] = $this->transaksiDenganVoucher('Pending');
        [, , $failed] = $this->transaksiDenganVoucher('Failed', 10, 0);

        $this->delete(route('transaksi.destroy', $pending));
        $this->delete(route('transaksi.destroy', $failed));

        $this->assertTrue((bool) Transaksi::onlyTrashed()->find($pending->id)->reservasi_dilepas_saat_hapus);
        $this->assertFalse((bool) Transaksi::onlyTrashed()->find($failed->id)->reservasi_dilepas_saat_hapus);
        $this->assertNotNull(Transaksi::onlyTrashed()->find($failed->id)->reservasi_dilepas_saat_hapus);
    }

    public function test_hapus_lalu_pulihkan_transaksi_pending_mengembalikan_stok_dan_kuota_semula(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Pending');

        $this->delete(route('transaksi.destroy', $transaksi));
        $this->post(route('transaksi.restore', $transaksi->id))
            ->assertRedirect(route('transaksi.trashed'))
            ->assertSessionHas('success');

        $this->assertNotSoftDeleted($transaksi);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(2, $voucher->fresh()->digunakan);
        $this->assertNull($transaksi->fresh()->reservasi_dilepas_saat_hapus);
    }

    public function test_hapus_lalu_pulihkan_transaksi_failed_tidak_mengubah_stok(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Failed', 10, 0);

        $this->delete(route('transaksi.destroy', $transaksi));
        $this->post(route('transaksi.restore', $transaksi->id))->assertSessionHas('success');

        $this->assertNotSoftDeleted($transaksi);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_memulihkan_ditolak_saat_stok_sudah_terjual_dan_transaksi_tetap_terhapus(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Success', 0, 2);

        $this->delete(route('transaksi.destroy', $transaksi));
        // Stok yang dilepas (2) terjual ke pembeli lain sebelum restore.
        $event->forceFill(['jumlah_tiket' => 1])->save();

        $this->post(route('transaksi.restore', $transaksi->id))
            ->assertRedirect(route('transaksi.trashed'))
            ->assertSessionHas('error', 'Gagal memulihkan transaksi: Stok tiket tidak mencukupi untuk mengaktifkan kembali transaksi ini.');

        $this->assertSoftDeleted($transaksi);
        $this->assertSame(1, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_memulihkan_ditolak_saat_kuota_voucher_habis_dan_stok_tidak_berubah(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Pending', 10, 2);

        $this->delete(route('transaksi.destroy', $transaksi));
        $voucher->forceFill(['digunakan' => 5])->save();

        $this->post(route('transaksi.restore', $transaksi->id))
            ->assertSessionHas('error', 'Gagal memulihkan transaksi: Kuota voucher tidak mencukupi untuk mengaktifkan kembali transaksi ini.');

        $this->assertSoftDeleted($transaksi);
        // Stok sudah dipotong sebelum cek voucher, lalu di-rollback bersama transaksi DB.
        $this->assertSame(12, $event->fresh()->jumlah_tiket);
        $this->assertSame(5, $voucher->fresh()->digunakan);
    }

    public function test_memulihkan_data_lama_hanya_mengambil_stok_dan_tidak_menyentuh_voucher(): void
    {
        $this->actingAs(User::factory()->create());
        // Dihapus dengan aturan lama: stok sudah ditambah (10 -> 12), voucher tidak dilepas, penanda null.
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Pending', 12, 2);
        $transaksi->delete();

        $this->post(route('transaksi.restore', $transaksi->id))->assertSessionHas('success');

        $this->assertNotSoftDeleted($transaksi);
        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(2, $voucher->fresh()->digunakan);
    }

    public function test_memulihkan_data_lama_failed_mengoreksi_stok_yang_dulu_ditambah_dua_kali(): void
    {
        $this->actingAs(User::factory()->create());
        // Aturan lama menambah stok lagi saat transaksi Failed dihapus (10 -> 12).
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Failed', 12, 0);
        $transaksi->delete();

        $this->post(route('transaksi.restore', $transaksi->id))->assertSessionHas('success');

        $this->assertSame(10, $event->fresh()->jumlah_tiket);
        $this->assertSame(0, $voucher->fresh()->digunakan);
    }

    public function test_hapus_dan_pulihkan_transaksi_dari_event_yang_sudah_dihapus_tetap_seimbang(): void
    {
        $this->actingAs(User::factory()->create());
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Success');
        $event->delete();

        $this->delete(route('transaksi.destroy', $transaksi))->assertSessionHas('success');
        $this->assertSame(12, Event::withTrashed()->find($event->id)->jumlah_tiket);

        $this->post(route('transaksi.restore', $transaksi->id))->assertSessionHas('success');

        $this->assertNotSoftDeleted($transaksi);
        $this->assertSame(10, Event::withTrashed()->find($event->id)->jumlah_tiket);
        $this->assertSame(2, $voucher->fresh()->digunakan);
    }

    public function test_voucher_yang_dihapus_di_antara_hapus_dan_pulihkan_tetap_seimbang(): void
    {
        $this->actingAs(User::factory()->create());
        [, $voucher, $transaksi] = $this->transaksiDenganVoucher('Pending');

        $this->delete(route('transaksi.destroy', $transaksi));
        $voucher->delete();
        $this->post(route('transaksi.restore', $transaksi->id))->assertSessionHas('success');

        $this->assertSame(2, KodeVoucher::withTrashed()->find($voucher->id)->digunakan);
    }

    public function test_memulihkan_data_lama_ditolak_saat_stok_sudah_terjual(): void
    {
        $this->actingAs(User::factory()->create());
        // Data lama (penanda null): stok yang dulu ditambah sudah terjual, tersisa 1 dari 2 yang dibutuhkan.
        [$event, $voucher, $transaksi] = $this->transaksiDenganVoucher('Success', 1, 2);
        $transaksi->delete();

        $this->post(route('transaksi.restore', $transaksi->id))
            ->assertSessionHas('error', 'Gagal memulihkan transaksi: Stok tiket tidak mencukupi untuk mengaktifkan kembali transaksi ini.');

        $this->assertSoftDeleted($transaksi);
        $this->assertSame(1, $event->fresh()->jumlah_tiket);
        $this->assertSame(2, $voucher->fresh()->digunakan);
    }
}
