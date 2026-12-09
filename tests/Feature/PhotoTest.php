<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class PhotoTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_anyone_in_the_room_can_upload_photos_but_outsiders_cannot_see_them(): void
    {
        Storage::fake('local');

        $room = $this->makeRoom();
        [$mueller] = $room->stations;
        $token = $this->join($room, 'Fotograf');

        $this->as($room, $token)
            ->post(route('photos.store', [$room, $mueller]), ['photo' => UploadedFile::fake()->image('baum.jpg', 800, 1200)], ['Accept' => 'application/json'])
            ->assertCreated();

        $photo = $mueller->photos()->first();
        Storage::disk('local')->assertExists($photo->path);
        $this->assertSame(800, $photo->width);

        $this->as($room, $token)->get(route('photos.show', [$room, $photo]))->assertOk();

        $this->anonymous()->get(route('photos.show', [$room, $photo]))->assertForbidden();

        $other = $this->makeRoom();
        $this->as($other, $this->join($other, 'Fremd'))->get(route('photos.show', [$room, $photo]))->assertForbidden();
    }

    public function test_photos_can_be_disabled(): void
    {
        Storage::fake('local');

        $room = $this->makeRoom(null, ['photos_enabled' => '0']);
        $token = $this->join($room, 'Fotograf');

        $this->as($room, $token)
            ->post(route('photos.store', [$room, $room->stations[0]]), ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_photos_are_limited_per_entry(): void
    {
        Storage::fake('local');

        $room = $this->makeRoom();
        $station = $room->stations[0];
        $token = $this->join($room, 'Knipser');

        foreach (range(1, 3) as $i) {
            $this->as($room, $token)->post(route('photos.store', [$room, $station]), ['photo' => UploadedFile::fake()->image("$i.jpg")], ['Accept' => 'application/json'])->assertCreated();
        }

        $this->as($room, $token)->post(route('photos.store', [$room, $station]), ['photo' => UploadedFile::fake()->image('4.jpg')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(3, $station->photos()->count());
    }

    public function test_photos_can_be_limited_to_own_entry(): void
    {
        Storage::fake('local');

        $room = $this->makeRoom(null, ['photos_own_only' => '1']);
        [$mueller, $schmidt] = [$room->stations[0], $room->stations[1]];
        $own = $this->join($room, 'Müller-Oma', $mueller);
        $none = $this->join($room, 'Gast');
        $photo = fn () => ['photo' => UploadedFile::fake()->image('a.jpg')];

        $this->as($room, $own)->post(route('photos.store', [$room, $mueller]), $photo(), ['Accept' => 'application/json'])->assertCreated();
        $this->as($room, $own)->post(route('photos.store', [$room, $schmidt]), $photo(), ['Accept' => 'application/json'])->assertForbidden();
        $this->as($room, $none)->post(route('photos.store', [$room, $schmidt]), $photo(), ['Accept' => 'application/json'])->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        $this->anonymous()->actingAs($admin)->post(route('photos.store', [$room, $schmidt]), $photo(), ['Accept' => 'application/json'])->assertCreated();
    }
}
