<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin screens are for the Admin role only (docs/SPEC.md section 23.8).
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->role === Role::Admin, 403, 'Admin only.');

        return $next($request);
    }
}
