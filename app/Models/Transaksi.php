<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Class Transaksi
 *
 * Represents a transaction/order for event tickets.
 *
 * @property int $id
 * @property int $event_id
 * @property string $invoice
 * @property int $jumlah_tiket
 * @property int $total_pembayaran
 * @property string $name
 * @property string $email
 * @property string $telepon
 * @property string $status_pembayaran
 * @property \Carbon\Carbon $tanggal_register
 * @property \Carbon\Carbon|null $tanggal_pembayaran
 * @property int|null $payment_id
 * @property int|null $voucher_id
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 * @property \Carbon\Carbon|null $deleted_at
 */
class Transaksi extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'transaksis';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id_event',
        'invoice',
        'jumlah_tiket',
        'subtotal',
        'biaya_layanan',
        'biaya_layanan_tipe',
        'biaya_layanan_nilai',
        'total_pembayaran',
        'komisi_fundraiser',
        'name',
        'email',
        'telepon',
        'status_pembayaran',
        'tanggal_register',
        'tanggal_pembayaran',
        'id_payment',
        'id_voucher',
        'id_customer',
        'id_pengganti',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_data',
        'meta_tracking',
        'meta_purchase_sent_at',
        'public_token',
        'snap_token',
        'payment_instructions',
        'pengunjung_data',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'deleted_at',
        'public_token',
        'meta_tracking',
        'meta_purchase_sent_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'tanggal_register' => 'datetime',
        'tanggal_pembayaran' => 'datetime',
        'jumlah_tiket' => 'integer',
        'subtotal' => 'integer',
        'biaya_layanan' => 'integer',
        'biaya_layanan_nilai' => 'float',
        'total_pembayaran' => 'integer',
        'komisi_fundraiser' => 'integer',
        'status_pembayaran' => 'string',
        'payment_instructions' => 'array',
        'pengunjung_data' => 'array',
        'utm_data' => 'array',
        'meta_tracking' => 'array',
        'meta_purchase_sent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Transaksi $transaksi): void {
            if (empty($transaksi->public_token)) {
                $transaksi->public_token = self::generatePublicToken();
            }

            // Transaksi yang tidak lewat checkout publik (input manual admin, seeder) tidak
            // dikenai biaya layanan: seluruh total adalah harga tiket.
            if ($transaksi->subtotal === null) {
                $transaksi->subtotal = max(0, (int) $transaksi->total_pembayaran - (int) $transaksi->biaya_layanan);
            }
        });
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'invoice';
    }

    /**
     * Check whether the public invoice page should still be accessible.
     */
    public function canAccessInvoice(): bool
    {
        if ($this->status_pembayaran === 'Success') {
            return false;
        }

        if (! $this->tanggal_register) {
            return false;
        }

        return Carbon::parse($this->tanggal_register)->greaterThanOrEqualTo(now()->subDay());
    }

    public static function generatePublicToken(): string
    {
        do {
            $token = Str::random(48);
        } while (self::withTrashed()->where('public_token', $token)->exists());

        return $token;
    }

    public function hasPublicToken(string $token): bool
    {
        if (empty($this->public_token) || $token === '') {
            return false;
        }

        return hash_equals($this->public_token, $token);
    }

    /**
     * Get the event that the transaction belongs to.
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'id_event');
    }

    /**
     * Get the payment method used for the transaction.
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'id_payment');
    }

    /**
     * Get the voucher applied to the transaction.
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(KodeVoucher::class, 'id_voucher');
    }

    /**
     * Get the customer account that placed the transaction, if any.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'id_customer');
    }

    /**
     * Transaksi yang menggantikan transaksi ini saat pembeli mengganti metode pembayaran.
     */
    public function pengganti(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_pengganti');
    }

    /**
     * Transaksi sebelumnya yang digantikan oleh transaksi ini.
     */
    public function menggantikan(): HasOne
    {
        return $this->hasOne(self::class, 'id_pengganti');
    }

    /**
     * Transaksi yang digantikan bukan pesanan gagal. Bila admin mengaktifkannya lagi atau
     * pembayarannya ternyata masuk, statusnya bukan Failed dan ia kembali dihitung.
     */
    public function digantikan(): bool
    {
        return $this->id_pengganti !== null && $this->status_pembayaran === 'Failed';
    }

    /**
     * Pengganti paling akhir; metode pembayaran bisa diganti lebih dari sekali.
     */
    public function penggantiTerakhir(): ?self
    {
        $terakhir = $this->digantikan() ? $this->pengganti : null;

        while ($terakhir?->digantikan() && $terakhir->pengganti) {
            $terakhir = $terakhir->pengganti;
        }

        return $terakhir;
    }

    /**
     * Satu pesanan pembeli = satu baris: abaikan transaksi yang sudah digantikan.
     */
    public function scopeTanpaDigantikan(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('id_pengganti')
            ->orWhere('status_pembayaran', '!=', 'Failed'));
    }

    /**
     * Ukuran baju per peserta untuk tabel admin. Setelah Success diambil dari pivot volunteer;
     * sebelum itu volunteer belum dibuat, jadi diambil dari pengunjung_data.
     *
     * @return array<int, array{name: string, ukuran: string}>
     */
    public function ukuranBajuPeserta(): array
    {
        $rows = $this->volunteers->isNotEmpty()
            ? $this->volunteers->map(fn ($v) => ['name' => $v->name, 'ukuran' => $v->pivot?->ukuran_baju])->all()
            : array_map(fn ($p) => ['name' => $p['name'] ?? '-', 'ukuran' => $p['ukuran_baju'] ?? null], $this->pengunjung_data ?? []);

        return array_values(array_filter($rows, fn ($row) => filled($row['ukuran'])));
    }

    /**
     * Get the volunteers associated with the transaction.
     */
    public function volunteers(): BelongsToMany
    {
        return $this->belongsToMany(Volunteer::class, 'transaksi_volunteers', 'id_transaksi', 'id_volunteer')
            ->withPivot('ukuran_baju')
            ->withTimestamps();
    }
}
