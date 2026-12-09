<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Room;
use App\Models\Station;
use App\Support\RoomAccess;
use Illuminate\Http\Request;

trait ManagesRooms
{
    protected function authorizeOwner(Request $request, Room $room): void
    {
        abort_unless(RoomAccess::canManage($request, $room), 403);

        if (! $request->isMethodSafe()) {
            $room->touchActivity();
        }
    }

    protected function assertBelongs(Room $room, Station $station): void
    {
        abort_unless($station->room_id === $room->id, 404);
    }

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
