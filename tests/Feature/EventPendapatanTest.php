<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Transaksi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventPendapatanTest extends TestCase
{
    use RefreshDatabase;

    private function transaksi(Event $event, string $status, int $subtotal, int $biayaLayanan, int $jumlahTiket = 1): Transaksi
    {
        return Transaksi::factory()->create([
            'id_event' => $event->id,
            'status_pembayaran' => $status,
            'jumlah_tiket' => $jumlahTiket,
            'subtotal' => $subtotal,
            'biaya_layanan' => $biayaLayanan,
            'total_pembayaran' => $subtotal + $biayaLayanan,
        ]);
    }

    private function eventDenganTransaksi(): Event
    {
        $event = Event::factory()->create();

        $this->transaksi($event, 'Success', 150000, 4000, 2);
        $this->transaksi($event, 'Success', 75000, 1321);
        $this->transaksi($event, 'Pending', 900000, 9000, 5);
        $this->transaksi($event, 'Failed', 800000, 8000, 5);
        $this->transaksi($event, 'Success', 700000, 7000, 5)->delete();

        return $event;
    }

    public function test_scope_sums_only_successful_transactions(): void
    {
        $event = Event::withPendapatan()->find($this->eventDenganTransaksi()->id);

        $this->assertEquals(225000, $event->pendapatan_bersih);
        $this->assertEquals(5321, $event->total_biaya_layanan);
        $this->assertEquals(3, $event->tiket_terjual);
    }

    public function test_event_list_shows_net_revenue_per_event(): void
    {
        $this->actingAs(User::factory()->create());
        $this->eventDenganTransaksi();

        $this->get(route('event.index'))
            ->assertOk()
            ->assertSeeInOrder(['Tiket Terjual', 'Biaya Layanan', 'Pendapatan Bersih'])
            ->assertSeeInOrder(['Rp. 5.321', 'Rp. 225.000']);
    }

    public function test_event_search_shows_net_revenue(): void
    {
        $this->actingAs(User::factory()->create());
        $event = $this->eventDenganTransaksi();

        $this->get(route('event.search', ['search' => $event->name]))
            ->assertOk()
            ->assertSee('Rp. 225.000');
    }

    public function test_event_detail_shows_net_revenue(): void
    {
        $this->actingAs(User::factory()->create());
        $event = $this->eventDenganTransaksi();

        $this->get(route('event.show', $event))
            ->assertOk()
            ->assertSee('Tiket Terjual : 3')
            ->assertSee('Rp. 5.321')
            ->assertSee('Rp. 225.000');
    }

    public function test_event_without_transactions_shows_zero(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create();

        $this->get(route('event.show', $event))
            ->assertOk()
            ->assertSee('Tiket Terjual : 0')
            ->assertSeeInOrder(['Pendapatan Bersih', 'Rp. 0']);
    }
}
