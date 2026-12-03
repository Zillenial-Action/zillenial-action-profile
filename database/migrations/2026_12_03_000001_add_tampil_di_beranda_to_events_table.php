<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Event yang dipilih admin untuk daftar "Social Trip" di beranda Sostrip.
     */
    public function up(): void
    {
        if (! Schema::hasTable('events') || Schema::hasColumn('events', 'tampil_di_beranda')) {
            return;
        }

        Schema::table('events', function (Blueprint $table) {
            $table->boolean('tampil_di_beranda')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'tampil_di_beranda')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropColumn('tampil_di_beranda');
            });
        }
    }
};
