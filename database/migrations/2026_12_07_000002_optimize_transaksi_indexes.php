<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index dari analisis database (100 ribu transaksi sintetis):
 * - created_at: urutan daftar, filter, pencarian, dan export transaksi (sebelumnya full scan + filesort).
 * - tanggal_register: filter tanggal admin, laporan UTM, dan pesanan customer.
 * - (id_event, status_pembayaran, created_at): filter transaksi per event dan status.
 * - sent_ticket_emails.sent_at dan volunteers.created_at: urutan halaman daftarnya.
 * Tiga index dihapus karena sama dengan unique index yang sudah ada (biaya tulis tanpa manfaat).
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> tabel => [nama index => kolom] */
    private array $baru = [
        'transaksis' => [
            'transaksis_created_at_index' => ['created_at'],
            'transaksis_tanggal_register_index' => ['tanggal_register'],
            'transaksis_id_event_status_pembayaran_created_at_index' => ['id_event', 'status_pembayaran', 'created_at'],
        ],
        'sent_ticket_emails' => [
            'sent_ticket_emails_sent_at_index' => ['sent_at'],
        ],
        'volunteers' => [
            'volunteers_created_at_index' => ['created_at'],
        ],
    ];

    /**
     * transaksis_id_event_index hanya ada bila migrasi ini pernah di-rollback: down() membuatnya supaya
     * FK id_event tetap punya index (MySQL boleh melepas index implisit FK setelah index komposit
     * yang diawali id_event dibuat). Saat up(), index komposit sudah melayani FK itu.
     *
     * @var array<string, array<string, array<int, string>>> tabel => [nama index duplikat => kolom]
     */
    private array $duplikat = [
        'transaksis' => [
            'transaksis_invoice_index' => ['invoice'],
            'transaksis_id_event_index' => ['id_event'],
        ],
        'events' => ['events_slug_index' => ['slug']],
        'kode_vouchers' => ['kode_vouchers_kode_id_event_index' => ['kode', 'id_event']],
    ];

    public function up(): void
    {
        foreach ($this->baru as $tabel => $indexes) {
            foreach ($indexes as $nama => $kolom) {
                if (! $this->indexExists($tabel, $nama)) {
                    Schema::table($tabel, fn (Blueprint $table) => $table->index($kolom, $nama));
                }
            }
        }

        foreach ($this->duplikat as $tabel => $indexes) {
            foreach (array_keys($indexes) as $nama) {
                if ($this->indexExists($tabel, $nama)) {
                    Schema::table($tabel, fn (Blueprint $table) => $table->dropIndex($nama));
                }
            }
        }
    }

    public function down(): void
    {
        foreach ($this->duplikat as $tabel => $indexes) {
            foreach ($indexes as $nama => $kolom) {
                if (! $this->indexExists($tabel, $nama)) {
                    Schema::table($tabel, fn (Blueprint $table) => $table->index($kolom, $nama));
                }
            }
        }

        foreach ($this->baru as $tabel => $indexes) {
            foreach (array_keys($indexes) as $nama) {
                if ($this->indexExists($tabel, $nama)) {
                    Schema::table($tabel, fn (Blueprint $table) => $table->dropIndex($nama));
                }
            }
        }
    }

    private function indexExists(string $tabel, string $nama): bool
    {
        return collect(Schema::getIndexes($tabel))->contains(fn (array $index) => $index['name'] === $nama);
    }
};
