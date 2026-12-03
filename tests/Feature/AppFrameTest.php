<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AppFrameTest extends TestCase
{
    use RefreshDatabase;

    private function signedIn(Role $role): static
    {
        $user = User::factory()->role($role)->create(['name' => 'Anand Rao']);

        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/coming-soon/universe')->assertRedirect('/login');
    }

    public function test_a_signed_in_user_gets_the_menu_of_their_role(): void
    {
        $this->signedIn(Role::Exec)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Home')
                ->where('auth.user.roleLabel', 'Sales Exec')
                ->where('menuKey', 'home')
                ->has('nav', 19)
                ->where('nav.0.label', 'Home')
                ->where('nav.0.href', '/')
                ->where('nav.1.label', 'Leads')
                ->where('nav.1.href', '/leads')
                ->where('nav.2.label', 'Universe')
                ->where('nav.2.href', '/universe')
                ->where('nav.11.label', 'Tenders')
                ->where('nav.11.href', '/tenders')
                // every entry of the Sales Exec's menu is built now
                ->where('nav', fn ($nav) => collect($nav)->every(fn ($i) => $i['href'] !== null)));

        // every entry of every role's menu is built now, but Admin's "Dealer order approvals": under
        // decision D26 the RM and the NSM approve dealer orders, so it stays "Coming soon" until HWPL says
        // what Admin should do there
        foreach (Role::cases() as $role) {
            $this->signedIn($role)->get('/library')->assertInertia(fn (Assert $page) => $page
                ->where('nav', fn ($nav) => collect($nav)->every(fn ($i) => $i['href'] !== null || $i['key'] === 'dealer-order-approvals')));
        }
    }

    public function test_coming_soon_shows_the_menu_label(): void
    {
        $this->signedIn(Role::Rm)
            ->get('/coming-soon/universe')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ComingSoon')
                ->where('label', 'Universe')
                ->where('menuKey', 'universe'));
    }

    public function test_coming_soon_rejects_an_unknown_key(): void
    {
        $this->signedIn(Role::Exec)->get('/coming-soon/not-a-module')->assertNotFound();
    }
}
