<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class EventHomepageCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_mengubah_status_event_menghapus_cache_beranda(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create(['status' => true]);
        Cache::put('homepage_events', 'lama');

        $this->put(route('event.update.status', $event))->assertSessionHas('success');

        $this->assertFalse($event->fresh()->status);
        $this->assertFalse(Cache::has('homepage_events'));
    }

    public function test_memulihkan_event_menghapus_cache_beranda(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create();
        $event->delete();
        Cache::put('homepage_events', 'lama');

        $this->post(route('event.restore', $event->id))->assertSessionHas('success');

        $this->assertNotSoftDeleted($event);
        $this->assertFalse(Cache::has('homepage_events'));
    }
}
