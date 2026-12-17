<?php

namespace App\Http\Controllers;

use App\Models\Ballot;
use App\Models\Room;
use App\Models\Station;
use App\Support\ParticipantSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlayVoteController extends Controller
{
    /**
     * Saves or changes the participant's rating of an open entry and moves on to the next entry they can rate.
     */
    public function vote(Request $request, Room $room, Station $station): RedirectResponse
    {
        abort_unless($station->room_id === $room->id, 404);

        $participant = ParticipantSession::current($request, $room);

        if (! $participant) {
            return redirect()->route('play.show', $room);
        }

        abort_if($room->isChoice(), 404);

        if (! $station->isOpen() || $room->isRevealing()) {
            return redirect()->route('play.show', $room)->with('error', 'Für „'.$station->name.'“ ist die Bewertung schon geschlossen.');
        }

        abort_unless($participant->canRate($station), 403, 'Deinen eigenen Eintrag bewerten die anderen.');

        $criteria = $room->criteria()->pluck('id');

        $rules = [];
        foreach ($criteria as $id) {
            $rules['scores.'.$id] = ['required', 'integer', 'between:1,'.$room->scoreMax()];
        }

        $data = $request->validate($rules, [
            'scores.*.required' => 'Bitte bewerte jedes Kriterium.',
            'scores.*.between' => $room->usesGrades() ? 'Noten gehen von 1 bis 6.' : 'Punkte gehen von 1 bis 10.',
        ]);

        DB::transaction(function () use ($station, $participant, $criteria, $data) {
            $ballot = Ballot::firstOrCreate([
                'station_id' => $station->id,
                'voter_hash' => $participant->voterHashFor($station),
            ]);

            foreach ($criteria as $id) {
                $ballot->ratings()->updateOrCreate(
                    ['criterion_id' => $id],
                    ['score' => (int) $data['scores'][$id]],
                );
            }

            $ballot->touch();
        });

        $room->touchActivity();

        $next = $room->stations()->where('status', Station::OPEN)->get()
            ->first(fn ($s) => $s->id !== $station->id && $participant->canRate($s)
                && ! Ballot::where('station_id', $s->id)->where('voter_hash', $participant->voterHashFor($s))->exists());

        return redirect()->route('play.show', $next ? [$room, 'station' => $next->id] : $room)
            ->with('status', 'Danke! Deine Bewertung für „'.$station->name.'“ ist gespeichert. Solange sie offen ist, kannst du sie noch ändern.');
    }

    /**
     * Saves the participant's choice in a poll, replacing any earlier one.
     * Up to the room's maximum number of options, without their own entry if that's excluded.
     */
    public function choose(Request $request, Room $room): RedirectResponse
    {
        abort_unless($room->isChoice(), 404);

        $participant = ParticipantSession::current($request, $room);

        if (! $participant) {
            return redirect()->route('play.show', $room);
        }

        if (! $room->voting_open || $room->isRevealing()) {
            return redirect()->route('play.show', $room)->with('error', 'Die Abstimmung ist gerade nicht offen.');
        }

        $allowed = $room->stations()->pluck('id')
            ->reject(fn ($id) => $room->exclude_own && $participant->station_id === $id)
            ->values()
            ->all();

        $data = $request->validate([
            'options' => ['required', 'array', 'min:1', 'max:'.$room->max_choices],
            'options.*' => ['integer', 'distinct', Rule::in($allowed)],
        ], [
            'options.required' => 'Triff zuerst eine Auswahl.',
            'options.max' => 'Du kannst höchstens '.$room->max_choices.' auswählen.',
            'options.*.in' => 'Diese Auswahl ist nicht möglich.',
        ]);

        $hash = $room->voterHash($participant);

        DB::transaction(function () use ($room, $hash, $data) {
            $room->choices()->where('voter_hash', $hash)->delete();

            foreach ($data['options'] as $stationId) {
                $room->choices()->create(['station_id' => $stationId, 'voter_hash' => $hash]);
            }
        });

        $room->touchActivity();

        return redirect()->route('play.show', $room)->with('status', 'Danke! Deine Stimme ist gespeichert. Solange die Abstimmung offen ist, kannst du sie noch ändern.');
    }
}
