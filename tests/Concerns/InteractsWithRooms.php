<?php

namespace Tests\Concerns;

use App\Models\Room;
use App\Models\Station;
use App\Models\User;
use App\Support\ParticipantSession;
use App\Support\RoomAccess;

trait InteractsWithRooms
{
    protected function makeRoom(?User $owner = null, array $overrides = []): Room
    {
        $owner ??= User::factory()->create();

        $this->actingAs($owner)->post(route('rooms.store'), array_merge([
            'name' => 'Baumbewertung 2026',
            'theme' => 'christmas',
            'mode' => 'score',
            'item_label' => 'Familie',
            'items_label' => 'Familien',
            'exclude_own' => '1',
            'photos_enabled' => '1',
            'one_at_a_time' => '1',
            'criteria' => ['Schmuck', 'Beleuchtung', ''],
            'stations' => ['Müller', 'Schmidt', 'Weber'],
        ], $overrides))->assertSessionHasNoErrors()->assertRedirect();

        auth()->logout();

        return Room::with(['criteria', 'stations'])->latest('id')->first();
    }

    protected function join(Room $room, string $name, ?Station $own = null): string
    {
        $response = $this->anonymous()->post(route('play.join', $room), [
            'name' => $name,
            'station_id' => $own?->id,
        ]);

        $response->assertRedirect(route('play.show', $room));

        $token = $response->getCookie(ParticipantSession::cookieName($room))?->getValue();
        $this->assertNotEmpty($token);

        return $token;
    }

    protected function anonymous(): static
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        return $this;
    }

    protected function as(Room $room, string $token): static
    {
        $this->anonymous();

        return $this->withCookie(ParticipantSession::cookieName($room), $token);
    }

    protected function scores(Room $room, array $values): array
    {
        return ['scores' => $room->criteria->pluck('id')->combine($values)->all()];
    }

    protected function open(Room $room, Station $station): void
    {
        $this->actingAs($room->owner)->post(route('rooms.stations.open', [$room, $station]))->assertRedirect();
        auth()->logout();
    }

    protected function guestRoom(): array
    {
        $response = $this->anonymous()->post(route('rooms.store'), [
            'name' => 'Ohne Konto',
            'theme' => 'dark',
            'mode' => 'score',
            'item_label' => 'Beitrag',
            'items_label' => 'Beiträge',
            'photos_enabled' => '1',
            'criteria' => ['Geschmack'],
            'stations' => ['Zimtsterne', 'Kipferl'],
        ]);

        $room = Room::latest('id')->first();
        $response->assertRedirect(route('rooms.manage', $room))->assertSessionHas('created');

        $token = $response->getCookie(RoomAccess::cookieName($room))?->getValue();
        $this->assertNotEmpty($token);

        return [$room, $token];
    }

    protected function asRoomAdmin(Room $room, string $token): static
    {
        return $this->anonymous()->withCookie(RoomAccess::cookieName($room), $token);
    }

    protected function poll(array $overrides = []): Room
    {
        return $this->makeRoom(null, array_merge([
            'name' => 'Wohin gehen wir essen?',
            'theme' => 'light',
            'mode' => 'choice',
            'item_label' => 'Option',
            'items_label' => 'Optionen',
            'exclude_own' => '0',
            'photos_enabled' => '0',
            'one_at_a_time' => '0',
            'max_choices' => 1,
            'criteria' => [],
            'stations' => ['Italiener', 'Grieche', 'Chinese'],
        ], $overrides));
    }
}
