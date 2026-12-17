<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CheckoutRejectedException;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Payment;
use App\Services\CheckoutService;
use App\Services\MetaConversionsService;
use App\Support\UtmData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class CheckoutController extends Controller
{
    public function __construct(
        protected CheckoutService $checkoutService,
        protected MetaConversionsService $meta
    ) {}

    public function store(Request $request): JsonResponse
    {
        // Ukuran baju hanya diminta untuk event yang menyediakan baju, dan harus salah satu ukuran event itu.
        $ukuranBaju = Event::where('slug', (string) $request->input('event_slug'))
            ->first(['id', 'ada_baju', 'ukuran_baju'])
            ?->shirtSizes() ?? [];
        $adaBaju = $ukuranBaju !== [];

        $data = $request->validate([
            'event_slug'           => 'required|string|exists:events,slug',
            'jumlah_tiket'         => 'required|integer|min:1|max:3',
            'payment_method_id'    => ['required', Rule::exists('payments', 'id')->where(fn ($q) =>
                $q->where('status', true)->where('type', 'midtrans')
            )],
            'voucher_code'         => 'nullable|string|max:100',
            'pengunjung'           => 'required|array|min:1|max:3',
            'pengunjung.*.name'    => ['required', 'string', 'min:3', 'max:100', 'regex:/^[a-zA-Z\s]+$/'],
            'pengunjung.*.telepon' => ['required', 'string', 'min:9', 'max:13', 'regex:/^[0-9]+$/'],
            'pengunjung.*.email'   => ['required', 'email:rfc,dns', 'max:255'],
            'pengunjung.*.jenis_kelamin' => ['nullable', 'string', 'in:Laki-laki,Perempuan'],
            'pengunjung.*.domisili' => ['required', 'string', 'min:2', 'max:100'],
            'pengunjung.*.ukuran_baju' => $adaBaju
                ? ['required', 'string', Rule::in($ukuranBaju)]
                : ['nullable'],
        ], [
            'pengunjung.*.name.required'    => 'Nama wajib diisi.',
            'pengunjung.*.name.min'         => 'Nama minimal 3 karakter.',
            'pengunjung.*.name.regex'       => 'Nama hanya boleh berisi huruf dan spasi.',
            'pengunjung.*.telepon.required' => 'Nomor ponsel wajib diisi.',
            'pengunjung.*.telepon.min'      => 'Nomor ponsel minimal 9 digit.',
            'pengunjung.*.telepon.max'      => 'Nomor ponsel maksimal 13 digit.',
            'pengunjung.*.telepon.regex'    => 'Nomor ponsel hanya boleh berisi angka.',
            'pengunjung.*.email.required'   => 'Email wajib diisi.',
            'pengunjung.*.email.email'      => 'Format email tidak valid.',
            'pengunjung.*.domisili.required' => 'Domisili wajib diisi.',
            'pengunjung.*.domisili.min'     => 'Domisili minimal 2 karakter.',
            'pengunjung.*.domisili.max'     => 'Domisili maksimal 100 karakter.',
            'pengunjung.*.ukuran_baju.required' => 'Ukuran baju wajib dipilih.',
            'pengunjung.*.ukuran_baju.in'   => 'Ukuran baju tidak valid.',
            'payment_method_id.exists'      => 'Metode pembayaran tidak tersedia.',
        ]);

        $data['pengunjung'] = array_map(function (array $p) use ($adaBaju) {
            $p['domisili'] = trim($p['domisili']);
            if (! $adaBaju) {
                unset($p['ukuran_baju']);
            }

            return $p;
        }, $data['pengunjung']);

        if (count($data['pengunjung']) !== (int) $data['jumlah_tiket']) {
            throw ValidationException::withMessages([
                'pengunjung' => 'Jumlah data volunteer harus sama dengan jumlah tiket.',
            ]);
        }

        try {
            $event   = Event::where('slug', $data['event_slug'])->firstOrFail();
            $payment = Payment::where('status', true)
                ->where('type', 'midtrans')
                ->findOrFail($data['payment_method_id']);

            $transaksi = $this->checkoutService->process(
                $event,
                $data['jumlah_tiket'],
                $payment,
                $data['pengunjung'],
                $data['voucher_code'] ?? null,
                // Opsional: guest checkout tetap jalan tanpa token customer.
                $request->user('customer')?->id,
                UtmData::toAttributes($request->input('utm')) + $this->meta->trackingAttributes($request)
            );

            // Pasangan server dari InitiateCheckout di halaman bayar Sostrip (event_id sama).
            $this->meta->initiateCheckout($transaksi);

            return response()->json([
                'success'              => true,
                'order_id'             => $transaksi->invoice,
                'access_token'         => $transaksi->public_token,
                'snap_token'           => $transaksi->snap_token ?? '',
                'payment_channel'      => $payment->midtrans_payment_type,
                'payment_instructions' => $transaksi->payment_instructions,
            ]);
        } catch (CheckoutRejectedException $e) {
            Log::info('API checkout ditolak', [
                'event_slug'   => $data['event_slug'],
                'voucher_code' => preg_replace('/[^A-Za-z0-9_-]/', '', $data['voucher_code'] ?? ''), // cegah entri log palsu
                'alasan'       => $e->getMessage(),
                'ip'           => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ] + ($e->kode ? ['code' => $e->kode] : []), 409);
        } catch (\Exception $e) {
            Log::error('API checkout failed', [
                'event_slug' => $data['event_slug'],
                'error'      => $e->getMessage(),
                'ip'         => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 409);
        }
    }
}
