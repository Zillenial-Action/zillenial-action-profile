<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mencatat apa yang dilepas saat transaksi dihapus, supaya restore bisa membalik persis:
     * true = stok tiket + kuota voucher dilepas, false = tidak ada (transaksi Failed),
     * null = dihapus sebelum kolom ini ada (aturan lama: stok selalu ditambah, voucher tidak dilepas).
     */
    public function up(): void
    {
        if (Schema::hasColumn('transaksis', 'reservasi_dilepas_saat_hapus')) {
            return;
        }

        Schema::table('transaksis', function (Blueprint $table) {
            $table->boolean('reservasi_dilepas_saat_hapus')->nullable()->after('status_pembayaran');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('transaksis', 'reservasi_dilepas_saat_hapus')) {
            Schema::table('transaksis', function (Blueprint $table) {
                $table->dropColumn('reservasi_dilepas_saat_hapus');
            });
        }
    }
};
