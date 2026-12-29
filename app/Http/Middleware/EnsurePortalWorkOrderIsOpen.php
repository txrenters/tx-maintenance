<?php

namespace App\Http\Middleware;

use App\Models\WorkOrder;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsurePortalWorkOrderIsOpen
{
    /**
     * A tenant, owner or vendor link stops working once its work order is
     * closed or canceled, so an old text message is not a standing key to
     * someone's details. The page says so without naming anyone or anything.
     * The link works again if the work order is reopened.
     *
     * Runs after the middleware that resolves the link to its work order.
     */
    public function handle(Request $request, Closure $next, string $audience): Response
    {
        /** @var WorkOrder $workOrder */
        $workOrder = $request->attributes->get('portal_work_order');

        if (! $workOrder->isClosedOrCanceled()) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'This request is closed.'], 410);
        }

        // A form sent from a page left open since before the close: take them
        // to the closed page instead of failing silently.
        if (! $request->isMethodSafe()) {
            return redirect()->route("{$audience}.portal.show", $request->route('token'), 303);
        }

        return Inertia::render('PortalClosed')
            ->toResponse($request)
            ->setStatusCode(410);
    }
}
