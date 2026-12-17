<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesRooms;
use App\Models\Room;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RoomParticipantController extends Controller
{
    use ManagesRooms;

    /**
     * Removes a participant from the room. Their votes stay, anonymously.
     */
    public function destroy(Request $request, Room $room, int $participant): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $room->participants()->whereKey($participant)->firstOrFail()->delete();

        return back()->with('status', 'Aus dem Raum entfernt. Bereits abgegebene Stimmen bleiben anonym erhalten.');
    }
}
