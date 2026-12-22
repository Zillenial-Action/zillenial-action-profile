<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Transaksi baru yang menggantikan transaksi ini saat pembeli mengganti metode pembayaran.
     */
    public function up(): void
    {
        if (Schema::hasColumn('transaksis', 'id_pengganti')) {
            return;
        }

        Schema::table('transaksis', function (Blueprint $table) {
            $table->foreignId('id_pengganti')
                ->nullable()
                ->after('id_customer')
                ->constrained('transaksis')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('transaksis', 'id_pengganti')) {
            return;
        }

        Schema::table('transaksis', function (Blueprint $table) {
            $table->dropConstrainedForeignId('id_pengganti');
        });
    }
};
