<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Transaksi;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PaymentForceDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_hapus_permanen_ditolak_saat_payment_masih_dipakai_transaksi(): void
    {
        $this->actingAs(User::factory()->create());
        $payment = Payment::factory()->create();
        $aktif = Transaksi::factory()->create(['id_payment' => $payment->id]);
        $terhapus = Transaksi::factory()->create(['id_payment' => $payment->id]);
        $terhapus->delete();
        $payment->delete();

        $this->delete(route('payment.forceDelete', $payment->id))
            ->assertRedirect(route('payment.trashed'))
            ->assertSessionHas('error', 'Payment tidak bisa dihapus permanen karena masih dipakai 2 transaksi.');

        $this->assertSoftDeleted($payment);
        $this->assertNotSoftDeleted($aktif);
        $this->assertSoftDeleted($terhapus);
    }

    public function test_hapus_permanen_berhasil_saat_payment_tidak_dipakai(): void
    {
        $this->actingAs(User::factory()->create());
        $payment = Payment::factory()->create();
        $payment->delete();

        $this->delete(route('payment.forceDelete', $payment->id))->assertSessionHas('success');

        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);
    }

    public function test_database_menolak_hapus_payment_yang_masih_dipakai_transaksi(): void
    {
        $payment = Payment::factory()->create();
        Transaksi::factory()->create(['id_payment' => $payment->id]);

        $this->expectException(QueryException::class);

        $payment->forceDelete();
    }

    public function test_memulihkan_payment_menghapus_cache_metode_pembayaran(): void
    {
        $this->actingAs(User::factory()->create());
        $payment = Payment::factory()->create();
        $payment->delete();
        Cache::put('active_payment_methods', 'lama');
        Cache::put('portal_snap_payment_method', 'lama');

        $this->post(route('payment.restore', $payment->id))->assertSessionHas('success');

        $this->assertFalse(Cache::has('active_payment_methods'));
        $this->assertFalse(Cache::has('portal_snap_payment_method'));
    }
}
