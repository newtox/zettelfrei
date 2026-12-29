<?php

namespace Tests\Feature;

use App\Models\Ballot;
use App\Models\Room;
use App\Models\Station;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class VotingTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_code_lookup_redirects_to_room(): void
    {
        $room = $this->makeRoom();

        $this->post(route('join.find'), ['code' => strtolower($room->code)])
            ->assertRedirect(route('play.show', $room));

        $this->post(route('join.find'), ['code' => 'NOPE00'])->assertSessionHasErrors('code');
    }

    public function test_participant_votes_and_can_change_vote_while_open(): void
    {
        $room = $this->makeRoom();
        [$mueller] = $room->stations;
        $token = $this->join($room, 'Oma Erika');
        $this->open($room, $mueller);

        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [7, 9]))->assertRedirect();
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [8, 10]))->assertRedirect();

        $this->assertSame(1, Ballot::count());
        $this->assertEqualsCanonicalizing([8, 10], Ballot::first()->ratings->pluck('score')->all());
    }

    public function test_ballots_cannot_be_linked_to_participants_in_the_database(): void
    {
        $this->assertFalse(Schema::hasColumn('ballots', 'participant_id'));
        $this->assertFalse(Schema::hasColumn('ratings', 'participant_id'));

        $room = $this->makeRoom();
        [$mueller] = $room->stations;
        $token = $this->join($room, 'Tante Gabi');
        $this->open($room, $mueller);
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [5, 5]));

        $ballot = Ballot::first();
        $participant = $room->participants()->first();

        $this->assertNotSame(hash('sha256', $token), $ballot->voter_hash);
        $this->assertNotSame(hash('sha256', (string) $participant->id), $ballot->voter_hash);
    }

    public function test_own_family_cannot_be_rated(): void
    {
        $room = $this->makeRoom();
        [$mueller] = $room->stations;
        $token = $this->join($room, 'Peter', $mueller);
        $this->open($room, $mueller);

        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [10, 10]))->assertForbidden();
        $this->assertSame(0, Ballot::count());

        $this->as($room, $token)->get(route('play.show', $room))->assertSee('Hier gehörst du selbst dazu.');
        $this->assertSame(0, $mueller->fresh()->eligibleVoterCount());
    }

    public function test_closed_or_pending_station_rejects_votes(): void
    {
        $room = $this->makeRoom();
        [$mueller, $schmidt] = $room->stations;
        $token = $this->join($room, 'Lena');

        $this->as($room, $token)->post(route('play.vote', [$room, $schmidt]), $this->scores($room, [3, 3]))
            ->assertSessionHas('error');

        $this->open($room, $mueller);
        $this->open($room, $schmidt);

        $this->assertSame(Station::CLOSED, $mueller->fresh()->status);
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [3, 3]))
            ->assertSessionHas('error');
        $this->assertSame(0, Ballot::count());
    }

    public function test_all_criteria_need_a_score_between_one_and_ten(): void
    {
        $room = $this->makeRoom();
        [$mueller] = $room->stations;
        $token = $this->join($room, 'Max');
        $this->open($room, $mueller);

        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), ['scores' => [$room->criteria[0]->id => 5]])
            ->assertSessionHasErrors();
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [11, 0]))
            ->assertSessionHasErrors();

        $this->assertSame(0, Ballot::count());
    }

    public function test_duplicate_names_are_rejected(): void
    {
        $room = $this->makeRoom();
        $this->join($room, 'Anna');

        $this->anonymous()->post(route('play.join', $room), ['name' => 'Anna'])->assertSessionHasErrors('name');
    }

    public function test_locked_room_rejects_new_participants(): void
    {
        $room = $this->makeRoom();
        $room->update(['join_locked' => true]);

        $this->post(route('play.join', $room), ['name' => 'Spät'])->assertSessionHasErrors('name');
        $this->assertSame(0, $room->participants()->count());
    }

    public function test_results_stay_hidden_until_revealed_and_ranking_is_correct(): void
    {
        $room = $this->makeRoom();
        [$mueller, $schmidt, $weber] = $room->stations;

        $a = $this->join($room, 'Anna');
        $b = $this->join($room, 'Bernd', $weber);

        $this->as($room, $a)->get(route('play.results', $room))->assertRedirect(route('play.show', $room));
        $this->actingAs($room->owner)->get(route('play.results', $room))->assertRedirect(route('rooms.manage', $room));
        auth()->logout();

        $this->open($room, $mueller);
        $this->as($room, $a)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [6, 6]));
        $this->as($room, $b)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [8, 8]));

        $this->open($room, $schmidt);
        $this->as($room, $a)->post(route('play.vote', [$room, $schmidt]), $this->scores($room, [9, 10]));
        $this->as($room, $b)->post(route('play.vote', [$room, $schmidt]), $this->scores($room, [9, 8]));

        $this->open($room, $weber);
        $this->as($room, $a)->post(route('play.vote', [$room, $weber]), $this->scores($room, [2, 4]));

        $this->actingAs($room->owner)->post(route('rooms.reveal', $room), ['action' => 'next'])
            ->assertRedirect(route('play.results', $room));
        auth()->logout();

        $this->assertSame(Station::CLOSED, $weber->fresh()->status);

        $this->as($room, $a)->get(route('play.results', $room))
            ->assertOk()
            ->assertSee('Weber')
            ->assertDontSee('Schmidt')
            ->assertDontSee('Müller');

        $this->actingAs($room->owner)->post(route('rooms.reveal', $room), ['action' => 'all']);
        auth()->logout();

        $this->as($room, $a)->get(route('play.results', $room))
            ->assertOk()
            ->assertSeeInOrder(['Schmidt', '9,0', 'Müller', '7,0', 'Weber', '3,0'])
            ->assertSee('Die Besten je Kriterium');

        $this->as($room, $a)->get(route('play.show', $room))->assertRedirect(route('play.results', $room));
    }

    public function test_join_ignores_own_entry_when_exclusion_is_off(): void
    {
        $room = $this->poll();
        $this->post(route('play.join', $room), ['name' => 'Paul', 'station_id' => $room->stations[0]->id]);

        $this->assertNull($room->participants()->first()->station_id);
    }

    public function test_school_grades_rank_lower_grades_higher(): void
    {
        $room = $this->makeRoom(null, ['rating_style' => 'grades', 'criteria' => ['Gesamt'], 'exclude_own' => '0', 'one_at_a_time' => '0']);
        [$mueller, $schmidt] = [$room->stations[0], $room->stations[1]];
        $token = $this->join($room, 'Oma');
        $this->actingAs($room->owner)->post(route('rooms.open-all', $room))->assertRedirect();
        auth()->logout();

        $this->as($room, $token)->get(route('play.show', $room))->assertSee('sehr gut');
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [Room::gradeToScore(1)]))->assertRedirect();
        $this->as($room, $token)->post(route('play.vote', [$room, $schmidt]), $this->scores($room, [Room::gradeToScore(4)]))->assertRedirect();
        $this->as($room, $token)->post(route('play.vote', [$room, $room->stations[2]]), $this->scores($room, [7]))->assertSessionHasErrors();

        $results = \App\Support\Results::for($room->fresh());
        $this->assertSame('Müller', $results->first()['station']->name);
        $this->assertSame('1,00', $room->displayScore($results->first()['average']));

        $this->actingAs($room->owner)->post(route('rooms.reveal', $room), ['action' => 'all']);
        auth()->logout();
        $this->as($room, $token)->get(route('play.results', $room))->assertSee('Notenschnitt')->assertSee('4,00');

        $this->actingAs($room->owner)->patch(route('rooms.settings', $room), [
            'item_label' => 'Familie', 'items_label' => 'Familien', 'rating_style' => 'stars',
        ])->assertSessionHasErrors('rating_style');
        $this->assertTrue($room->fresh()->usesGrades());
    }

    public function test_own_entry_can_be_rated_once_the_exclusion_is_turned_off(): void
    {
        $room = $this->makeRoom();
        [$mueller] = $room->stations;
        $token = $this->join($room, 'Oma Erika', $mueller);
        $this->open($room, $mueller);
        $this->assertSame(0, $mueller->fresh()->eligibleVoterCount());

        $room->update(['exclude_own' => false]);

        $this->assertSame(1, $mueller->fresh()->eligibleVoterCount());
        $this->as($room, $token)->post(route('play.vote', [$room, $mueller]), $this->scores($room, [7, 9]))->assertRedirect();
        $this->assertSame(1, Ballot::count());
    }
}
