<?php

namespace App\Http\Resources;

use App\Services\ImageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Versi kecil poster untuk kartu daftar; null bila belum dibuat (frontend memakai `image`).
        $thumb = app(ImageService::class)->thumbnailFor($this->image);

        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'slug'           => $this->slug,
            'image'          => $this->image ? url('/' . $this->image) : null,
            'image_thumb'    => $thumb ? url('/' . $thumb) : null,
            'harga'          => $this->harga,
            'waktu_mulai'    => $this->waktu_mulai?->toIso8601String(),
            'waktu_berakhir' => $this->waktu_berakhir?->toIso8601String(),
            'kota'           => $this->kota,
            'mitra'          => $this->mitra,
            'website'        => $this->website,
            'deskripsi'      => $this->deskripsi,
            'benefits'       => array_values($this->benefits ?? []),
            'agenda'         => array_values($this->agenda ?? []),
            'nama_tempat'    => $this->nama_tempat,
            'alamat'         => $this->alamat,
            'direction_url'  => $this->direction,
            'jumlah_tiket'   => $this->jumlah_tiket,
            'status'         => $this->isActive(),
            'sisa_tiket'     => $this->remainingTickets(),
            'is_sold_out'    => $this->isSoldOut(),
            'ada_baju'       => (bool) $this->ada_baju,
            'ukuran_baju'    => $this->shirtSizes(),
        ];
    }
}
