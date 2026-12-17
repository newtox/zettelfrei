<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesRooms;
use App\Models\Room;
use App\Models\Station;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoomVotingController extends Controller
{
    use ManagesRooms;

    /**
     * Opens the poll or all entries at once. Not possible in rooms that go one at a time.
     */
    public function openAll(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        abort_if($room->isRevealing(), 422);

        if ($room->isChoice()) {
            $room->update(['voting_open' => true]);

            return back()->with('status', 'Die Abstimmung ist offen.');
        }

        abort_if($room->one_at_a_time, 422);

        $room->stations()->update(['status' => Station::OPEN]);

        return back()->with('status', 'Alle '.$room->items_label.' sind zur Bewertung offen.');
    }

    /**
     * Closes the voting for all entries.
     */
    public function closeAll(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $room->update(['voting_open' => false]);
        $room->stations()->where('status', Station::OPEN)->update(['status' => Station::CLOSED]);

        return back()->with('status', 'Abstimmung geschlossen.');
    }

    /**
     * Reveals the next place, all places, or hides the results again. Revealing closes the voting.
     */
    public function reveal(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $data = $request->validate(['action' => ['required', Rule::in(['next', 'all', 'hide'])]]);

        $count = $room->stations()->count();

        if ($data['action'] !== 'hide') {
            $room->stations()->where('status', Station::OPEN)->update(['status' => Station::CLOSED]);
            $room->voting_open = false;
        }

        $room->reveal_step = match ($data['action']) {
            'next' => min($room->reveal_step + 1, $count),
            'all' => $count,
            'hide' => 0,
        };
        $room->save();

        return $data['action'] === 'hide'
            ? back()->with('status', 'Ergebnisse wieder verborgen.')
            : redirect()->route('play.results', $room);
    }

    /**
     * Deletes all votes, optionally keeping the participants and photos, see Room::resetVotes().
     */
    public function reset(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $room->resetVotes($request->boolean('keep_participants'), $request->boolean('keep_photos'));

        return redirect()->route('rooms.manage', $room)->with('status', 'Raum zurückgesetzt. Alle Stimmen sind gelöscht.');
    }
}
