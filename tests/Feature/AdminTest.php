<?php

namespace Tests\Feature;

use App\Models\Ballot;
use App\Models\Photo;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_super_admin_sees_and_deletes_any_room(): void
    {
        Storage::fake('local');

        [$room, $token] = $this->guestRoom();
        $participant = $this->join($room, 'Fotograf');
        $this->as($room, $participant)->post(route('photos.store', [$room, $room->stations[0]]), ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $path = Photo::first()->path;

        $admin = User::factory()->create(['is_admin' => true]);
        $normal = User::factory()->create();

        $this->anonymous()->actingAs($normal)->get(route('admin.rooms'))->assertForbidden();
        $this->actingAs($normal)->get(route('rooms.manage', $room))->assertForbidden();

        $this->actingAs($admin)->get(route('admin.rooms'))->assertOk()->assertSee('Ohne Konto')->assertSee('ohne Konto');
        $this->actingAs($admin)->get(route('rooms.manage', $room))->assertOk();

        $this->actingAs($admin)->delete(route('admin.rooms.destroy', $room))->assertRedirect();
        $this->assertModelMissing($room);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_super_admin_manages_accounts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Mama', 'email' => 'mama@example.com', 'password' => 'geheim123',
        ])->assertSessionHasNoErrors();

        $mama = User::where('email', 'mama@example.com')->first();
        $this->assertFalse($mama->isAdmin());

        $this->actingAs($admin)->put(route('admin.users.update', $mama), [
            'name' => 'Mama', 'email' => 'mama@example.com', 'is_admin' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($mama->fresh()->isAdmin());

        $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'name' => $admin->name, 'email' => $admin->email,
        ]);
        $this->assertTrue($admin->fresh()->isAdmin());

        $this->actingAs($admin)->delete(route('admin.users.destroy', $admin))->assertStatus(422);
        $this->actingAs($admin)->delete(route('admin.users.destroy', $mama))->assertRedirect();
        $this->assertModelMissing($mama);
    }

    public function test_super_admin_sets_site_theme(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $normal = User::factory()->create();

        $this->get(route('home'))->assertSee('data-theme="christmas"', false);

        $this->actingAs($normal)->put(route('admin.settings.update'), ['site_theme' => 'light'])->assertForbidden();
        $this->actingAs($admin)->put(route('admin.settings.update'), ['site_theme' => 'nope'])->assertSessionHasErrors('site_theme');
        $this->actingAs($admin)->put(route('admin.settings.update'), ['site_theme' => 'light'])->assertSessionHasNoErrors();

        $this->anonymous();
        auth()->logout();
        $this->get(route('home'))->assertSee('data-theme="light"', false);

        $room = $this->makeRoom(null, ['theme' => 'dark']);
        $this->anonymous()->get(route('play.show', $room))->assertSee('data-theme="dark"', false);
    }

    public function test_super_admin_creates_demo_rooms(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs(User::factory()->create())->post(route('admin.demo'), ['template' => 'trees', 'state' => 'ready'])->assertForbidden();

        foreach (['trees', 'contest', 'poll'] as $template) {
            foreach (['running', 'ready'] as $state) {
                $response = $this->actingAs($admin)->post(route('admin.demo'), ['template' => $template, 'state' => $state]);
                $room = Room::latest('id')->first();
                $response->assertRedirect(route('rooms.manage', $room));

                $this->assertStringStartsWith('Demo:', $room->name);
                $this->assertSame(8, $room->participants()->count());
                $this->assertSame(5, $room->stations()->count());

                if ($room->isChoice()) {
                    $this->assertSame($state === 'running' ? 5 : 8, $room->voterCount());
                    $this->assertSame($state === 'running', $room->voting_open);
                } else {
                    $this->assertGreaterThan(0, $room->criteria()->count());
                    $this->assertGreaterThan(0, Ballot::whereIn('station_id', $room->stations()->select('id'))->count());
                    $open = $room->stations()->where('status', 'open')->count();
                    $this->assertSame($state === 'ready' ? 0 : ($room->one_at_a_time ? 1 : 5), $open);
                }

                if ($state === 'ready') {
                    $this->actingAs($admin)->post(route('rooms.reveal', $room), ['action' => 'all']);
                    $this->actingAs($admin)->get(route('play.results', $room))->assertOk()->assertSee('Das Ergebnis');
                }
            }
        }

        $trees = Room::where('name', 'Demo: Baumbewertung')->latest('id')->first();
        foreach ($trees->stations as $station) {
            $this->assertSame($station->eligibleVoterCount(), $station->ballots()->count());
        }
    }

    public function test_inactive_rooms_are_pruned_unless_kept(): void
    {
        Storage::fake('local');
        config(['zettelfrei.retention_days' => 90]);

        $old = $this->makeRoom();
        $kept = $this->makeRoom();
        $fresh = $this->makeRoom();

        $token = $this->join($old, 'Alt');
        $this->as($old, $token)->post(route('photos.store', [$old, $old->stations[0]]), ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json']);
        $path = Photo::first()->path;

        Room::whereKey([$old->id, $kept->id])->update(['last_activity_at' => now()->subDays(91)]);
        $kept->forceFill(['keep' => true])->save();

        Artisan::call('model:prune', ['--model' => [Room::class]]);

        $this->assertModelMissing($old);
        $this->assertModelExists($kept);
        $this->assertModelExists($fresh);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_pruning_can_be_disabled(): void
    {
        config(['zettelfrei.retention_days' => 0]);
        $room = $this->makeRoom();
        $room->forceFill(['last_activity_at' => now()->subYears(3)])->save();

        Artisan::call('model:prune', ['--model' => [Room::class]]);

        $this->assertModelExists($room);
        $this->assertNull($room->fresh()->pruneDate());
    }

    public function test_user_create_command(): void
    {
        $this->artisan('user:create', ['email' => 'justin@example.com', '--admin' => true, '--password' => 'geheim123'])
            ->expectsOutputToContain('Admin angelegt')
            ->assertSuccessful();

        $this->assertTrue(User::where('email', 'justin@example.com')->first()->isAdmin());

        $this->artisan('user:create', ['email' => 'justin@example.com'])->assertFailed();
    }
}
