<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The CRM Admin may not create or change sales records: leads, accounts,
 * opportunities, quotations, approval decisions, demos, activities, orders
 * (docs/SPEC.md section 3.4). Runs before validation, so Admin gets 403 even
 * for an empty or invalid request.
 *
 * Every sales write route uses it: Route::post(...)->middleware('sales.write').
 */
class RejectAdminOnSalesWrite
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = $request->user()?->role;

        abort_if($role === null || ! $role->maySell(), 403, 'Admin cannot change sales records.');

        return $next($request);
    }
}
