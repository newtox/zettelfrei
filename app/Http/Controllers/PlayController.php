<?php

namespace App\Http\Controllers;

use App\Models\Ballot;
use App\Models\Participant;
use App\Models\Room;
use App\Support\ParticipantSession;
use App\Support\Results;
use App\Support\RoomAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlayController extends Controller
{
    /**
     * Opens the room for the entered code. Spaces and other characters in the code are ignored.
     */
    public function find(Request $request): RedirectResponse
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->input('code')));

        $room = Room::where('code', $code)->first();

        if (! $room) {
            return back()->withErrors(['code' => 'Diesen Raum gibt es nicht. Prüf den Code nochmal.'])->withInput();
        }

        return redirect()->route('play.show', $room);
    }

    /**
     * The participant's main page. Shows the join form until they've joined and the results once they're revealed.
     * In choice rooms it shows the options, in score rooms the entry to rate:
     * the one in the URL, else the first open one they haven't rated yet.
     */
    public function show(Request $request, Room $room): View|RedirectResponse
    {
        $participant = ParticipantSession::current($request, $room);
        $room->load(['criteria', 'stations']);

        if (! $participant) {
            return view('play.join', ['room' => $room]);
        }

        if ($room->isRevealing()) {
            return redirect()->route('play.results', $room);
        }

        if ($room->isChoice()) {
            $room->load('stations.photos');

            return view('play.choice', [
                'room' => $room,
                'participant' => $participant,
                'picked' => $room->choices()->where('voter_hash', $room->voterHash($participant))->pluck('station_id')->all(),
                'stateKey' => $this->stateKey($room),
            ]);
        }

        $open = $room->openStations();
        $votedStations = $this->votedStationIds($room, $participant);
        $station = $open->firstWhere('id', (int) $request->query('station'))
            ?? $open->first(fn ($s) => $participant->canRate($s) && ! in_array($s->id, $votedStations))
            ?? $open->first();
        $ballot = null;

        if ($station && $participant->canRate($station)) {
            $ballot = Ballot::with('ratings')
                ->where('station_id', $station->id)
                ->where('voter_hash', $participant->voterHashFor($station))
                ->first();
        }

        return view('play.show', [
            'room' => $room,
            'participant' => $participant,
            'station' => $station?->load('photos'),
            'ballot' => $ballot,
            'scores' => $ballot ? $ballot->ratings->pluck('score', 'criterion_id') : collect(),
            'votedStations' => $votedStations,
            'openStations' => $open,
            'isOwner' => RoomAccess::canManage($request, $room),
            'stateKey' => $this->stateKey($room),
        ]);
    }

    /**
     * Joins the room with a name that's unique in the room, and the entry the participant belongs to.
     * Not possible while the room is locked.
     */
    public function join(Request $request, Room $room): RedirectResponse
    {
        if (ParticipantSession::current($request, $room)) {
            return redirect()->route('play.show', $room);
        }

        if ($room->join_locked) {
            return back()->withErrors(['name' => 'Der Raum nimmt gerade keine neuen Leute auf.']);
        }

        $request->merge(['name' => trim(preg_replace('/\s+/', ' ', (string) $request->input('name')))]);

        if (! $room->exclude_own) {
            $request->merge(['station_id' => null]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:40', Rule::unique('participants')->where('room_id', $room->id)],
            'station_id' => ['nullable', 'integer', Rule::exists('stations', 'id')->where('room_id', $room->id)],
        ], [
            'name.required' => 'Trag deinen Namen ein, dann geht’s los.',
            'name.min' => 'Dein Name braucht mindestens 2 Zeichen.',
            'name.unique' => 'Diesen Namen gibt es in diesem Raum schon. Nimm z. B. noch den Anfangsbuchstaben deines Nachnamens dazu.',
        ]);

        ParticipantSession::create($room, $data['name'], $data['station_id'] ?? null);
        $room->touchActivity();

        return redirect()->route('play.show', $room);
    }

    /**
     * Leaves the room. Votes already cast stay, anonymously.
     */
    public function leave(Request $request, Room $room): RedirectResponse
    {
        $participant = ParticipantSession::current($request, $room);

        if ($participant) {
            $participant->delete();
        }

        ParticipantSession::forget($room);

        return redirect()->route('play.show', $room);
    }

    /**
     * The current state for polling: whether something changed, how far the reveal is,
     * and the vote count of the current entry or the poll.
     */
    public function state(Request $request, Room $room): JsonResponse
    {
        $participant = ParticipantSession::current($request, $room);
        $isOwner = RoomAccess::canManage($request, $room);

        abort_unless($participant || $isOwner, 403);

        $room->load('stations');
        $station = $room->stations->firstWhere('id', (int) $request->query('station')) ?? $room->activeStation();

        return response()->json([
            'key' => $this->stateKey($room),
            'reveal' => $room->reveal_step,
            'voters' => $room->isChoice() ? $room->voterCount() : null,
            'eligible' => $room->isChoice() ? $room->eligibleChoiceVoters() : null,
            'station' => $station && $room->isScore() ? [
                'id' => $station->id,
                'votes' => $station->ballots()->count(),
                'eligible' => $station->eligibleVoterCount(),
                'photos' => $station->photos()->count(),
            ] : null,
        ]);
    }

    /**
     * Shows the results as far as they've been revealed. The entries are revealed from last place to first.
     */
    public function results(Request $request, Room $room): View|RedirectResponse
    {
        $participant = ParticipantSession::current($request, $room);
        $isOwner = RoomAccess::canManage($request, $room);

        if (! $participant && ! $isOwner) {
            return redirect()->route('play.show', $room);
        }

        if (! $room->isRevealing()) {
            return $isOwner ? redirect()->route('rooms.manage', $room) : redirect()->route('play.show', $room);
        }

        $results = Results::for($room);
        $count = $results->count();
        $visibleFrom = $count - $room->reveal_step;

        $room->stations->load('photos');

        return view('play.results', [
            'room' => $room,
            'participant' => $participant,
            'isOwner' => $isOwner,
            'results' => $results->map(fn ($row, $i) => $row + ['visible' => $i >= $visibleFrom, 'fresh' => $i === $visibleFrom]),
            'full' => $room->isFullyRevealed(),
            'winners' => $room->isFullyRevealed() ? Results::categoryWinners($room, $results) : collect(),
            'stateKey' => $this->stateKey($room),
        ]);
    }

    /**
     * Shows the photos of all entries to participants and managers.
     */
    public function gallery(Request $request, Room $room): View|RedirectResponse
    {
        $participant = ParticipantSession::current($request, $room);
        $isOwner = RoomAccess::canManage($request, $room);

        if (! $participant && ! $isOwner) {
            return redirect()->route('play.show', $room);
        }

        abort_unless($room->photos_enabled || $room->photos()->exists(), 404);

        $room->load(['stations.photos']);

        return view('play.gallery', [
            'room' => $room,
            'participant' => $participant,
            'isOwner' => $isOwner,
        ]);
    }

    /**
     * The IDs of the entries the participant has already rated.
     *
     * @return list<int>
     */
    private function votedStationIds(Room $room, Participant $participant): array
    {
        $hashes = $room->stations->mapWithKeys(fn ($s) => [$participant->voterHashFor($s) => $s->id]);

        return Ballot::whereIn('voter_hash', $hashes->keys())
            ->pluck('voter_hash')
            ->map(fn ($h) => $hashes[$h])
            ->all();
    }

    /**
     * A hash of everything that changes the participant's page.
     * The page reloads when it differs from the one it was loaded with.
     */
    private function stateKey(Room $room): string
    {
        return md5($room->reveal_step.'|'.(int) $room->voting_open.'|'.$room->mode.'|'.$room->stations->map(fn ($s) => $s->id.':'.$s->status)->join(','));
    }
}
