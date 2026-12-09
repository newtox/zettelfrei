<?php

namespace Tests\Feature;

use App\Models\Ballot;
use App\Models\Room;
use App\Models\User;
use App\Support\RoomAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class RoomManagementTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_owner_creates_room_with_criteria_and_families(): void
    {
        $room = $this->makeRoom();

        $this->assertSame(['Schmuck', 'Beleuchtung'], $room->criteria->pluck('name')->all());
        $this->assertSame(['Müller', 'Schmidt', 'Weber'], $room->stations->pluck('name')->all());
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $room->code);
    }

    public function test_only_owner_can_manage_room(): void
    {
        $room = $this->makeRoom();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('rooms.manage', $room))->assertForbidden();
        $this->actingAs($stranger)->post(route('rooms.reveal', $room), ['action' => 'all'])->assertForbidden();
        $this->actingAs($stranger)->post(route('rooms.stations.open', [$room, $room->stations[0]]))->assertForbidden();

        $this->actingAs($room->owner)->get(route('rooms.manage', $room))->assertOk()->assertSee($room->code);
    }

    public function test_guest_can_create_and_manage_room_without_account(): void
    {
        $this->get(route('rooms.create'))->assertOk()->assertSee('Weihnachtsbaum')->assertSee('Kostüm')->assertDontSee('als eigene Vorlage speichern');

        [$room, $token] = $this->guestRoom();

        $this->assertNull($room->user_id);
        $this->asRoomAdmin($room, $token)->get(route('rooms.manage', $room))
            ->assertOk()
            ->assertSee('Speicher dir diesen Admin-Link')
            ->assertSee($room->adminUrl());
        $this->asRoomAdmin($room, $token)->post(route('rooms.stations.open', [$room, $room->stations[0]]))->assertRedirect();
        $this->asRoomAdmin($room, $token)->get(route('home'))->assertSee('Deine Räume auf diesem Gerät')->assertSee('Ohne Konto');

        $this->anonymous()->get(route('rooms.manage', $room))->assertForbidden();
        $this->asRoomAdmin($room, 'falsch')->get(route('rooms.manage', $room))->assertForbidden();
    }

    public function test_admin_link_grants_access_and_can_be_regenerated(): void
    {
        [$room, $token] = $this->guestRoom();
        $oldUrl = $room->adminUrl();

        $this->anonymous()->get(route('rooms.claim', [$room, 'falsch']))->assertNotFound();

        $claim = $this->anonymous()->get($oldUrl);
        $claim->assertRedirect(route('rooms.manage', $room));
        $this->assertSame($token, $claim->getCookie(RoomAccess::cookieName($room))->getValue());

        $this->asRoomAdmin($room, $token)->post(route('rooms.token', $room))->assertRedirect();
        $room->refresh();

        $this->assertNotSame($token, $room->admin_token);
        $this->asRoomAdmin($room, $token)->get(route('rooms.manage', $room))->assertForbidden();
        $this->anonymous()->get($oldUrl)->assertNotFound();
        $this->asRoomAdmin($room, $room->admin_token)->get(route('rooms.manage', $room))->assertOk();
    }

    public function test_admin_token_is_stored_encrypted(): void
    {
        [$room, $token] = $this->guestRoom();

        $raw = \Illuminate\Support\Facades\DB::table('rooms')->where('id', $room->id)->value('admin_token');
        $this->assertNotSame($token, $raw);
        $this->assertStringNotContainsString($token, $raw);
    }

    public function test_activity_is_tracked(): void
    {
        $room = $this->makeRoom();
        $room->forceFill(['last_activity_at' => now()->subDays(10)])->save();

        $this->join($room, 'Neu');

        $this->assertTrue($room->fresh()->last_activity_at->isToday());
    }

    public function test_contest_can_open_all_entries_at_once(): void
    {
        $room = $this->makeRoom(null, ['one_at_a_time' => '0', 'item_label' => 'Beitrag', 'items_label' => 'Beiträge']);
        [$a, $b, $c] = $room->stations;
        $token = $this->join($room, 'Jury');

        $this->actingAs($room->owner)->post(route('rooms.open-all', $room))->assertRedirect();
        auth()->logout();
        $this->assertSame(3, $room->stations()->where('status', 'open')->count());

        $this->as($room, $token)->post(route('play.vote', [$room, $a]), $this->scores($room, [5, 5]))
            ->assertRedirect(route('play.show', [$room, 'station' => $b->id]));
        $this->as($room, $token)->post(route('play.vote', [$room, $c]), $this->scores($room, [7, 7]))
            ->assertRedirect(route('play.show', [$room, 'station' => $b->id]));

        $this->as($room, $token)->get(route('play.show', $room))->assertOk()->assertSee($b->name)->assertSee('Alle Beiträge');
        $this->assertSame(2, Ballot::count());
    }

    public function test_one_at_a_time_rooms_cannot_open_all(): void
    {
        $room = $this->makeRoom();

        $this->actingAs($room->owner)->post(route('rooms.open-all', $room))->assertStatus(422);
    }

    public function test_owner_can_change_labels_and_settings(): void
    {
        $room = $this->makeRoom();

        $this->actingAs($room->owner)->patch(route('rooms.settings', $room), [
            'item_label' => 'Haushalt',
            'items_label' => 'Haushalte',
            'photos_enabled' => '1',
        ])->assertSessionHasNoErrors();

        $room->refresh();
        $this->assertSame('Haushalte', $room->items_label);
        $this->assertFalse($room->exclude_own);
        $this->assertFalse($room->one_at_a_time);
        $this->actingAs($room->owner)->get(route('rooms.manage', $room))->assertSee('Haushalte');
    }

    public function test_duplicate_entries_show_one_message_per_value(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->from(route('rooms.create'))->post(route('rooms.store'), [
            'name' => 'Test', 'theme' => 'dark', 'mode' => 'score',
            'item_label' => 'Test', 'items_label' => 'Test',
            'criteria' => ['Test', 'test', 'Test'],
            'stations' => ['Test', 'Test', 'TEST'],
        ]);

        $response->assertSessionHasErrors(['stations.0', 'criteria.0']);
        $this->assertSame(0, Room::count());

        $html = $this->actingAs($user)->from(route('rooms.create'))->followingRedirects()->post(route('rooms.store'), [
            'name' => 'Test', 'theme' => 'dark', 'mode' => 'score',
            'item_label' => 'Test', 'items_label' => 'Test',
            'criteria' => ['Test', 'test', 'Test'],
            'stations' => ['Test', 'Test', 'TEST'],
        ])->getContent();

        $this->assertSame(1, substr_count($html, '<li>„Test“ steht mehrfach in der Liste.</li>'));
        $this->assertSame(1, substr_count($html, '<li>Das Kriterium „Test“ steht mehrfach in der Liste.</li>'));
    }

    public function test_rating_style_is_chosen_per_room(): void
    {
        $room = $this->makeRoom(null, ['rating_style' => 'slider']);
        $this->assertSame('slider', $room->fresh()->rating_style);

        [$first] = $room->stations;
        $token = $this->join($room, 'Regler');
        $this->open($room, $first);

        $this->as($room, $token)->get(route('play.show', $room))->assertSee('rating-slider', false)->assertDontSee('class="lights', false);

        $this->actingAs($room->owner)->patch(route('rooms.settings', $room), [
            'item_label' => 'Familie', 'items_label' => 'Familien', 'one_at_a_time' => '1', 'rating_style' => 'stars',
        ])->assertSessionHasNoErrors();
        $this->assertSame('stars', $room->fresh()->rating_style);

        $this->actingAs($room->owner)->patch(route('rooms.settings', $room), [
            'item_label' => 'Familie', 'items_label' => 'Familien', 'rating_style' => 'dice',
        ])->assertSessionHasErrors('rating_style');
        auth()->logout();

        $this->as($room, $token)->post(route('play.vote', [$room, $first]), $this->scores($room, [3, 9]))->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([3, 9], Ballot::first()->ratings->pluck('score')->all());
    }

    public function test_room_reset_clears_votes_and_optionally_keeps_people_and_photos(): void
    {
        Storage::fake('local');

        $room = $this->makeRoom();
        [$mueller, $schmidt] = [$room->stations[0], $room->stations[1]];
        $token = $this->join($room, 'Oma', $schmidt);
        $this->open($room, $mueller);
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [7, 9]))->assertRedirect();
        $this->as($room, $token)->post(route('photos.store', [$room, $mueller]), ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($room->owner)->post(route('rooms.reveal', $room), ['action' => 'next'])->assertRedirect();

        $this->actingAs($room->owner)->post(route('rooms.reset', $room), ['keep_participants' => '1', 'keep_photos' => '1'])->assertRedirect(route('rooms.manage', $room));

        $room->refresh();
        $this->assertFalse($room->hasBallots());
        $this->assertSame(0, $room->reveal_step);
        $this->assertSame(['pending'], $room->stations()->pluck('status')->unique()->values()->all());
        $this->assertSame(1, $room->participants()->count());
        $this->assertSame(1, $room->photos()->count());

        $path = $room->photos()->first()->path;
        $this->actingAs($room->owner)->post(route('rooms.reset', $room))->assertRedirect();

        $this->assertSame(0, $room->participants()->count());
        $this->assertSame(0, $room->photos()->count());
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(3, $room->stations()->count());
        $this->assertSame(2, $room->criteria()->count());
    }

    public function test_only_room_managers_can_reset(): void
    {
        $room = $this->makeRoom();

        $this->anonymous()->post(route('rooms.reset', $room))->assertForbidden();
        $this->actingAs(User::factory()->create())->post(route('rooms.reset', $room))->assertForbidden();
    }

    public function test_join_question_is_configurable(): void
    {
        $room = $this->makeRoom(null, ['own_question' => 'Zu welcher Familie gehörst du?', 'own_none_label' => 'Zu keiner davon']);

        $this->anonymous()->get(route('play.show', $room))->assertOk()
            ->assertSee('Zu welcher Familie gehörst du?')
            ->assertSee('Zu keiner davon')
            ->assertDontSee('Gehörst du selbst zu einem Eintrag?');

        $this->actingAs($room->owner)->patch(route('rooms.settings', $room), [
            'item_label' => 'Familie', 'items_label' => 'Familien', 'exclude_own' => '1',
            'own_question' => '', 'own_none_label' => '',
        ])->assertSessionHasNoErrors();
        auth()->logout();

        $this->anonymous()->get(route('play.show', $room))->assertSee('Gehörst du selbst zu einem Eintrag?');
    }
}
