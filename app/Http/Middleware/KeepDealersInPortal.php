<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A dealer reaches only the dealer portal (docs/SPEC.md sections 3.2, 12). Every other screen
 * of the CRM is refused, not merely shown empty: dealers never see Healthware's leads,
 * accounts, opportunities, quotations, targets or anything else. Home takes them to the portal.
 */
class KeepDealersInPortal
{
    /** Route names a dealer may use; a trailing dot allows the whole module. */
    private const ALLOWED = [
        'dealer-home.', 'price-list.', 'dealer-pos.', 'dealer-leads.', 'secondary-sales.', 'service-requests.', 'coming-soon', 'notifications.open', 'my-notifications.',
        'dealer-orders.index', 'dealer-orders.show', 'dealer-orders.po-file', 'dealer-orders.items',
        'dealer-orders.create', 'dealer-orders.store', 'dealer-orders.edit', 'dealer-orders.update',
        'dealer-orders.po', 'dealer-orders.po-file-end-user', 'dealer-orders.po-create', 'dealer-orders.po-store',
        'dealer-orders.link', 'dealer-orders.unlink',
        'serials.index', 'serials.allocate', 'serials.unallocate', 'serials.report',
        // the Library shows a dealer only what LibraryAccess allows them
        'library.index', 'library.show', 'library.file', 'library.pin', 'library.unpin',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== Role::Dealer) {
            return $next($request);
        }
        $name = (string) $request->route()?->getName();
        if ($name === 'home.index') {
            return redirect()->route('dealer-home.index');
        }
        foreach (self::ALLOWED as $allowed) {
            if ($name === $allowed || (str_ends_with($allowed, '.') && str_starts_with($name, $allowed))) {
                return $next($request);
            }
        }
        abort(403, 'This is not part of the dealer portal.');
    }
}
