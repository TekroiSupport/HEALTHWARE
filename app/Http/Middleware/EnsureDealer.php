<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dealer portal's own screens are for dealer users with a SAP dealer code (section 12).
 */
class EnsureDealer
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user?->role === Role::Dealer && $user->dealer_card_code !== null, 403, 'The dealer portal is for dealers.');

        return $next($request);
    }
}
