<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesRooms;
use App\Models\Room;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoomCriterionController extends Controller
{
    use ManagesRooms;

    public function store(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('criteria')->where('room_id', $room->id)],
        ], ['name.unique' => 'Dieses Kriterium gibt es schon.', 'name.required' => 'Trag einen Namen für das neue Kriterium ein.']);

        $room->criteria()->create([
            'name' => trim($data['name']),
            'position' => (int) $room->criteria()->max('position') + 1,
        ]);

        return back()->with('status', 'Kriterium hinzugefügt.');
    }

    /**
     * Removes a criterion. At least one has to stay.
     */
    public function destroy(Request $request, Room $room, int $criterion): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        abort_if($room->criteria()->count() <= 1, 422, 'Mindestens ein Kriterium muss bleiben.');

        $room->criteria()->whereKey($criterion)->firstOrFail()->delete();

        return back()->with('status', 'Kriterium entfernt.');
    }

    public function move(Request $request, Room $room, int $criterion, string $direction): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $this->moveItem($room->criteria()->get(), $criterion, $direction);

        return back();
    }
}
