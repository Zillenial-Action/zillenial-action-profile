<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Fallback pengembalian stok/kuota bila webhook expire Midtrans tidak sampai.
        // Tiap 15 menit agar channel expiry pendek (QRIS/e-wallet) tetap dilepas tepat waktu.
        $schedule->command('transaksi:expire-pending')
            ->everyFifteenMinutes()
            // Kunci bawaan bertahan 24 jam. Bila container diganti saat command berjalan, kunci itu
            // tertinggal dan tidak ada pesanan yang di-expire sampai besok.
            ->withoutOverlapping(15);

        // Gambar editor deskripsi yang di-upload tapi tidak jadi disimpan ke event mana pun.
        $schedule->command('event:prune-description-images')
            ->dailyAt('03:00')
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
