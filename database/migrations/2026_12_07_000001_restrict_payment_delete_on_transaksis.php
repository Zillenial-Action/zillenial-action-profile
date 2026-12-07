<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hapus permanen metode pembayaran tidak boleh ikut menghapus transaksinya: ganti
     * ON DELETE CASCADE di transaksis.id_payment menjadi RESTRICT.
     */
    public function up(): void
    {
        $this->setAturanHapus('restrict');
    }

    public function down(): void
    {
        $this->setAturanHapus('cascade');
    }

    private function setAturanHapus(string $aksi): void
    {
        // Nama constraint dicari dari skema: kolom pernah di-rename (payment_id -> id_payment) sehingga
        // namanya bisa berbeda antara database yang di-migrate bertahap dan yang dibuat baru.
        $lama = collect(Schema::getForeignKeys('transaksis'))
            ->first(fn (array $fk) => $fk['columns'] === ['id_payment']);

        Schema::table('transaksis', function (Blueprint $table) use ($lama, $aksi) {
            if ($lama) {
                $table->dropForeign($lama['name']);
            }

            $table->foreign('id_payment')->references('id')->on('payments')->onDelete($aksi);
        });
    }
};
