<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRooms;
use Tests\TestCase;

class PagesTest extends TestCase
{
    use RefreshDatabase, InteractsWithRooms;

    public function test_guests_are_sent_to_login_for_account_pages(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('presets.index'))->assertRedirect(route('login'));
        $this->get(route('admin.rooms'))->assertRedirect(route('login'));
    }

    public function test_public_registration_is_gone(): void
    {
        $this->get('/registrieren')->assertNotFound();
        $this->post('/registrieren', ['email' => 'x@example.com'])->assertNotFound();
    }

    public function test_pages_have_preview_metadata_and_are_not_indexed(): void
    {
        $this->get(route('home'))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false)
            ->assertSee('property="og:image"', false)
            ->assertSee('og-image.png', false);

        $room = $this->makeRoom();

        $this->anonymous()->get(route('play.show', $room))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('<meta property="og:title" content="'.e($room->name.' – Zettelfrei').'">', false)
            ->assertSee('Du wurdest zu „'.$room->name.'“ eingeladen.', false);
    }
}
