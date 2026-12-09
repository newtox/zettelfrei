<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class PollTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_poll_room_is_created_without_criteria(): void
    {
        $room = $this->poll();

        $this->assertTrue($room->isChoice());
        $this->assertSame(0, $room->criteria->count());
        $this->assertSame('Optionen', $room->items_label);
    }

    public function test_poll_needs_at_least_two_options(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('rooms.store'), [
            'name' => 'Frage', 'theme' => 'light', 'mode' => 'choice',
            'item_label' => 'Option', 'items_label' => 'Optionen',
            'stations' => ['Nur eine'],
        ])->assertSessionHasErrors('stations');
    }

    public function test_poll_voting_only_while_open_and_vote_can_be_changed(): void
    {
        $room = $this->poll();
        [$italiener, $grieche] = $room->stations;
        $token = $this->join($room, 'Oma Erika');

        $this->as($room, $token)->post(route('play.choose', $room), ['options' => [$italiener->id]])->assertSessionHas('error');
        $this->assertSame(0, $room->choices()->count());

        $this->actingAs($room->owner)->post(route('rooms.open-all', $room))->assertRedirect();
        auth()->logout();

        $this->as($room, $token)->get(route('play.show', $room))->assertOk()->assertSee('Wähl deinen Favoriten.');
        $this->as($room, $token)->post(route('play.choose', $room), ['options' => [$italiener->id]])->assertSessionHasNoErrors();
        $this->as($room, $token)->post(route('play.choose', $room), ['options' => [$grieche->id]])->assertSessionHasNoErrors();

        $this->assertSame([$grieche->id], $room->choices()->pluck('station_id')->all());
        $this->assertSame(1, $room->voterCount());
    }

    public function test_poll_enforces_max_choices(): void
    {
        $room = $this->poll(['max_choices' => 2]);
        $ids = $room->stations->pluck('id')->all();
        $token = $this->join($room, 'Lena');
        $room->update(['voting_open' => true]);

        $this->as($room, $token)->post(route('play.choose', $room), ['options' => $ids])->assertSessionHasErrors('options');
        $this->as($room, $token)->post(route('play.choose', $room), ['options' => [$ids[0], $ids[1]]])->assertSessionHasNoErrors();
        $this->assertSame(2, $room->choices()->count());
    }

    public function test_poll_respects_own_option_exclusion(): void
    {
        $room = $this->poll(['exclude_own' => '1']);
        [$italiener, $grieche] = $room->stations;
        $token = $this->join($room, 'Giuseppe', $italiener);
        $room->update(['voting_open' => true]);

        $this->as($room, $token)->post(route('play.choose', $room), ['options' => [$italiener->id]])->assertSessionHasErrors();
        $this->as($room, $token)->post(route('play.choose', $room), ['options' => [$grieche->id]])->assertSessionHasNoErrors();
    }

    public function test_poll_results_rank_by_votes(): void
    {
        $room = $this->poll();
        [$italiener, $grieche, $chinese] = $room->stations;
        $room->update(['voting_open' => true]);

        foreach ([['Anna', $grieche], ['Bernd', $grieche], ['Clara', $italiener]] as [$name, $option]) {
            $this->as($room, $this->join($room, $name))->post(route('play.choose', $room), ['options' => [$option->id]]);
        }

        $this->actingAs($room->owner)->post(route('rooms.reveal', $room), ['action' => 'all']);
        $this->assertFalse($room->fresh()->voting_open);

        $this->get(route('play.results', $room))
            ->assertOk()
            ->assertSeeInOrder(['Grieche', '67 %', 'Italiener', '33 %', 'Chinese', '0 %']);
    }
}
