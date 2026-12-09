<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class PresetTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_presets_can_be_created_and_are_private(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)->post(route('presets.store'), [
            'name' => 'Unsere Liste',
            'criteria' => ['Lametta', 'Kugeln', ''],
        ])->assertRedirect();

        $preset = $user->presets()->first();
        $this->assertSame(['Lametta', 'Kugeln'], $preset->criteria);

        $this->actingAs($user)->get(route('rooms.create'))->assertSee('Unsere Liste')->assertSee('Nur Gesamteindruck');
        $this->actingAs($other)->get(route('rooms.create'))->assertDontSee('Unsere Liste');
        $this->actingAs($other)->delete(route('presets.destroy', $preset))->assertForbidden();
    }

    public function test_criteria_can_be_saved_as_preset_when_creating_room(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('rooms.store'), [
            'name' => 'Test',
            'theme' => 'dark',
            'mode' => 'score',
            'item_label' => 'Beitrag',
            'items_label' => 'Beiträge',
            'criteria' => ['Glitzer'],
            'stations' => ['Eins'],
            'save_preset' => '1',
            'preset_name' => 'Glitzer-Wertung',
        ])->assertRedirect();

        $this->assertSame(['Glitzer'], $user->presets()->where('name', 'Glitzer-Wertung')->first()->criteria);
    }
}
