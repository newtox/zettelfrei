<?php

namespace App\Http\Controllers;

use App\Support\RoomAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HomeController extends Controller
{
    /**
     * Shows the start page with the rooms this browser can manage.
     */
    public function __invoke(Request $request): View
    {
        return view('home', [
            'deviceRooms' => RoomAccess::roomsOnDevice($request),
        ]);
    }
}
