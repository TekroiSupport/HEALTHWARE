<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The guard every sales write route uses (docs/SPEC.md section 3.4).
 */
class AdminWriteGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A stand-in sales write route that validates its input.
        Route::middleware(['web', 'auth', 'two-factor', 'sales.write'])
            ->post('/_test/sales-write', function (Request $request) {
                $request->validate(['name' => 'required']);

                return response('saved');
            });
    }

    private function as(Role $role): static
    {
        $user = User::factory()->role($role)->withTwoFactor()->create();

        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_admin_gets_403_before_validation(): void
    {
        $this->as(Role::Admin)->post('/_test/sales-write', [])->assertForbidden();
        $this->as(Role::Admin)->post('/_test/sales-write', ['name' => 'x'])->assertForbidden();
    }

    public function test_sales_roles_reach_validation_and_save(): void
    {
        foreach ([Role::Exec, Role::Rm, Role::Nsm, Role::Support] as $role) {
            $this->as($role)->post('/_test/sales-write', [])->assertSessionHasErrors('name');
            $this->as($role)->post('/_test/sales-write', ['name' => 'x'])->assertOk();
        }
    }
}
