<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Room;
use App\Models\Station;
use App\Support\RoomAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

trait ManagesRooms
{
    /**
     * Aborts unless the request may manage the room. Changes count as activity, so the room isn't deleted.
     */
    protected function authorizeOwner(Request $request, Room $room): void
    {
        abort_unless(RoomAccess::canManage($request, $room), 403);

        if (! $request->isMethodSafe()) {
            $room->touchActivity();
        }
    }

    /**
     * Returns 404 if the entry belongs to another room.
     */
    protected function assertBelongs(Room $room, Station $station): void
    {
        abort_unless($station->room_id === $room->id, 404);
    }

    /**
     * Moves an entry or criterion one place up or down and saves the new order.
     * Does nothing at the start or end of the list.
     *
     * @param  Collection<int, Model>  $items  The items in their current order.
     * @param  int  $id
     * @param  string  $direction  up or down.
     */
    protected function moveItem($items, int $id, string $direction): void
    {
        $items = $items->values();
        $index = $items->search(fn ($i) => $i->id === $id);

        abort_if($index === false, 404);

        $target = $direction === 'up' ? $index - 1 : $index + 1;

        if ($target < 0 || $target >= $items->count()) {
            return;
        }

        $ordered = $items->all();
        [$ordered[$index], $ordered[$target]] = [$ordered[$target], $ordered[$index]];

        foreach ($ordered as $position => $item) {
            $item->update(['position' => $position]);
        }
    }
}
