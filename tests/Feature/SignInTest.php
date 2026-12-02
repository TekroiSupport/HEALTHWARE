<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Identity\Totp;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private function code(): string
    {
        return Totp::code(self::SECRET, now()->getTimestamp());
    }

    public function test_sign_in_page_renders_without_a_menu(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('nav', []));
    }

    public function test_wrong_password_is_refused(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => 'Email or password is not correct.']);
        $this->assertGuest();
    }

    public function test_an_inactive_user_cannot_sign_in(): void
    {
        $user = User::factory()->inactive()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_dealer_cannot_sign_in_here(): void
    {
        $user = User::factory()->role(Role::Dealer)->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_sign_in_is_throttled_after_five_failures(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringStartsWith('Too many attempts', session('errors')->first('email'));
    }

    public function test_first_sign_in_goes_to_authenticator_setup(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/two-factor/setup');
        $this->assertAuthenticatedAs($user);

        // password alone does not open the app
        $this->get('/')->assertRedirect('/two-factor/setup');

        $this->get('/two-factor/setup')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/TwoFactorSetup')
            ->where('nav', [])
            ->where('uri', fn (string $uri) => str_starts_with($uri, 'otpauth://totp/')));
    }

    public function test_setup_is_confirmed_with_a_code_from_the_app(): void
    {
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->get('/two-factor/setup');
        $secret = session('two_factor.pending_secret');

        $this->post('/two-factor/setup', ['code' => '000000'])->assertSessionHasErrors('code');

        $this->post('/two-factor/setup', ['code' => Totp::code($secret, now()->getTimestamp())])
            ->assertRedirect('/');

        $user->refresh();
        $this->assertTrue($user->hasTwoFactor());
        $this->assertSame($secret, $user->two_factor_secret);
        $this->assertNotSame($secret, $user->getRawOriginal('two_factor_secret'), 'secret is stored encrypted');
        $this->assertNotNull($user->last_login_at);
        $this->get('/')->assertOk();
    }

    public function test_later_sign_ins_ask_for_a_code(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/two-factor');
        $this->get('/')->assertRedirect('/two-factor');

        $this->post('/two-factor', ['code' => $this->code()])->assertRedirect('/');
        $this->get('/')->assertOk();
    }

    public function test_a_wrong_code_is_refused(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $wrong = $this->code() === '123456' ? '654321' : '123456';
        $this->post('/two-factor', ['code' => $wrong])
            ->assertSessionHasErrors(['code']);
        $this->get('/')->assertRedirect('/two-factor');
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $code = $this->code();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post('/two-factor', ['code' => $code])->assertRedirect('/');
        $this->post('/logout');

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post('/two-factor', ['code' => $code])->assertSessionHasErrors('code');
    }

    public function test_a_user_deactivated_while_signed_in_is_signed_out(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
        $this->get('/')->assertOk();

        $user->update(['active' => false]);

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_sign_out(): void
    {
        $user = User::factory()->withTwoFactor()->create();

        $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true])
            ->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }
}
