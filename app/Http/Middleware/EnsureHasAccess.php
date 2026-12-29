<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\WorkOrder;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The floor under every signed-in page: an account with no role opens nothing,
 * and a vendor, tenant or owner only opens records of work orders they can see.
 * Controllers may still ask for more. "access:staff" lets in staff only,
 * and "access:vendor" staff and vendors.
 */
class EnsureHasAccess
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $only = null): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->roles->isNotEmpty(), 403);

        if ($user->isStaff()) {
            return $next($request);
        }

        abort_if($only === 'staff' || ($only === 'vendor' && ! $user->hasRole('vendor')), 403);

        $workOrderIds = $this->workOrderIds($request, $user->vendor?->id);

        abort_if(
            $workOrderIds !== []
                && WorkOrder::query()->scoped()->whereKey($workOrderIds)->count() !== count($workOrderIds),
            404,
        );

        return $next($request);
    }

    /**
     * The work orders this request is about, from the records in its address
     * and the work order a form names.
     *
     * @return array<int, int>
     */
    private function workOrderIds(Request $request, ?int $vendorId): array
    {
        return collect($request->route()?->parameters() ?? [])
            ->filter(fn (mixed $value): bool => $value instanceof Model)
            // A vendor keeps their own invoices and visits after leaving a work order.
            ->reject(fn (Model $model): bool => $vendorId !== null && $model->getAttribute('vendor_id') === $vendorId)
            ->map(fn (Model $model): mixed => $model instanceof WorkOrder ? $model->getKey() : $model->getAttribute('work_order_id'))
            ->push($request->input('work_order_id'))
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
