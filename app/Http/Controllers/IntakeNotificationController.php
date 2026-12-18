<?php

namespace App\Http\Controllers;

use App\Jobs\SendOwnerServiceRequestNotificationJob;
use App\Jobs\SendTenantServiceRequestNotificationJob;
use App\Jobs\SendTenantWorkOrderIntakeEmailJob;
use App\Models\WorkOrder;
use App\Services\WorkOrderLeaseService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The WOC's manual "send intake notification" button on the tenant and owner
 * conversation tabs.
 *
 * The intake messages fire once, at import. A work order that was muted then —
 * most often a PropertyWare website request imported before its lease was
 * attached (see WorkOrderLeaseService) — recovers by itself only when the lease
 * finally arrives, which for a work order that never gets a vendor may be never.
 * This lets a human send the message that was owed.
 *
 * Bypassing the mute is the point of the button, so the reason is returned
 * first and the caller confirms before sending (?confirm=1). The same
 * confirmation stands in front of a notice that already went out, so a second
 * press cannot text the same message twice without someone meaning to
 * (WO#45069: the owner was sent the pair at 8:09 AM and again at 8:11).
 */
class IntakeNotificationController extends Controller
{
    /**
     * @var list<string>
     */
    private const AUDIENCES = ['tenant', 'owner'];

    /**
     * The office's clock, for the "already sent at ..." wording: the stamps
     * are stored in UTC.
     */
    private const DISPLAY_TIMEZONE = 'America/Chicago';

    public function store(Request $request, WorkOrder $workOrder, string $audience, WorkOrderLeaseService $leaseService): JsonResponse
    {
        if (! in_array($audience, self::AUDIENCES, true)) {
            return response()->json(['error' => 'Unknown audience.'], 422);
        }

        if ($workOrder->isCrystalCreek()) {
            return response()->json([
                'error' => 'This is a Crystal Creek work order: there is no tenant or owner to notify.',
            ], 422);
        }

        if ($workOrder->automationPausedFor($audience)) {
            return response()->json([
                'error' => ucfirst($audience).' automation is paused on this work order. Turn it back on to send.',
            ], 422);
        }

        // An HOA violation has its own tenant messages; the generic "we have
        // received your service request" would be wrong (see the senders).
        if ($workOrder->isHoaViolation()) {
            return response()->json([
                'error' => 'This is an HOA violation. It sends its own tenant messages instead of an intake confirmation.',
            ], 422);
        }

        $blockedReason = $this->blockedReason($workOrder, $leaseService);
        $sentAt = $this->sentAt($workOrder, $audience);

        // Already sent once: say when, so a second press is a decision rather
        // than an accident. Asked ahead of the mute below because a repeat is
        // the more surprising of the two; one confirmation answers both.
        if ($sentAt !== null && ! $request->boolean('confirm')) {
            return response()->json([
                'needs_confirmation' => true,
                'reason' => 'already_sent',
                'message' => 'The '.$audience.' intake notice was already sent '.$this->describeWhen($sentAt).'. Send it again?',
            ]);
        }

        // Tell the caller why automation stayed silent and let a human decide.
        if ($blockedReason !== null && ! $request->boolean('confirm')) {
            return response()->json([
                'needs_confirmation' => true,
                'reason' => $blockedReason['reason'],
                'message' => $blockedReason['message'],
            ]);
        }

        // Past the gate the senders would apply themselves, so they are told to
        // send anyway; without this the button would queue a job that silently
        // does nothing.
        $force = $blockedReason !== null;

        $this->clearStamp($workOrder, $audience);

        if ($audience === 'tenant') {
            SendTenantServiceRequestNotificationJob::dispatch($workOrder->id, $force);
            SendTenantWorkOrderIntakeEmailJob::dispatch($workOrder->id, $force);
        } else {
            SendOwnerServiceRequestNotificationJob::dispatch($workOrder->id, $force);
        }

        return response()->json([
            'queued' => true,
            'audience' => $audience,
            'forced' => $force,
        ]);
    }

    /**
     * Why the automated intake message would stay silent, or null when nothing
     * is blocking it. Only the mutable reasons are reported: a genuinely vacant
     * or refresh-cleaning work order is muted on purpose and is refused above.
     *
     * @return array{reason: string, message: string}|null
     */
    private function blockedReason(WorkOrder $workOrder, WorkOrderLeaseService $leaseService): ?array
    {
        if ($leaseService->isMutedByMissingLease($workOrder)) {
            return [
                'reason' => 'no_lease_on_file',
                'message' => 'This work order came from PropertyWare without a lease attached, so the automatic intake message was muted. Send it anyway?',
            ];
        }

        if ($workOrder->skipsAutomatedMessages()) {
            return [
                'reason' => 'skips_automated_messages',
                'message' => 'This work order is marked vacant, turnover, re-key or refresh cleaning, so intake messages are muted on purpose. Send it anyway?',
            ];
        }

        return null;
    }

    /**
     * When this audience's intake notice last went out, or null when it never
     * has. Read from the senders' one-shot stamps.
     */
    private function sentAt(WorkOrder $workOrder, string $audience): ?Carbon
    {
        $stamp = $workOrder->getAttribute($this->stampColumn($audience));

        return $stamp === null ? null : Carbon::parse($stamp);
    }

    /**
     * "today at 8:09 AM", or "on Dec 17 at 2:40 PM" for an earlier day.
     */
    private function describeWhen(Carbon $sentAt): string
    {
        $local = $sentAt->copy()->timezone(self::DISPLAY_TIMEZONE);

        return $local->isSameDay(now(self::DISPLAY_TIMEZONE))
            ? 'today at '.$local->format('g:i A')
            : 'on '.$local->format('M j').' at '.$local->format('g:i A');
    }

    private function stampColumn(string $audience): string
    {
        return $audience === 'tenant'
            ? 'tenant_service_request_notified_at'
            : 'owner_service_request_notified_at';
    }

    /**
     * Re-arm the one-shot claim so the sender runs again. The senders keep
     * their own gates, so this can never double-send on its own.
     */
    private function clearStamp(WorkOrder $workOrder, string $audience): void
    {
        DB::table('work_orders')
            ->where('id', $workOrder->id)
            ->update([$this->stampColumn($audience) => null]);
    }
}
