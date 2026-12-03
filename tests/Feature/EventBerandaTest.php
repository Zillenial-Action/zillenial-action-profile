<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventBerandaTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_select_and_release_an_event_for_the_homepage(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create();

        $this->put(route('event.update.beranda', $event->slug))->assertSessionHas('success');
        $this->assertTrue($event->fresh()->tampil_di_beranda);

        $this->put(route('event.update.beranda', $event->slug))->assertSessionHas('success');
        $this->assertFalse($event->fresh()->tampil_di_beranda);
    }

    public function test_admin_cannot_select_more_than_the_maximum(): void
    {
        $this->actingAs(User::factory()->create());
        Event::factory()->count(Event::MAKS_BERANDA)->create(['tampil_di_beranda' => true]);
        $extra = Event::factory()->create();

        $this->put(route('event.update.beranda', $extra->slug))->assertSessionHas('error');

        $this->assertFalse($extra->fresh()->tampil_di_beranda);
    }

    public function test_guest_cannot_change_the_homepage_selection(): void
    {
        $event = Event::factory()->create();

        $this->put(route('event.update.beranda', $event->slug))->assertRedirect(route('login'));

        $this->assertFalse($event->fresh()->tampil_di_beranda);
    }

    public function test_api_returns_only_selected_events_for_the_homepage(): void
    {
        $selected = Event::factory()->count(2)->create(['tampil_di_beranda' => true]);
        Event::factory()->count(3)->create();

        $response = $this->getJson('/api/events?beranda=1&per_page=5')->assertOk();

        $this->assertEqualsCanonicalizing(
            $selected->pluck('id')->all(),
            collect($response->json('data'))->pluck('id')->all()
        );
        $response->assertJsonPath('meta.total', 2)->assertJsonPath('meta.total_event', 5);
    }

    public function test_api_falls_back_to_latest_events_when_nothing_is_selected(): void
    {
        Event::factory()->count(3)->create();

        $this->getJson('/api/events?beranda=1&per_page=5')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total_event', 3);
    }

    public function test_deleting_an_event_releases_its_homepage_slot(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create(['tampil_di_beranda' => true]);

        $this->delete(route('event.destroy', $event->slug))->assertRedirect(route('event.index'));

        $this->assertFalse(Event::withTrashed()->find($event->id)->tampil_di_beranda);
    }

    public function test_admin_event_list_shows_the_homepage_column(): void
    {
        $this->actingAs(User::factory()->create());
        Event::factory()->create(['tampil_di_beranda' => true]);

        $this->get(route('event.index'))
            ->assertOk()
            ->assertSee('1/' . Event::MAKS_BERANDA . ' Social Trip dipilih');
    }
}
