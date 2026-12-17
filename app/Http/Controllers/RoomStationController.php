<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesRooms;
use App\Models\Room;
use App\Models\Station;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class RoomStationController extends Controller
{
    use ManagesRooms;

    public function store(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('stations')->where('room_id', $room->id)],
        ], ['name.unique' => 'Diesen Eintrag gibt es schon.', 'name.required' => 'Trag einen Namen für den neuen Eintrag ein.']);

        $room->stations()->create([
            'name' => trim($data['name']),
            'position' => (int) $room->stations()->max('position') + 1,
        ]);

        return back()->with('status', $room->item_label.' hinzugefügt.');
    }

    public function update(Request $request, Room $room, Station $station): RedirectResponse
    {
        $this->authorizeOwner($request, $room);
        $this->assertBelongs($room, $station);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('stations')->where('room_id', $room->id)->ignore($station->id)],
        ], ['name.unique' => 'Diesen Eintrag gibt es schon.', 'name.required' => 'Der Eintrag braucht einen Namen.']);

        $station->update(['name' => trim($data['name'])]);

        return back()->with('status', 'Umbenannt.');
    }

    /**
     * Removes the entry with its votes and photo files.
     */
    public function destroy(Request $request, Room $room, Station $station): RedirectResponse
    {
        $this->authorizeOwner($request, $room);
        $this->assertBelongs($room, $station);

        $paths = $station->photos()->pluck('path')->all();
        $station->delete();
        Storage::disk('local')->delete($paths);

        return back()->with('status', $room->item_label.' entfernt.');
    }

    public function move(Request $request, Room $room, Station $station, string $direction): RedirectResponse
    {
        $this->authorizeOwner($request, $room);
        $this->assertBelongs($room, $station);

        $this->moveItem($room->stations()->get(), $station->id, $direction);

        return back();
    }

    /**
     * Opens the entry for voting. In rooms that go one at a time, the other open entries are closed.
     */
    public function open(Request $request, Room $room, Station $station): RedirectResponse
    {
        $this->authorizeOwner($request, $room);
        $this->assertBelongs($room, $station);

        abort_if($room->isChoice() || $room->isRevealing(), 422);

        DB::transaction(function () use ($room, $station) {
            if ($room->one_at_a_time) {
                $room->stations()->where('status', Station::OPEN)->where('id', '!=', $station->id)->update(['status' => Station::CLOSED]);
            }
            $station->update(['status' => Station::OPEN]);
        });

        return back()->with('status', '„'.$station->name.'“ ist jetzt zur Bewertung offen.');
    }

    public function close(Request $request, Room $room, Station $station): RedirectResponse
    {
        $this->authorizeOwner($request, $room);
        $this->assertBelongs($room, $station);

        $station->update(['status' => Station::CLOSED]);

        return back()->with('status', 'Bewertung für „'.$station->name.'“ geschlossen.');
    }
}
