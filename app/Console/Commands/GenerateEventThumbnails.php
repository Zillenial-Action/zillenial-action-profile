<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\ImageService;
use Illuminate\Console\Command;

/**
 * Buat thumbnail untuk poster event yang belum punya. Event baru mendapat thumbnail saat
 * upload; command ini untuk poster lama. Aman dijalankan berulang: yang sudah ada dilewati.
 */
class GenerateEventThumbnails extends Command
{
    protected $signature = 'event:generate-thumbnails
        {--force : Buat ulang thumbnail walau sudah ada}';

    protected $description = 'Buat thumbnail poster event yang belum punya thumbnail.';

    public function handle(ImageService $images): int
    {
        $created = 0;
        $skipped = 0;
        $failed = 0;

        Event::query()
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->orderBy('id')
            ->each(function (Event $event) use ($images, &$created, &$skipped, &$failed) {
                if (!$this->option('force') && $images->thumbnailExists($event->image)) {
                    $skipped++;

                    return;
                }

                if ($images->makeThumbnail($event->image)) {
                    $created++;

                    return;
                }

                // File asli tidak ada di server ini atau bukan gambar yang valid.
                $failed++;
                $this->warn("Gagal: event #{$event->id} ({$event->image})");
            });

        $this->info("Thumbnail dibuat: {$created}, sudah ada: {$skipped}, gagal: {$failed}.");

        return self::SUCCESS;
    }
}
