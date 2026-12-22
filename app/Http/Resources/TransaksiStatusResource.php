<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransaksiStatusResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $pengganti = $this->penggantiTerakhir();

        return [
            'invoice'           => $this->invoice,
            'status_pembayaran' => $this->status_pembayaran,
            'subtotal'          => $this->subtotal,
            'biaya_layanan'     => $this->biaya_layanan,
            'total_pembayaran'  => $this->total_pembayaran,
            'jumlah_tiket'      => $this->jumlah_tiket,
            'payment_method_id'    => $this->id_payment,
            'payment_channel'      => $this->payment?->midtrans_payment_type,
            'payment_instructions' => $this->payment_instructions,
            // Hanya pemegang token pesanan ini yang sampai ke sini, jadi token penggantinya boleh diberikan.
            'pengganti'         => $pengganti ? ['order_id' => $pengganti->invoice, 'access_token' => $pengganti->public_token] : null,
            // Checkout-nya sudah tercatat di pixel lewat pesanan sebelumnya.
            'hasil_ganti_metode' => $this->menggantikan()->exists(),
            'event'             => $this->whenLoaded('event', fn () => [
                'id'          => $this->event->id,
                'name'        => $this->event->name,
                'slug'        => $this->event->slug,
                'waktu_mulai' => $this->event->waktu_mulai?->toIso8601String(),
                'nama_tempat' => $this->event->nama_tempat,
                'image'       => $this->event->image ? url('/' . $this->event->image) : null,
            ]),
        ];
    }
}
