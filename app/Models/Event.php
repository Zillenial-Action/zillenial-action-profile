<?php

namespace App\Models;

use App\Services\DescriptionImageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Class Event
 *
 * Represents an event that users can register for and purchase tickets.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $mitra
 * @property string|null $website
 * @property string|null $deskripsi
 * @property string|null $syarat_tiket
 * @property string|null $pesan_email_tiket
 * @property string|null $kontak_whatsapp_tiket
 * @property string|null $kontak_email_tiket
 * @property string|null $kontak_website_tiket
 * @property array<int, string>|null $benefits
 * @property array<int, array<string, string>>|null $agenda
 * @property bool $ada_baju
 * @property array<int, string>|null $ukuran_baju
 * @property bool $status
 * @property bool $tampil_di_beranda
 * @property \Carbon\Carbon $waktu_mulai
 * @property \Carbon\Carbon $waktu_berakhir
 * @property string|null $nama_tempat
 * @property string|null $alamat
 * @property string|null $direction
 * @property string|null $kota
 * @property int $jumlah_tiket
 * @property int $remaining_tickets
 * @property bool $is_sold_out
 * @property int $harga
 * @property string|null $image
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 * @property \Carbon\Carbon|null $deleted_at
 */
class Event extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Ukuran baju yang tampil sebagai checklist di form admin; admin bisa menambah ukuran lain.
     */
    public const UKURAN_BAJU_PRESET = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL'];

    /**
     * Ukuran yang dicentang untuk event baru, sekaligus fallback event lama yang belum punya daftar.
     */
    public const UKURAN_BAJU_DEFAULT = ['XXS', 'XS', 'S', 'M', 'L', 'XL'];

    /**
     * Jumlah maksimal event yang boleh dipilih admin untuk daftar Social Trip di beranda Sostrip.
     */
    public const MAKS_BERANDA = 5;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'slug',
        'mitra',
        'website',
        'deskripsi',
        'syarat_tiket',
        'pesan_email_tiket',
        'kontak_whatsapp_tiket',
        'kontak_email_tiket',
        'kontak_website_tiket',
        'benefits',
        'agenda',
        'ada_baju',
        'ukuran_baju',
        'status',
        'tampil_di_beranda',
        'waktu_mulai',
        'waktu_berakhir',
        'nama_tempat',
        'alamat',
        'direction',
        'kota',
        'jumlah_tiket',
        'harga',
        'image',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'deleted_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'boolean',
        'tampil_di_beranda' => 'boolean',
        'waktu_mulai' => 'datetime',
        'waktu_berakhir' => 'datetime',
        'jumlah_tiket' => 'integer',
        'harga' => 'integer',
        'benefits' => 'array',
        'agenda' => 'array',
        'ada_baju' => 'boolean',
        'ukuran_baju' => 'array',
    ];

    /**
     * Boot the model.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Event $event) {
            if (empty($event->slug)) {
                $event->slug = $event->generateUniqueSlug($event->name);
            }
        });

        static::updating(function (Event $event) {
            // Only regenerate slug if name changed and slug wasn't manually set
            if ($event->isDirty('name') && !$event->isDirty('slug')) {
                $event->slug = $event->generateUniqueSlug($event->name, $event->id);
            }
        });

        // Gambar yang dihapus dari deskripsi ikut dihapus dari disk.
        static::updated(function (Event $event) {
            if ($event->wasChanged('deskripsi')) {
                app(DescriptionImageService::class)->deleteRemoved(
                    $event->getOriginal('deskripsi'),
                    $event->deskripsi,
                    $event->id
                );
            }
        });

        // Soft delete sengaja tidak menghapus gambar agar event masih bisa di-restore utuh.
        static::forceDeleted(function (Event $event) {
            $service = app(DescriptionImageService::class);
            $service->deleteIfUnreferenced($service->extractPaths($event->deskripsi), $event->id);
        });
    }

    /**
     * Generate a unique slug for the event.
     *
     * @param string $name The event name
     * @param int|null $excludeId ID to exclude when checking uniqueness
     * @return string
     */
    public function generateUniqueSlug(string $name, ?int $excludeId = null): string
    {
        $slug = Str::slug($name);
        $originalSlug = $slug;
        $counter = 1;

        while (static::where('slug', $slug)
            ->when($excludeId, fn($query) => $query->where('id', '!=', $excludeId))
            ->withTrashed()
            ->exists()) {
            $slug = $originalSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Get the route key for the model.
     *
     * @return string
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Check active status defensively because some imports may use Y/N values.
     */
    public function isActive(): bool
    {
        $status = $this->getRawOriginal('status');

        if ($status === null && array_key_exists('status', $this->attributes)) {
            $status = $this->attributes['status'];
        }

        if (is_string($status)) {
            $normalized = strtolower(trim($status));

            return in_array($normalized, ['1', 'y', 'yes', 'true', 'aktif', 'active'], true);
        }

        return (bool) $status;
    }

    /**
     * Remaining ticket stock. Checkout already decrements this field atomically.
     */
    public function remainingTickets(): int
    {
        return max(0, (int) $this->jumlah_tiket);
    }

    /**
     * Public sold-out state: inactive events and empty stock are not purchasable.
     */
    public function isSoldOut(): bool
    {
        return ! $this->isActive() || $this->remainingTickets() <= 0;
    }

    /**
     * Ukuran baju yang bisa dipilih volunteer saat checkout; kosong bila event tidak menyediakan baju.
     *
     * @return array<int, string>
     */
    public function shirtSizes(): array
    {
        if (! $this->ada_baju) {
            return [];
        }

        return array_values($this->ukuran_baju ?: self::UKURAN_BAJU_DEFAULT);
    }

    /**
     * Get the transactions for the event.
     */
    public function transaksis(): HasMany
    {
        return $this->hasMany(Transaksi::class, 'id_event');
    }

    /**
     * Ringkasan penjualan dari transaksi Success: pendapatan_bersih (total dibayar dikurangi
     * biaya layanan), total_biaya_layanan, dan tiket_terjual. Bernilai null jika belum ada.
     */
    public function scopeWithPendapatan(Builder $query): Builder
    {
        $sukses = self::hanyaTransaksiSukses();

        return $query
            ->withSum(['transaksis as pendapatan_bersih' => $sukses], 'subtotal')
            ->withSum(['transaksis as total_biaya_layanan' => $sukses], 'biaya_layanan')
            ->withSum(['transaksis as tiket_terjual' => $sukses], 'jumlah_tiket');
    }

    /**
     * Sama seperti scopeWithPendapatan, untuk satu event yang sudah dimuat.
     */
    public function loadPendapatan(): static
    {
        $sukses = self::hanyaTransaksiSukses();

        return $this
            ->loadSum(['transaksis as pendapatan_bersih' => $sukses], 'subtotal')
            ->loadSum(['transaksis as total_biaya_layanan' => $sukses], 'biaya_layanan')
            ->loadSum(['transaksis as tiket_terjual' => $sukses], 'jumlah_tiket');
    }

    private static function hanyaTransaksiSukses(): \Closure
    {
        return fn ($query) => $query->where('status_pembayaran', 'Success');
    }

    /**
     * Get the voucher codes for the event.
     */
    public function kodeVouchers(): HasMany
    {
        return $this->hasMany(KodeVoucher::class, 'id_event');
    }
}
