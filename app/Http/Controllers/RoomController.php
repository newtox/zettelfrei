<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesRooms;
use App\Models\Preset;
use App\Models\Room;
use App\Models\Station;
use App\Support\RoomAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RoomController extends Controller
{
    use ManagesRooms;

    public function create(Request $request): View
    {
        return view('rooms.create', [
            'presets' => Preset::availableFor($request->user())->get(),
            'templates' => Room::TEMPLATES,
            'canSavePreset' => (bool) $request->user(),
        ]);
    }

    /**
     * Creates a room with its criteria and entries, and optionally saves the criteria as a preset.
     * Rooms can be created without an account. The browser gets the right to manage it either way.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'criteria' => $this->cleanList($request->input('criteria', [])),
            'stations' => $this->cleanList($request->input('stations', [])),
        ]);

        $isScore = $request->input('mode', Room::SCORE) !== Room::CHOICE;

        $data = $request->validate(array_merge($this->settingsRules(), [
            'name' => ['required', 'string', 'max:80'],
            'theme' => ['required', Rule::in(array_keys(Room::THEMES))],
            'mode' => ['required', Rule::in(array_keys(Room::MODES))],
            'criteria' => $isScore ? ['required', 'array', 'min:1', 'max:15'] : ['nullable', 'array'],
            'criteria.*' => ['string', 'max:60', 'distinct:ignore_case'],
            'stations' => ['required', 'array', $isScore ? 'min:1' : 'min:2', 'max:40'],
            'stations.*' => ['string', 'max:60', 'distinct:ignore_case'],
            'save_preset' => ['nullable', 'boolean'],
            'preset_name' => ['nullable', Rule::requiredIf($isScore && $request->user() && $request->boolean('save_preset')), 'string', 'max:60'],
        ]), $this->messages());

        $room = DB::transaction(function () use ($request, $data, $isScore) {
            $room = new Room($this->settingsFrom($request, $data) + [
                'name' => $data['name'],
                'theme' => $data['theme'],
                'mode' => $data['mode'],
            ]);
            $room->user_id = $request->user()?->id;
            $room->save();

            if ($isScore) {
                foreach ($data['criteria'] as $i => $name) {
                    $room->criteria()->create(['name' => $name, 'position' => $i]);
                }
            }

            foreach ($data['stations'] as $i => $name) {
                $room->stations()->create(['name' => $name, 'position' => $i]);
            }

            if ($isScore && $request->user() && $request->boolean('save_preset')) {
                $request->user()->presets()->create([
                    'name' => $data['preset_name'],
                    'criteria' => $data['criteria'],
                ]);
            }

            return $room;
        });

        RoomAccess::grant($room);

        return redirect()->route('rooms.manage', $room)->with('created', true);
    }

    /**
     * Shows the room's management page. Some settings are locked once someone has voted.
     */
    public function manage(Request $request, Room $room): View
    {
        $this->authorizeOwner($request, $room);

        $room->load(['criteria', 'stations' => fn ($q) => $q->withCount(['ballots', 'photos']), 'participants.station']);

        return view('rooms.manage', [
            'room' => $room,
            'locked' => $room->hasBallots(),
        ]);
    }

    /**
     * Saves the name, the theme or whether new participants can join.
     */
    public function update(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'theme' => ['sometimes', 'required', Rule::in(array_keys(Room::THEMES))],
            'join_locked' => ['sometimes', 'boolean'],
        ]);

        $room->update($data);

        return back()->with('status', 'Gespeichert.');
    }

    /**
     * Saves the room's settings. Switching between grades and points isn't possible once someone has voted.
     * If entries are now opened one at a time, all but one open entry are closed.
     */
    public function updateSettings(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $data = $request->validate($this->settingsRules(), $this->messages());

        if (isset($data['rating_style']) && ($data['rating_style'] === 'grades') !== $room->usesGrades() && $room->hasBallots()) {
            return back()->withErrors(['rating_style' => 'Zwischen Schulnoten und Punkten lässt sich nur wechseln, solange noch niemand abgestimmt hat. Setz den Raum vorher zurück.']);
        }

        $room->update($this->settingsFrom($request, $data));

        if ($room->isScore() && $room->one_at_a_time && $room->stations()->where('status', Station::OPEN)->count() > 1) {
            $keep = $room->stations()->where('status', Station::OPEN)->first();
            $room->stations()->where('status', Station::OPEN)->where('id', '!=', $keep->id)->update(['status' => Station::CLOSED]);
        }

        return back()->with('status', 'Einstellungen gespeichert.');
    }

    /**
     * Deletes the room with its photo files and takes this browser's access away.
     */
    public function destroy(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $room->deletePhotoFiles();
        $room->delete();
        RoomAccess::revoke($room);

        return redirect()->route($request->user() ? 'dashboard' : 'home')->with('status', 'Raum gelöscht.');
    }

    /**
     * Grants this browser the right to manage the room through the secret admin link.
     */
    public function claim(Request $request, Room $room, string $token): RedirectResponse
    {
        abort_unless(hash_equals((string) $room->admin_token, $token), 404);

        RoomAccess::grant($room);

        return redirect()->route('rooms.manage', $room)->with('status', 'Du verwaltest jetzt diesen Raum auf diesem Gerät.');
    }

    /**
     * Creates a new admin link. Other browsers that only had the old one lose access.
     */
    public function regenerateToken(Request $request, Room $room): RedirectResponse
    {
        $this->authorizeOwner($request, $room);

        $room->admin_token = Str::random(40);
        $room->save();
        RoomAccess::grant($room);

        return back()->with('status', 'Neuer Admin-Link erstellt. Der alte funktioniert nicht mehr, andere Geräte mit dem alten Link verlieren den Zugriff.');
    }

    /**
     * The live numbers for the management page: participants, voters and the counts per entry.
     */
    public function state(Request $request, Room $room): JsonResponse
    {
        $this->authorizeOwner($request, $room);

        $room->load('stations');

        return response()->json([
            'participants' => $room->participants()->count(),
            'voters' => $room->isChoice() ? $room->voterCount() : null,
            'stations' => $room->stations->map(fn (Station $s) => [
                'id' => $s->id,
                'status' => $s->status,
                'votes' => $room->isChoice() ? null : $s->ballots()->count(),
                'eligible' => $s->eligibleVoterCount(),
                'photos' => $s->photos()->count(),
            ]),
        ]);
    }

    private function settingsRules(): array
    {
        return [
            'item_label' => ['required', 'string', 'max:30'],
            'items_label' => ['required', 'string', 'max:30'],
            'exclude_own' => ['nullable', 'boolean'],
            'own_question' => ['nullable', 'string', 'max:120'],
            'own_none_label' => ['nullable', 'string', 'max:40'],
            'photos_enabled' => ['nullable', 'boolean'],
            'photos_own_only' => ['nullable', 'boolean'],
            'one_at_a_time' => ['nullable', 'boolean'],
            'max_choices' => ['nullable', 'integer', 'between:1,10'],
            'rating_style' => ['nullable', Rule::in(array_keys(Room::RATING_STYLES))],
        ];
    }

    /**
     * Turns the validated settings into room attributes. Empty texts become null, so the defaults apply.
     *
     * @param  Request  $request
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function settingsFrom(Request $request, array $data): array
    {
        return [
            'item_label' => trim($data['item_label']),
            'items_label' => trim($data['items_label']),
            'exclude_own' => $request->boolean('exclude_own'),
            'own_question' => trim((string) ($data['own_question'] ?? '')) ?: null,
            'own_none_label' => trim((string) ($data['own_none_label'] ?? '')) ?: null,
            'photos_enabled' => $request->boolean('photos_enabled'),
            'photos_own_only' => $request->boolean('photos_own_only'),
            'one_at_a_time' => $request->boolean('one_at_a_time'),
            'max_choices' => (int) ($data['max_choices'] ?? 1),
        ] + (isset($data['rating_style']) ? ['rating_style' => $data['rating_style']] : []);
    }

    private function messages(): array
    {
        return [
            'criteria.required' => 'Mindestens ein Kriterium wird benötigt.',
            'stations.required' => 'Trag mindestens einen Eintrag ein.',
            'stations.min' => 'Für eine Umfrage braucht es mindestens zwei Optionen.',
            'criteria.*.distinct' => 'Das Kriterium „:input“ steht mehrfach in der Liste.',
            'stations.*.distinct' => '„:input“ steht mehrfach in der Liste.',
            'preset_name.required' => 'Gib der Vorlage einen Namen.',
            'name.required' => 'Gib dem Raum einen Namen.',
            'item_label.required' => 'Wie heißt ein einzelner Eintrag?',
            'items_label.required' => 'Wie heißen mehrere Einträge?',
        ];
    }

    /**
     * Trims the list's values and drops the empty ones, e.g. unused input rows.
     *
     * @return list<string>
     */
    private function cleanList(mixed $list): array
    {
        return collect(is_array($list) ? $list : [])
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->values()
            ->all();
    }
}
