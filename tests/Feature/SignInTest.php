<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use App\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\RecordingSms;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use RefreshDatabase;

    private RecordingSms $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sms = new RecordingSms;
        $this->app->instance(SmsSender::class, $this->sms);
    }

    private function password(User $user): TestResponse
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    }

    public function test_sign_in_page_renders_without_a_menu(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('nav', []));
    }

    public function test_password_then_sms_code_opens_the_app(): void
    {
        $user = User::factory()->create(['mobile' => '+919848012345']);

        $this->password($user)->assertRedirect('/verify');
        $this->assertCount(1, $this->sms->sent);
        $this->assertSame('+919848012345', $this->sms->sent[0]['to']);
        $this->assertStringContainsString('is your Healthware CRM sign-in code. It is valid for 5 minutes.', $this->sms->sent[0]['message']);

        // password alone does not open the app
        $this->get('/')->assertRedirect('/verify');
        $this->get('/verify')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/VerifyCode')
            ->where('mobile', '+91 ••••• ••345')
            ->where('nav', []));

        $this->post('/verify', ['code' => $this->sms->lastCode()])->assertRedirect('/');
        $this->get('/')->assertOk();
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_only_a_hash_of_the_code_is_stored(): void
    {
        $user = User::factory()->create();
        $this->password($user);

        $stored = DB::table('login_otps')->where('user_id', $user->id)->value('code_hash');
        $this->assertNotSame($this->sms->lastCode(), $stored);
        $this->assertTrue(password_verify($this->sms->lastCode(), $stored));
    }

    public function test_wrong_password_sends_nothing(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => 'Email or password is not correct.']);
        $this->assertGuest();
        $this->assertSame([], $this->sms->sent);
    }

    public function test_inactive_users_and_dealers_cannot_sign_in_here(): void
    {
        foreach ([User::factory()->inactive()->create(), User::factory()->role(Role::Dealer)->create()] as $user) {
            $this->password($user)->assertSessionHasErrors('email');
            $this->assertGuest();
        }
        $this->assertSame([], $this->sms->sent);
    }

    public function test_a_user_without_a_mobile_is_told_to_ask_admin(): void
    {
        $user = User::factory()->withoutMobile()->create();

        $this->password($user)->assertSessionHasErrors(['email' => 'No mobile number is registered for you, so the sign-in code cannot be sent. Ask the CRM Admin to add it.']);
        $this->assertGuest();
    }

    public function test_when_the_sms_fails_the_user_is_not_signed_in(): void
    {
        $this->sms->fail = true;
        $user = User::factory()->create();

        $this->password($user)->assertSessionHasErrors(['email' => 'The sign-in code could not be sent. Try again in a minute.']);
        $this->assertGuest();
    }

    public function test_sign_in_is_throttled_after_five_wrong_passwords(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->password($user)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringStartsWith('Too many attempts', session('errors')->first('email'));
    }

    public function test_a_wrong_code_is_refused_and_five_wrong_codes_lock_it(): void
    {
        $user = User::factory()->create();
        $this->password($user);
        $right = $this->sms->lastCode();
        $wrong = $right === '000000' ? '111111' : '000000';

        $this->post('/verify', ['code' => $wrong])
            ->assertSessionHasErrors(['code' => 'That code is not correct. Check the SMS and try again.']);
        $this->get('/')->assertRedirect('/verify');

        for ($i = 0; $i < 4; $i++) {
            $this->post('/verify', ['code' => $wrong]);
        }
        $this->post('/verify', ['code' => $right])
            ->assertSessionHasErrors(['code' => 'Too many wrong codes. Send a new one.']);
    }

    public function test_a_code_expires_after_five_minutes(): void
    {
        $user = User::factory()->create();
        $this->password($user);

        $this->travel(5)->minutes();
        $this->post('/verify', ['code' => $this->sms->lastCode()])
            ->assertSessionHasErrors(['code' => 'That code has expired. Send a new one.']);
    }

    public function test_a_code_works_once(): void
    {
        $user = User::factory()->create();
        $this->password($user);
        $code = $this->sms->lastCode();
        $this->post('/verify', ['code' => $code])->assertRedirect('/');
        $this->post('/logout');

        $this->travel(31)->seconds();
        $this->password($user);
        $this->assertNotSame($code, $this->sms->lastCode(), 'a fresh code was sent');
        $this->post('/verify', ['code' => $code])->assertSessionHasErrors('code');
    }

    public function test_resend_waits_thirty_seconds_and_replaces_the_old_code(): void
    {
        $user = User::factory()->create();
        $this->password($user);
        $first = $this->sms->lastCode();

        $this->post('/verify/resend')->assertSessionHasErrors('code');
        $this->assertStringStartsWith('Wait ', session('errors')->first('code'));
        $this->assertCount(1, $this->sms->sent);

        $this->travel(31)->seconds();
        $this->post('/verify/resend')->assertSessionHas('status', 'A new code has been sent.');
        $this->assertCount(2, $this->sms->sent);

        if ($first !== $this->sms->lastCode()) {
            $this->post('/verify', ['code' => $first])->assertSessionHasErrors('code');
        }
        $this->post('/verify', ['code' => $this->sms->lastCode()])->assertRedirect('/');
    }

    public function test_signing_in_again_within_thirty_seconds_reuses_the_code_already_sent(): void
    {
        $user = User::factory()->create();
        $this->password($user);
        $code = $this->sms->lastCode();
        $this->post('/logout');

        $this->password($user)->assertRedirect('/verify');
        $this->assertCount(1, $this->sms->sent);
        $this->post('/verify', ['code' => $code])->assertRedirect('/');
    }

    public function test_a_user_deactivated_while_signed_in_is_signed_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
        $this->get('/')->assertOk();

        $user->update(['active' => false]);

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_sign_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true])
            ->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }
}
