<?php

namespace App\Services;

use App\Exceptions\CheckoutRejectedException;
use App\Models\Event;
use App\Models\KodeVoucher;
use App\Models\Payment;
use App\Models\Transaksi;
use App\Models\Volunteer;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CheckoutService
{
    public function __construct(
        protected MidtransService $midtransService,
        protected ServiceFeeCalculator $serviceFee
    ) {}

    /**
     * Proses checkout: potong stok, buat transaksi, attach volunteer, redeem voucher, buat snap token.
     * Total pembayaran dihitung server-side; jangan percaya nilai dari client.
     *
     * @param  array<int, array{name: string, email: string, telepon: string, jenis_kelamin?: string, domisili?: string, ukuran_baju?: string}>  $pengunjung
     * @param  array<string, mixed>  $tracking  Atribut UTM dari UtmData::toAttributes().
     * @throws CheckoutRejectedException  Ditolak aturan bisnis; pesannya untuk pembeli.
     * @throws \Exception
     */
    public function process(
        Event $event,
        int $jumlahTiket,
        Payment $payment,
        array $pengunjung,
        ?string $voucherCode = null,
        ?int $customerId = null,
        array $tracking = []
    ): Transaksi {
        if (! $payment->status || $payment->type !== 'midtrans') {
            throw new CheckoutRejectedException('Metode pembayaran tidak tersedia.');
        }

        if (! $event->isActive()) {
            throw new CheckoutRejectedException('Event sudah sold out.');
        }

        // ── Fase 1: Semua operasi DB dalam satu transaction pendek ────────────
        $transaksi     = null;
        $appliedVoucher = null;

        try {
            DB::transaction(function () use (
                $event, $jumlahTiket, $payment, $pengunjung, $voucherCode, $customerId, $tracking,
                &$transaksi, &$appliedVoucher
            ) {
                // 1. Potong stok secara atomik
                $affected = Event::where('id', $event->id)
                    ->where('status', true)
                    ->where('jumlah_tiket', '>=', $jumlahTiket)
                    ->decrement('jumlah_tiket', $jumlahTiket);

                if ($affected === 0) {
                    throw new CheckoutRejectedException('Tiket sudah sold out atau jumlah tiket tidak mencukupi.');
                }

                // 2. Proses voucher
                $voucherId         = null;
                $discountPerTicket = 0;
                $komisiFundraiser  = 0;

                if ($voucherCode) {
                    $appliedVoucher = KodeVoucher::where('kode', strtoupper(trim($voucherCode)))
                        ->where('id_event', $event->id)
                        ->where('status', true)
                        ->where('tanggal_kadaluarsa', '>=', now()->startOfDay())
                        ->lockForUpdate()
                        ->first();

                    if ($appliedVoucher) {
                        // Sebelum cek kuota: kuota terakhir bisa jadi dipegang pesanan Pending pembeli ini sendiri.
                        $emailUtama    = $pengunjung[0]['email'];
                        $statusPesanan = Transaksi::where('id_voucher', $appliedVoucher->id)
                            ->where('email', $emailUtama)
                            ->whereIn('status_pembayaran', ['Pending', 'Success'])
                            ->pluck('status_pembayaran');
                        if ($statusPesanan->contains('Success')) {
                            throw new CheckoutRejectedException('Voucher ini sudah pernah digunakan oleh email ' . $emailUtama . '.');
                        }
                        if ($statusPesanan->isNotEmpty()) {
                            // Voucher eksternal sudah hangus di partner saat checkout, jadi tidak bisa dicoba lagi.
                            throw new CheckoutRejectedException($appliedVoucher->is_external
                                ? 'Masih ada pesanan belum dibayar dengan voucher ini. Selesaikan pembayarannya.'
                                : 'Masih ada pesanan belum dibayar dengan voucher ini. Selesaikan pembayarannya, atau coba lagi setelah pesanan itu otomatis dibatalkan.', CheckoutRejectedException::VOUCHER_PENDING);
                        }

                        $remaining = $appliedVoucher->kuota - $appliedVoucher->digunakan;
                        if ($remaining < $jumlahTiket) {
                            throw new CheckoutRejectedException("Kuota voucher tidak mencukupi. Tersisa {$remaining} kuota, dibutuhkan {$jumlahTiket}.");
                        }

                        if ($appliedVoucher->id_fundraiser_program) {
                            $komisiFundraiser = $this->fundraiserKomisi($appliedVoucher, $jumlahTiket, $emailUtama, $customerId);
                        }

                        $voucherId         = $appliedVoucher->id;
                        $discountPerTicket = $appliedVoucher->nilai_diskon;
                        $appliedVoucher->increment('digunakan', $jumlahTiket);
                    }
                }

                // 3. Hitung total server-side: subtotal tiket (setelah voucher) + biaya layanan metode bayar
                $subtotal        = max(0, ($event->harga - $discountPerTicket) * $jumlahTiket);
                $biayaLayanan    = $this->serviceFee->calculate($payment, $subtotal, $jumlahTiket);
                $totalPembayaran = $subtotal + $biayaLayanan['amount'];

                // 4. Buat transaksi. Data pengunjung disimpan mentah — volunteer & pivot
                // baru dibuat oleh materializeVolunteers() saat status_pembayaran = Success,
                // supaya transaksi gagal/expired tidak pernah meninggalkan data personal.
                $invoice   = $this->generateInvoice();
                $utamaData = $pengunjung[0];

                $transaksi = Transaksi::create($tracking + [
                    'id_event'           => $event->id,
                    'invoice'            => $invoice,
                    'jumlah_tiket'       => $jumlahTiket,
                    'subtotal'           => $subtotal,
                    'biaya_layanan'      => $biayaLayanan['amount'],
                    'biaya_layanan_tipe' => $biayaLayanan['tipe'],
                    'biaya_layanan_nilai' => $biayaLayanan['nilai'],
                    'total_pembayaran'   => $totalPembayaran,
                    'komisi_fundraiser'  => $komisiFundraiser,
                    'name'            => $utamaData['name'],
                    'telepon'            => $this->formatPhone($utamaData['telepon']),
                    'email'              => $utamaData['email'],
                    'status_pembayaran'  => 'Pending',
                    'tanggal_register'   => now(),
                    'tanggal_pembayaran' => null,
                    'id_payment'         => $payment->id,
                    'id_voucher'         => $voucherId,
                    'id_customer'        => $customerId,
                    'pengunjung_data'    => $pengunjung,
                ]);
            });
        } catch (CheckoutRejectedException $e) {
            // Dicatat sekali oleh controller sebagai info.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Checkout process gagal (fase DB): ' . $e->getMessage(), [
                'event_id'     => $event->id ?? null,
                'jumlah_tiket' => $jumlahTiket,
                'voucher_code' => $voucherCode,
            ]);
            throw $e;
        }

        // ── Fase 2: HTTP call DI LUAR transaction ─────────────────────────────
        // Jika gagal di sini, compensating transaction: release reservation.

        try {
            // 6. Redeem voucher eksternal
            if ($appliedVoucher && $appliedVoucher->is_external) {
                $this->redeemExternalVoucher($appliedVoucher, $transaksi);
            }

            // 7. Generate instruksi pembayaran Midtrans
            $transaksi->load('event');
            $this->createPaymentInstrument($transaksi, $payment);

        } catch (\Throwable $e) {
            // Compensating transaction lebih dulu: kembalikan stok + kuota voucher + hapus transaksi.
            // Dijalankan sebelum logging supaya kegagalan menulis log tidak meninggalkan transaksi yatim.
            DB::transaction(function () use ($transaksi) {
                $this->releaseReservation($transaksi);
                $transaksi->forceDelete();
            });

            Log::error('Checkout process gagal (fase HTTP), reservasi dilepas: ' . $e->getMessage(), [
                'invoice'      => $transaksi->invoice,
                'event_id'     => $event->id,
                'voucher_code' => $voucherCode,
            ]);

            throw $e;
        }

        Log::info('Transaction created', [
            'invoice'         => $transaksi->invoice,
            'event_id'        => $event->id,
            'total'           => $transaksi->total_pembayaran,
            'biaya_layanan'   => $transaksi->biaya_layanan,
            'ticket_count'    => $jumlahTiket,
            'voucher_applied' => $transaksi->id_voucher !== null,
            'payment_type'    => $payment->type,
        ]);

        return $transaksi;
    }

    /**
     * Ganti metode pembayaran pesanan Pending. Midtrans tidak mengizinkan order_id dipakai ulang,
     * jadi dibuat transaksi pengganti yang mewarisi peserta, voucher, dan subtotal pesanan lama;
     * hanya biaya layanan yang dihitung ulang.
     *
     * Pengganti dibuat dengan status Failed (tanpa reservasi) dan baru menjadi Pending saat
     * reservasinya dipindahkan. Jadi bila proses berhenti di tengah jalan, stok tetap benar dan
     * pesanan lama tetap berlaku selama tagihannya belum dibatalkan.
     *
     * Pemanggil wajib mencegah dua penggantian berjalan bersamaan untuk invoice yang sama.
     *
     * @throws CheckoutRejectedException
     */
    public function changePaymentMethod(Transaksi $lama, Payment $payment): Transaksi
    {
        if (! $payment->status || $payment->type !== 'midtrans' || ! $payment->midtrans_payment_type) {
            throw new CheckoutRejectedException('Metode pembayaran tidak tersedia.');
        }

        // Pesanan Snap (portal lama) memilih metodenya di popup Midtrans.
        if ($lama->status_pembayaran !== 'Pending' || empty($lama->payment_instructions)) {
            throw new CheckoutRejectedException('Metode pembayaran pesanan ini tidak bisa diganti lagi.');
        }

        if ((int) $lama->id_payment === (int) $payment->id) {
            throw new CheckoutRejectedException('Pesanan ini sudah memakai metode pembayaran tersebut.');
        }

        $this->pastikanMasihBisaDiganti($lama);

        $biayaLayanan = $this->serviceFee->calculate($payment, (int) $lama->subtotal, $lama->jumlah_tiket);

        // tanggal_register ikut disalin: batas waktu mengganti dihitung dari pesanan pertama.
        $baru = $lama->replicate([
            'id_pengganti', 'public_token', 'snap_token', 'payment_instructions', 'tanggal_pembayaran',
            'meta_purchase_sent_at', 'reservasi_dilepas_saat_hapus',
        ])->unsetRelations()->fill([
            'invoice'             => $this->generateInvoice(),
            'status_pembayaran'   => 'Failed',
            'id_payment'          => $payment->id,
            'biaya_layanan'       => $biayaLayanan['amount'],
            'biaya_layanan_tipe'  => $biayaLayanan['tipe'],
            'biaya_layanan_nilai' => $biayaLayanan['nilai'],
            'total_pembayaran'    => (int) $lama->subtotal + $biayaLayanan['amount'],
        ]);
        $baru->save();

        try {
            // Tagihan baru dibuat sebelum yang lama dibatalkan: metode yang bermasalah tidak
            // boleh menghilangkan pesanan yang masih bisa dibayar.
            try {
                $this->createPaymentInstrument($baru, $payment);
            } catch (\Exception $e) {
                throw new CheckoutRejectedException('Metode pembayaran ini sedang bermasalah. Pesananmu yang sekarang masih berlaku, atau pilih metode lain.');
            }

            match ($this->midtransService->cancelCharge($lama->invoice)) {
                MidtransService::CANCEL_DIBATALKAN => null,
                MidtransService::CANCEL_LUNAS => throw $this->sudahDibayar(),
                default => throw new CheckoutRejectedException('Metode pembayaran belum bisa diganti. Coba lagi sebentar lagi.'),
            };

            $this->pindahkanReservasi($lama, $baru);
        } catch (\Throwable $e) {
            $this->buangPengganti($baru);

            throw $e;
        }

        Log::info('Metode pembayaran diganti', [
            'invoice_lama' => $lama->invoice,
            'invoice_baru' => $baru->invoice,
            'channel'      => $payment->midtrans_payment_type,
            'total'        => $baru->total_pembayaran,
        ]);

        return $baru;
    }

    /**
     * Tiap penggantian membuat tagihan dengan masa bayar baru. Tanpa batas, satu pesanan bisa menahan
     * stok dan harga lama terus-menerus.
     *
     * @throws CheckoutRejectedException
     */
    private function pastikanMasihBisaDiganti(Transaksi $lama): void
    {
        $batasBayar = $lama->payment_instructions['expiry_time'] ?? null;
        if ($batasBayar && rescue(fn () => Carbon::parse($batasBayar)->isPast(), false, false)) {
            throw new CheckoutRejectedException('Waktu pembayaran pesanan ini sudah habis. Silakan buat pesanan baru.');
        }

        if ($lama->tanggal_register?->lt(now()->subMinutes(config('midtrans.change_method_max_minutes')))) {
            throw new CheckoutRejectedException('Batas waktu mengganti metode sudah lewat. Selesaikan pembayaran dengan metode yang sekarang.');
        }

        if (! $lama->event?->status) {
            throw new CheckoutRejectedException('Event ini sudah ditutup, jadi metode pembayarannya tidak bisa diganti.');
        }
    }

    /**
     * Bersihkan pengganti yang batal dipakai supaya tidak tampil sebagai pesanan gagal. Barisnya hanya
     * disimpan bila tagihannya mungkin masih bisa dibayar, karena webhook perlu menemukannya.
     */
    private function buangPengganti(Transaksi $baru): void
    {
        $hasil = $this->midtransService->cancelCharge($baru->invoice);

        if (in_array($hasil, [MidtransService::CANCEL_DIBATALKAN, MidtransService::CANCEL_TIDAK_ADA], true)) {
            $baru->forceDelete();

            return;
        }

        $baru->update(['meta_tracking' => null]);
    }

    private function pindahkanReservasi(Transaksi $lama, Transaksi $baru): void
    {
        try {
            DB::transaction(function () use ($lama, $baru) {
                $fresh = Transaksi::whereKey($lama->id)->lockForUpdate()->firstOrFail();

                if ($fresh->status_pembayaran === 'Success') {
                    throw $this->sudahDibayar();
                }

                // Lock cache bisa habis selagi permintaan lain masih menunggu Midtrans.
                if ($fresh->digantikan()) {
                    throw new CheckoutRejectedException('Metode pembayaran pesanan ini sudah diganti.');
                }

                // Pending: stok dan kuota tidak disentuh, reservasinya berpindah ke pengganti.
                if ($fresh->status_pembayaran !== 'Pending') {
                    // Webhook "cancel" tiba lebih dulu dan sudah melepas reservasi, jadi ambil lagi.
                    $this->reserveReservation($baru);

                    $voucherTerpakai = $baru->id_voucher && Transaksi::where('id_voucher', $baru->id_voucher)
                        ->where('email', $baru->email)
                        ->whereIn('status_pembayaran', ['Pending', 'Success'])
                        ->exists();
                    if ($voucherTerpakai) {
                        throw new \RuntimeException('Voucher sudah dipakai pesanan lain dengan email yang sama.');
                    }
                }

                $fresh->update(['status_pembayaran' => 'Failed', 'meta_tracking' => null, 'id_pengganti' => $baru->id]);
                $baru->update(['status_pembayaran' => 'Pending']);
            });
        } catch (CheckoutRejectedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Ganti metode pembayaran gagal setelah tagihan lama dibatalkan', [
                'invoice_lama' => $lama->invoice,
                'invoice_baru' => $baru->invoice,
                'error'        => $e->getMessage(),
            ]);

            throw new CheckoutRejectedException('Pesanan lama sudah dibatalkan, tetapi penggantinya gagal dibuat. Silakan buat pesanan baru.');
        }
    }

    private function sudahDibayar(): CheckoutRejectedException
    {
        return new CheckoutRejectedException('Pembayaran pesanan ini sudah diterima, jadi metodenya tidak bisa diganti.');
    }

    private function generateInvoice(): string
    {
        return date('YmdHis') . uniqid();
    }

    /**
     * Buat (atau pakai ulang) Volunteer dari pengunjung_data transaksi dan pasang pivotnya.
     * Dipanggil hanya saat status_pembayaran sudah/akan menjadi Success — panggilan berulang
     * aman (idempotent) karena Volunteer dicari per email dan pivot pakai syncWithoutDetaching.
     *
     * @return \Illuminate\Support\Collection<int, Volunteer>
     */
    public function materializeVolunteers(Transaksi $transaksi): \Illuminate\Support\Collection
    {
        $pengunjung = $transaksi->pengunjung_data ?? [];
        $volunteers = collect();

        foreach ($pengunjung as $p) {
            $volunteer = $this->resolveVolunteer($p);

            if (! $volunteer->wasRecentlyCreated) {
                $updates = [];
                if (empty($volunteer->jenis_kelamin) && ! empty($p['jenis_kelamin'])) {
                    $updates['jenis_kelamin'] = $p['jenis_kelamin'];
                }
                // Domisili bisa berubah (pindah kota), jadi selalu pakai isian terbaru.
                if (! empty($p['domisili']) && $volunteer->domisili !== $p['domisili']) {
                    $updates['domisili'] = $p['domisili'];
                }
                if ($updates) {
                    $volunteer->update($updates);
                }
            }
            // Ukuran baju per event, jadi disimpan di pivot transaksi-volunteer.
            $transaksi->volunteers()->syncWithoutDetaching([
                $volunteer->id => ['ukuran_baju' => $p['ukuran_baju'] ?? null],
            ]);
            $volunteers->push($volunteer);
        }

        return $volunteers;
    }

    /**
     * Cari volunteer berdasarkan email, termasuk yang sudah di-soft-delete, lalu restore kalau perlu.
     *
     * `volunteers.email` UNIQUE sementara modelnya soft delete, jadi `firstOrCreate` biasa akan
     * menabrak unique constraint kalau email itu pernah dihapus admin. Karena method ini dipanggil
     * dari webhook Midtrans saat pembayaran Success, exception di sini membuat transaksi ter-rollback
     * dan tetap Pending padahal uangnya sudah masuk — jadi datanya harus dicari dengan withTrashed().
     *
     * Create dibungkus try/catch untuk kasus dua webhook/checkout dengan email sama yang masuk
     * bersamaan: yang kalah balapan mengambil baris yang baru saja dibuat alih-alih gagal.
     *
     * @param  array{name: string, email: string, telepon: string, jenis_kelamin?: string, domisili?: string}  $p
     */
    protected function resolveVolunteer(array $p): Volunteer
    {
        $volunteer = Volunteer::withTrashed()->where('email', $p['email'])->first();

        if ($volunteer) {
            if ($volunteer->trashed()) {
                $volunteer->restore();

                Log::info('Volunteer dipulihkan otomatis saat materialize', [
                    'volunteer_id' => $volunteer->id,
                    'email'        => $p['email'],
                ]);
            }

            return $volunteer;
        }

        $attributes = [
            'email'         => $p['email'],
            'name'          => $p['name'],
            'telepon'       => $p['telepon'],
            'jenis_kelamin' => $p['jenis_kelamin'] ?? null,
            'domisili'      => $p['domisili'] ?? null,
        ];

        try {
            return Volunteer::create($attributes);
        } catch (UniqueConstraintViolationException $e) {
            $volunteer = Volunteer::withTrashed()->where('email', $p['email'])->first();

            if (! $volunteer) {
                throw $e;
            }

            if ($volunteer->trashed()) {
                $volunteer->restore();
            }

            return $volunteer;
        }
    }

    /**
     * Kembalikan sumber daya yang direservasi saat checkout ketika transaksi batal/gagal/expired:
     * stok tiket dan kuota voucher internal. Voucher eksternal tidak punya endpoint pembatalan,
     * jadi hanya dicatat untuk rekonsiliasi manual.
     *
     * Pemanggil bertanggung jawab memastikan transaksi memang masih 'Pending' (belum pernah dirilis)
     * dan menjalankan ini di dalam DB transaction agar konsisten dengan perubahan status.
     */
    public function releaseReservation(Transaksi $transaksi): void
    {
        // 1. Kembalikan stok tiket. withTrashed: event yang di-soft-delete tetap dicatat, supaya
        //    stoknya seimbang dengan reserveReservation() bila event dan transaksinya dipulihkan.
        if ($transaksi->id_event) {
            Event::withTrashed()->where('id', $transaksi->id_event)
                ->increment('jumlah_tiket', $transaksi->jumlah_tiket);
        }

        // 2. Kembalikan kuota voucher internal
        if ($transaksi->id_voucher) {
            $voucher = KodeVoucher::withTrashed()->where('id', $transaksi->id_voucher)
                ->lockForUpdate()
                ->first();

            if ($voucher) {
                // Jangan sampai negatif walau ada anomali data.
                $restore = min($transaksi->jumlah_tiket, $voucher->digunakan);
                if ($restore > 0) {
                    $voucher->decrement('digunakan', $restore);
                }

                if ($voucher->is_external) {
                    Log::warning('Voucher eksternal terpakai pada transaksi gagal; perlu rekonsiliasi manual (tidak ada endpoint pembatalan).', [
                        'invoice' => $transaksi->invoice,
                        'kode'    => $voucher->kode,
                    ]);
                }
            }
        }

        Log::info('Reservasi transaksi dikembalikan', [
            'invoice'      => $transaksi->invoice,
            'event_id'     => $transaksi->id_event,
            'ticket_count' => $transaksi->jumlah_tiket,
            'voucher_id'   => $transaksi->id_voucher,
        ]);
    }

    /**
     * Kebalikan dari releaseReservation(): pakai lagi stok tiket dan kuota voucher yang
     * sebelumnya dilepas, dipakai saat transaksi Failed diaktifkan kembali (admin ke Pending/Success,
     * atau webhook pembayaran telat). Melempar exception jika stok/kuota voucher sudah terpakai transaksi lain sejak
     * dilepas — pemanggil wajib menjalankan ini di dalam DB transaction yang sama dengan
     * perubahan status (dengan row lock) agar konsisten dan tidak balapan dengan checkout lain.
     */
    public function reserveReservation(Transaksi $transaksi): void
    {
        if ($transaksi->id_event) {
            $affected = Event::withTrashed()->where('id', $transaksi->id_event)
                ->where('jumlah_tiket', '>=', $transaksi->jumlah_tiket)
                ->decrement('jumlah_tiket', $transaksi->jumlah_tiket);

            if ($affected === 0) {
                throw new \Exception('Stok tiket tidak mencukupi untuk mengaktifkan kembali transaksi ini.');
            }
        }

        if ($transaksi->id_voucher) {
            $voucher = KodeVoucher::withTrashed()->where('id', $transaksi->id_voucher)
                ->lockForUpdate()
                ->first();

            if ($voucher) {
                $remaining = $voucher->kuota - $voucher->digunakan;
                if ($remaining < $transaksi->jumlah_tiket) {
                    throw new \Exception('Kuota voucher tidak mencukupi untuk mengaktifkan kembali transaksi ini.');
                }
                $voucher->increment('digunakan', $transaksi->jumlah_tiket);
            }
        }

        Log::info('Reservasi transaksi diaktifkan kembali', [
            'invoice'      => $transaksi->invoice,
            'event_id'     => $transaksi->id_event,
            'ticket_count' => $transaksi->jumlah_tiket,
            'voucher_id'   => $transaksi->id_voucher,
        ]);
    }

    /**
     * Komisi fundraiser untuk transaksi ini (snapshot, per tiket x jumlah tiket).
     * Fundraiser tidak boleh memakai kodenya sendiri, baik lewat akun yang sama
     * maupun lewat email akunnya.
     */
    private function fundraiserKomisi(KodeVoucher $voucher, int $jumlahTiket, string $emailUtama, ?int $customerId): int
    {
        $voucher->loadMissing('fundraiserProgram', 'customer');
        $owner = $voucher->customer;

        if ($owner && ($owner->id === $customerId || strcasecmp($owner->email, $emailUtama) === 0)) {
            throw new CheckoutRejectedException('Kode fundraiser tidak bisa dipakai oleh pemilik kodenya sendiri.');
        }

        return (int) ($voucher->fundraiserProgram?->nilai_komisi ?? 0) * $jumlahTiket;
    }

    private function formatPhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }
        if (!str_starts_with($phone, '62')) {
            $phone = '62' . $phone;
        }
        return '+' . $phone;
    }

    private function createPaymentInstrument(Transaksi $transaksi, Payment $payment): void
    {
        try {
            $transaksi->load('event');

            if ($payment->midtrans_payment_type) {
                $instructions = $this->midtransService->charge($transaksi, $payment);
                $this->assertPaymentInstructions($payment, $instructions);

                $transaksi->update(['payment_instructions' => $instructions]);
                $transaksi->payment_instructions = $instructions;

                return;
            }

            $snapToken = $this->midtransService->createSnapToken($transaksi);
            if (! is_string($snapToken) || trim($snapToken) === '') {
                throw new \RuntimeException('Midtrans Snap token kosong.');
            }

            $transaksi->update(['snap_token' => $snapToken]);
            $transaksi->snap_token = $snapToken;
        } catch (\Throwable $e) {
            Log::error('Gagal membuat instruksi pembayaran Midtrans', [
                'invoice' => $transaksi->invoice,
                'channel' => $payment->midtrans_payment_type,
                'error'   => $e->getMessage(),
            ]);

            throw new \Exception('Gagal membuat instruksi pembayaran. Silakan coba lagi.');
        }
    }

    /**
     * @param array<string, mixed> $instructions
     */
    private function assertPaymentInstructions(Payment $payment, array $instructions): void
    {
        $channel = $payment->midtrans_payment_type;

        $missing = match ($channel) {
            'bank_transfer' => empty($instructions['bank']) || empty($instructions['va_number']),
            'echannel'      => empty($instructions['bill_key']) || empty($instructions['biller_code']),
            'qris'          => empty($instructions['qr_url']),
            'gopay', 'shopeepay' => empty($instructions['deeplink_url']) && empty($instructions['qr_url']),
            default         => true,
        };

        if ($missing) {
            throw new \RuntimeException("Instruksi pembayaran Midtrans tidak lengkap untuk channel {$channel}.");
        }
    }

    private function redeemExternalVoucher(KodeVoucher $voucher, Transaksi $transaksi): void
    {
        $cfg = config('services.chatkebaikan');
        $url = $cfg['redeem_url'] ?? '';

        if (empty($url)) {
            throw new \Exception('Endpoint redeem voucher eksternal belum dikonfigurasi.');
        }

        $method  = strtoupper($cfg['redeem_method'] ?? 'POST');
        $payload = ['kode' => $voucher->kode];

        $response = Http::timeout($cfg['timeout'])
            ->acceptJson()
            ->withOptions(['allow_redirects' => ['strict' => true]])
            ->send($method, $url, ['json' => $payload]);

        if (!$response->successful()) {
            Log::error('External voucher redeem failed', [
                'kode'    => $voucher->kode,
                'invoice' => $transaksi->invoice,
                'status'  => $response->status(),
            ]);
            throw new \Exception('Gagal redeem voucher eksternal (HTTP ' . $response->status() . ').');
        }

        Log::info('External voucher redeemed', [
            'kode'    => $voucher->kode,
            'invoice' => $transaksi->invoice,
        ]);
    }
}