<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AppFrameTest extends TestCase
{
    public function test_home_renders_with_no_menu_for_a_guest(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Home')
                ->where('nav', [])
                ->where('auth.user', null)
                ->where('menuKey', 'home'));
    }

    public function test_a_signed_in_user_gets_the_menu_of_their_role(): void
    {
        $user = new User(['name' => 'Anand Rao']);
        $user->setAttribute('role', Role::Exec->value);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.roleLabel', 'Sales Exec')
                ->has('nav', 18)
                ->where('nav.0.label', 'Home')
                ->where('nav.0.href', '/')
                ->where('nav.1.label', 'Leads')
                ->where('nav.1.href', null));
    }

    public function test_coming_soon_shows_the_menu_label(): void
    {
        $this->get('/coming-soon/universe')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ComingSoon')
                ->where('label', 'Universe')
                ->where('menuKey', 'universe'));
    }

    public function test_coming_soon_rejects_an_unknown_key(): void
    {
        $this->get('/coming-soon/not-a-module')->assertNotFound();
    }
}
