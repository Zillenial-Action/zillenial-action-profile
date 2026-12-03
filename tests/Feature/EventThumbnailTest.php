<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use App\Services\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class EventThumbnailTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            File::delete(public_path($path));
        }

        parent::tearDown();
    }

    private function storeEventWithPoster(): Event
    {
        $this->actingAs(User::factory()->create());

        $this->post(route('event.store'), [
            'name' => 'Social Trip Thumbnail',
            'mitra' => 'Zillenial Action',
            'waktu_mulai' => now()->addWeek()->format('Y-m-d H:i:s'),
            'waktu_berakhir' => now()->addWeek()->addHours(3)->format('Y-m-d H:i:s'),
            'nama_tempat' => 'Bandung',
            'alamat' => 'Jl. Asia Afrika',
            'kota' => 'Bandung',
            'jumlah_tiket' => 20,
            'harga' => 150000,
            'image' => UploadedFile::fake()->image('poster.jpg', 1080, 1350),
        ])->assertRedirect(route('event.index'));

        $event = Event::where('name', 'Social Trip Thumbnail')->firstOrFail();
        $this->cleanup[] = $event->image;
        $this->cleanup[] = app(ImageService::class)->getThumbnailPath($event->image);

        return $event;
    }

    public function test_uploading_a_poster_creates_a_thumbnail_that_keeps_the_aspect_ratio(): void
    {
        $event = $this->storeEventWithPoster();

        $thumb = app(ImageService::class)->getThumbnailPath($event->image);
        $this->assertFileExists(public_path($thumb));

        [$width, $height] = getimagesize(public_path($thumb));
        $this->assertSame(480, $width);
        $this->assertSame(600, $height);
    }

    public function test_event_api_exposes_the_thumbnail_url(): void
    {
        $event = $this->storeEventWithPoster();
        $thumb = app(ImageService::class)->getThumbnailPath($event->image);

        $this->getJson('/api/events/' . $event->slug)
            ->assertOk()
            ->assertJsonPath('data.image_thumb', url('/' . $thumb));

        $this->getJson('/api/events?search=Thumbnail')
            ->assertOk()
            ->assertJsonPath('data.0.image_thumb', url('/' . $thumb));
    }

    public function test_thumbnail_url_is_null_until_the_backfill_command_creates_it(): void
    {
        $event = $this->storeEventWithPoster();
        $thumb = app(ImageService::class)->getThumbnailPath($event->image);
        File::delete(public_path($thumb));

        $this->getJson('/api/events/' . $event->slug)
            ->assertOk()
            ->assertJsonPath('data.image_thumb', null);

        $this->artisan('event:generate-thumbnails')->assertSuccessful();

        $this->assertFileExists(public_path($thumb));
        $this->getJson('/api/events/' . $event->slug)
            ->assertJsonPath('data.image_thumb', url('/' . $thumb));
    }
}
