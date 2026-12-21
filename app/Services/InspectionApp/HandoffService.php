<?php

namespace App\Services\InspectionApp;

use App\Jobs\PushWorkOrderToInspectionApp;
use App\Jobs\ReadOwnerApprovalForHandoff;
use App\Models\AiInsight;
use App\Models\InspectionAppHandoff;
use App\Models\WorkOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The mailroom between this app and the technicians' inspection app.
 *
 * consider() is called at every place a vendor lands on a work order. When
 * the vendor is one of ours (HandoffRule) it writes the outbox row and
 * dispatches the push in the same moment: no batch, no timer. push() is
 * what the queued job runs: build the envelope, send it, record the answer.
 * sweep() runs every few minutes as the safety net only: rows that never got
 * through, and work orders that changed since the app last saw them.
 *
 * Switched on by INSPECTION_APP_HANDOFF_ENABLED together with the app's URL
 * and key; off, none of this reads or writes anything.
 */
class HandoffService
{
    /**
     * A pending row the sweep re-queues only when its job can be presumed
     * lost: never attempted for this long after it was written, or last
     * attempted this long ago (the job's own retries span about an hour).
     */
    private const PRESUMED_LOST_MINUTES = 120;

    private const NEVER_RAN_MINUTES = 2;

    /** What a skip that told the app nothing wrote; the refresh finds sent rows left with it. */
    private const SKIPPED_UNTOLD = 'None of our vendors is on the work order any more.';

    public function __construct(
        private HandoffRule $rule,
        private ApprovalGate $gate,
        private OwnerApprovalReader $reader,
        private HandoffPayload $payload,
        private InspectionAppClient $client,
        private MessagesSummarizer $summarizer,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('services.inspection_app.handoff') && $this->client->enabled();
    }

    /**
     * A vendor just landed on the work order: hand it off now if it is ours.
     * Returns the outbox row, or null when nothing was done (switched off,
     * not our vendor, or a closed work order the app has never seen).
     */
    public function consider(int $workOrderId, string $reason): ?InspectionAppHandoff
    {
        if (! $this->enabled()) {
            return null;
        }

        $workOrder = WorkOrder::withoutGlobalScopes()->with('vendors')->find($workOrderId);

        if (! $workOrder) {
            return null;
        }

        if (! $this->rule->qualifies($workOrder)) {
            return $this->withdraw($workOrder, $reason);
        }

        $row = InspectionAppHandoff::query()->where('work_order_id', $workOrder->id)->first();

        if (! $row && ! $this->rule->isOpen($workOrder)) {
            return null;
        }

        if (! $row && $this->startedBeforeGoLive($workOrder)) {
            return null;
        }

        // A work order the app has already been told about is updated, never
        // pulled back through the filter: a later change goes as an update.
        if ($row && $row->status !== InspectionAppHandoff::STATUS_HELD) {
            $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING, 'reason' => $reason])->save();
            PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();

            return $row;
        }

        $row ??= InspectionAppHandoff::query()->create([
            'work_order_id' => $workOrder->id,
            'status' => InspectionAppHandoff::STATUS_HELD,
            'reason' => $reason,
        ]);
        $row->forceFill(['reason' => $reason])->save();

        $this->release($row, $this->gate->decide($workOrder));

        return $row->refresh();
    }

    /**
     * None of our crews is on the work order any more. When the app has it,
     * queue the one send that tells it so (the office, 2026-12-21, with work
     * order 44843 given to an outside vendor and still in the app's AI
     * suggestions). A work order the app never had, or was already told
     * about, is nothing to send.
     */
    private function withdraw(WorkOrder $workOrder, string $reason): ?InspectionAppHandoff
    {
        $row = InspectionAppHandoff::query()
            ->where('work_order_id', $workOrder->id)
            ->where('status', InspectionAppHandoff::STATUS_SENT)
            ->first();

        if (! $row) {
            return null;
        }

        $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING, 'reason' => $reason])->save();
        PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();

        return $row;
    }

    /**
     * Apply a decision to a row: queue it under its rule, or hold it with
     * the reason and, when the owner's messages could still let it go, ask
     * the AI to read them now. The one place a row moves from held to pending.
     */
    public function release(InspectionAppHandoff $row, ApprovalDecision $decision): void
    {
        $this->releaseWithoutReading($row, $decision);

        if (! $decision->send && $decision->needsReading) {
            ReadOwnerApprovalForHandoff::dispatch($row->id)->afterCommit();
        }
    }

    /**
     * Read one held row's owner messages and let it go if the reading is a
     * confident approval. Runs from the queued job and from the sweep.
     * Returns whether the AI was actually asked.
     */
    public function readAndRelease(int $handoffId): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $asked = false;
        $this->lockRow($handoffId, function (InspectionAppHandoff $row) use (&$asked): void {
            $asked = $this->decideHeldRow($row, true, false);
        });

        return $asked;
    }

    /**
     * One held row, decided again: a rule that needs no reading goes first,
     * so an approval entered in PropertyWare never costs an AI call; only a
     * row still held, whose text changed, is read, and only when allowed.
     * Returns whether the AI was asked.
     */
    private function decideHeldRow(InspectionAppHandoff $row, bool $mayRead, bool $dryRun): bool
    {
        $workOrder = WorkOrder::withoutGlobalScopes()->with('vendors')->find($row->work_order_id);

        if (! $workOrder || ! $this->rule->qualifies($workOrder) || ! $this->rule->isOpen($workOrder)) {
            if (! $dryRun) {
                InspectionAppHandoff::query()->whereKey($row->id)->where('status', InspectionAppHandoff::STATUS_HELD)
                    ->update(['status' => InspectionAppHandoff::STATUS_SKIPPED, 'last_error' => 'No longer ours, or closed before it was ever sent.']);
            }

            return false;
        }

        $reading = $this->reader->enabled() ? $this->reader->latestFor($workOrder) : null;
        $decision = $this->gate->decide($workOrder, $reading);
        $asked = false;

        if (! $decision->send && $decision->needsReading && $mayRead) {
            $asked = true;

            if (! $dryRun) {
                $reading = $this->reader->read($workOrder) ?? $reading;
                $decision = $this->gate->decide($workOrder, $reading);
            }
        }

        if (! $dryRun) {
            $this->releaseWithoutReading($row, $decision, $reading);
        }

        return $asked;
    }

    /**
     * Run the callback with this row locked and freshly loaded, so the queued
     * reading and the sweep never work the same row at once. A row somebody
     * else holds is left for them; a row no longer held is left alone.
     */
    private function lockRow(int $handoffId, callable $callback): void
    {
        $lock = Cache::lock("inspection-app-handoff:row:{$handoffId}", 120);

        if (! $lock->get()) {
            return;
        }

        try {
            $row = InspectionAppHandoff::query()->find($handoffId);

            if ($row && $row->status === InspectionAppHandoff::STATUS_HELD) {
                $callback($row);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The one write that moves a row. Conditional on the row still being
     * held, so a stale model in one process can never push a row another
     * process has already sent, or send it twice. The reading is attached
     * only when it is what let the row go, or while the row stays held and
     * the page should show it.
     */
    private function releaseWithoutReading(InspectionAppHandoff $row, ApprovalDecision $decision, ?AiInsight $reading = null): void
    {
        $stillHeld = InspectionAppHandoff::query()->whereKey($row->id)->where('status', InspectionAppHandoff::STATUS_HELD);

        if ($decision->send) {
            $moved = $stillHeld->update([
                'status' => InspectionAppHandoff::STATUS_PENDING,
                'rule' => $decision->rule,
                'held_reason' => null,
                'ai_insight_id' => $decision->rule === InspectionAppHandoff::RULE_OWNER_APPROVED_IN_MESSAGES ? $reading?->id : null,
            ]);

            if ($moved === 1) {
                PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();
            }

            return;
        }

        $stillHeld->update([
            'rule' => null,
            'held_reason' => $decision->heldReason,
            'ai_insight_id' => $reading?->id,
        ]);
    }

    /**
     * Go-live without a backfill: a work order created before
     * handoff_since is never handed off for the first time.
     */
    public function startedBeforeGoLive(WorkOrder $workOrder): bool
    {
        $since = trim((string) config('services.inspection_app.handoff_since', ''));

        if ($since === '') {
            return false;
        }

        $created = $workOrder->created_date ?? $workOrder->created_at;

        if ($created === null) {
            return false;
        }

        return Carbon::parse((string) $created)->lt(Carbon::parse($since)->startOfDay());
    }

    /**
     * Send one outbox row now. A refusal the app will not change its mind
     * about (4xx) marks the row failed and returns; an outage or a 5xx
     * leaves it pending and throws, so the queue retries with backoff.
     */
    public function push(int $handoffId): void
    {
        $row = InspectionAppHandoff::query()->find($handoffId);

        if (! $row) {
            return;
        }

        if ($row->status === InspectionAppHandoff::STATUS_HELD) {
            return;
        }

        if (! $this->enabled()) {
            Log::info('Inspection app hand-off is off; the work order stays queued.', ['work_order_id' => $row->work_order_id]);

            return;
        }

        $workOrder = WorkOrder::withoutGlobalScopes()
            ->with(['vendors', 'building', 'tenants', 'outsideCustomer', 'service_status'])
            ->find($row->work_order_id);

        if (! $workOrder) {
            $row->forceFill(['status' => InspectionAppHandoff::STATUS_SKIPPED, 'last_error' => 'The work order no longer exists.'])->save();

            return;
        }

        // Ours no longer. The app is told once when it has the work order, so
        // the visit it made comes off the crews' queue; one it never had is
        // only skipped.
        $withdrawn = ! $this->rule->qualifies($workOrder);

        if ($withdrawn && $row->sent_at === null) {
            $row->forceFill(['status' => InspectionAppHandoff::STATUS_SKIPPED, 'last_error' => self::SKIPPED_UNTOLD])->save();

            return;
        }

        // Written before the payload is built, so it rides on this send. A
        // failed call keeps the last summary, or none. Nothing is read for
        // work that is not ours.
        if (! $withdrawn) {
            $this->summarizer->refresh($workOrder);
        }

        $payload = $this->outgoing($workOrder, $row);
        $row->forceFill(['attempts' => $row->attempts + 1, 'last_attempt_at' => now()])->save();
        $requestId = sprintf('txm-wo-%s-%d', $workOrder->work_order_no ?? $workOrder->id, $row->attempts);

        try {
            $answer = $this->client->sendWorkOrder($payload, $requestId);
        } catch (InspectionAppRefusedException $exception) {
            $row->forceFill([
                'status' => $exception->retryable() ? InspectionAppHandoff::STATUS_PENDING : InspectionAppHandoff::STATUS_FAILED,
                'last_error' => $exception->getMessage(),
            ])->save();

            Log::warning('Inspection app hand-off refused.', [
                'work_order_id' => $workOrder->id,
                'work_order_no' => $workOrder->work_order_no,
                'status' => $exception->status,
                'code' => $exception->errorCode,
                'request_id' => $exception->requestId,
                'retry' => $exception->retryable(),
            ]);

            if ($exception->retryable()) {
                throw $exception;
            }

            return;
        } catch (ConnectionException $exception) {
            $row->forceFill([
                'status' => InspectionAppHandoff::STATUS_PENDING,
                'last_error' => 'Could not reach the inspection app: '.$exception->getMessage(),
            ])->save();

            throw $exception;
        }

        $row->forceFill([
            'status' => $withdrawn ? InspectionAppHandoff::STATUS_SKIPPED : InspectionAppHandoff::STATUS_SENT,
            'sent_at' => now(),
            'payload_hash' => $this->payload->hash($payload),
            'external_id' => $this->externalId($answer) ?? $row->external_id,
            'last_error' => $withdrawn ? 'None of our vendors is on the work order any more; the inspection app was told.' : null,
        ])->save();
    }

    /**
     * The envelope as it would go now. `withdrawn` is added only when none
     * of our crews is on the work order, so every other envelope, and its
     * fingerprint, reads as it did before the flag existed.
     *
     * @return array<string, mixed>
     */
    private function outgoing(WorkOrder $workOrder, InspectionAppHandoff $row): array
    {
        $payload = $this->payload->build($workOrder, $row);

        return $this->rule->qualifies($workOrder) ? $payload : $payload + ['withdrawn' => true];
    }

    /**
     * Every open work order the app has, compared with what it was last
     * sent, and queued when it differs (the office, 2026-12-21: "a scheduler
     * that checks every 30 minutes ... for all updates in work order from
     * maintenance db, except for closed ones"). The sweep above only looks at
     * work orders whose own row was written since the last send; a vendor,
     * a note or a service status changed some other way moves no
     * updated_at, and this is what finds it.
     *
     * Reads this app's own tables only: building an envelope to compare
     * calls no AI and sends nothing. What differs goes through push() like
     * any other send. Closed work orders are left out; the sweep sends a
     * closing, which always writes the work order's row.
     *
     * @return array{compared: int, queued: int, unchanged: int, told: int}
     */
    public function refresh(bool $dryRun = false): array
    {
        $closed = collect(WorkOrder::CLOSED_STATUSES)->map(fn (string $status): string => Str::lower($status))->all();
        $compared = 0;
        $queued = 0;

        InspectionAppHandoff::query()
            ->where('status', InspectionAppHandoff::STATUS_SENT)
            ->whereIn('work_order_id', WorkOrder::withoutGlobalScopes()
                ->select('id')
                ->where(fn ($open) => $open->whereNull('status')->orWhereRaw('LOWER(TRIM(status)) NOT IN ('.implode(',', array_fill(0, count($closed), '?')).')', $closed)))
            ->chunkById(100, function ($rows) use (&$compared, &$queued, $dryRun): void {
                $workOrders = WorkOrder::withoutGlobalScopes()
                    ->with(['vendors', 'building', 'tenants', 'outsideCustomer', 'service_status'])
                    ->whereIn('id', $rows->pluck('work_order_id'))
                    ->get()
                    ->keyBy('id');

                foreach ($rows as $row) {
                    $workOrder = $workOrders->get($row->work_order_id);

                    if (! $workOrder) {
                        continue;
                    }

                    $compared++;

                    if ($row->payload_hash !== null && $this->payload->hash($this->outgoing($workOrder, $row)) === $row->payload_hash) {
                        continue;
                    }

                    $queued++;

                    if (! $dryRun) {
                        $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING, 'reason' => 'refresh'])->save();
                        PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();
                    }
                }
            });

        /**
         * Skipped in silence, before a skip told the app: the work order had
         * been sent, our crew came off it, and the row was only marked. The
         * app still has its visit (work order 44843, still in the AI
         * suggestions after the refresh went live, 2026-12-21). Queued once,
         * open or closed since; push() tells the app and writes words this no
         * longer matches. A row never sent has nothing to take back.
         */
        $told = InspectionAppHandoff::query()
            ->where('status', InspectionAppHandoff::STATUS_SKIPPED)
            ->whereNotNull('sent_at')
            ->where('last_error', self::SKIPPED_UNTOLD)
            ->orderBy('id')
            ->get();

        if (! $dryRun) {
            foreach ($told as $row) {
                $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING, 'reason' => 'refresh'])->save();
                PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();
            }
        }

        return ['compared' => $compared, 'queued' => $queued, 'unchanged' => $compared - $queued, 'told' => $told->count()];
    }

    /**
     * The safety net: queue every row that never got through and every sent
     * or refused row whose work order changed since. Returns what it found.
     *
     * @return array{checked: int, queued: int, unchanged: int}
     */
    public function sweep(bool $dryRun = false): array
    {
        $lostBefore = now()->subMinutes(self::PRESUMED_LOST_MINUTES);
        $neverRanBefore = now()->subMinutes(self::NEVER_RAN_MINUTES);

        $rows = InspectionAppHandoff::query()
            ->join('work_orders', 'work_orders.id', '=', 'inspection_app_handoffs.work_order_id')
            ->where(function ($query) use ($lostBefore, $neverRanBefore) {
                $query->where(function ($pending) use ($lostBefore, $neverRanBefore) {
                    $pending->where('inspection_app_handoffs.status', InspectionAppHandoff::STATUS_PENDING)
                        ->where(function ($when) use ($lostBefore, $neverRanBefore) {
                            $when->where(fn ($never) => $never->whereNull('inspection_app_handoffs.last_attempt_at')->where('inspection_app_handoffs.created_at', '<=', $neverRanBefore))
                                ->orWhere('inspection_app_handoffs.last_attempt_at', '<=', $lostBefore);
                        });
                })->orWhere(function ($changed) {
                    $changed->whereIn('inspection_app_handoffs.status', [InspectionAppHandoff::STATUS_SENT, InspectionAppHandoff::STATUS_FAILED])
                        ->whereRaw('work_orders.updated_at > COALESCE(inspection_app_handoffs.last_attempt_at, inspection_app_handoffs.sent_at, inspection_app_handoffs.created_at)');
                });
            })
            ->select('inspection_app_handoffs.*')
            ->orderBy('inspection_app_handoffs.id')
            ->get();

        $queued = 0;
        $unchanged = 0;

        foreach ($rows as $row) {
            if ($row->status === InspectionAppHandoff::STATUS_SENT && $row->payload_hash !== null) {
                $workOrder = WorkOrder::withoutGlobalScopes()->find($row->work_order_id);

                if ($workOrder && $this->payload->hash($this->outgoing($workOrder, $row)) === $row->payload_hash) {
                    if (! $dryRun) {
                        $row->forceFill(['last_attempt_at' => now()])->save();
                    }
                    $unchanged++;

                    continue;
                }
            }

            $queued++;

            if ($dryRun) {
                continue;
            }

            $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING])->save();
            PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();
        }

        $held = $this->sweepHeld($dryRun);

        return ['checked' => $rows->count(), 'queued' => $queued + $this->sweepMessages($dryRun), 'unchanged' => $unchanged] + $held;
    }

    /**
     * Sent work orders with a text or email newer than their last send: sent
     * again, so the inspection app's messages summary is written over (the
     * office, 2026-11-21). A message does not touch work_orders.updated_at,
     * so the changed-work-order sweep above never sees one.
     */
    private function sweepMessages(bool $dryRun): int
    {
        if (! $this->summarizer->enabled()) {
            return 0;
        }

        $newer = fn (string $table) => fn ($query) => $query->selectRaw('1')
            ->from($table)
            ->whereColumn("{$table}.work_order_id", 'inspection_app_handoffs.work_order_id')
            ->whereColumn("{$table}.created_at", '>', 'inspection_app_handoffs.sent_at');

        $rows = InspectionAppHandoff::query()
            ->where('status', InspectionAppHandoff::STATUS_SENT)
            ->whereNotNull('sent_at')
            ->where(fn ($query) => $query
                ->whereExists($newer('work_order_conversations'))
                ->orWhereExists($newer('owner_email_notifications'))
                ->orWhereExists($newer('tenant_email_notifications')))
            ->orderBy('id')
            ->get();

        if (! $dryRun) {
            foreach ($rows as $row) {
                $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING])->save();
                PushWorkOrderToInspectionApp::dispatch($row->id)->afterCommit();
            }
        }

        return $rows->count();
    }

    /**
     * Held rows: decide each again, since an approval may have been entered
     * in PropertyWare since. The AI reading joins here (readAndRelease).
     *
     * @return array{held: int, released: int, read: int}
     */
    private function sweepHeld(bool $dryRun): array
    {
        $rows = InspectionAppHandoff::query()
            ->where('status', InspectionAppHandoff::STATUS_HELD)
            ->orderBy('id')
            ->get();

        $cap = max(0, (int) config('services.inspection_app.handoff_ai_reads_per_sweep', 20));
        $released = 0;
        $read = 0;

        foreach ($rows as $held) {
            $this->lockRow($held->id, function (InspectionAppHandoff $row) use (&$released, &$read, $cap, $dryRun): void {
                if ($this->decideHeldRow($row, $read < $cap, $dryRun)) {
                    $read++;
                }

                if ($dryRun ? $this->gate->decide($this->workOrderFor($row))->send : $row->fresh()?->status === InspectionAppHandoff::STATUS_PENDING) {
                    $released++;
                }
            });
        }

        return ['held' => $rows->count(), 'released' => $released, 'read' => $read];
    }

    private function workOrderFor(InspectionAppHandoff $row): WorkOrder
    {
        return WorkOrder::withoutGlobalScopes()->with('vendors')->findOrFail($row->work_order_id);
    }

    /**
     * Hand one work order off right now, by number, whatever its state:
     * the manual lever. Returns the row after the attempt, or null when the
     * work order is not one of ours.
     */
    public function pushNow(int $workOrderNo): ?InspectionAppHandoff
    {
        $workOrder = WorkOrder::withoutGlobalScopes()->with('vendors')->where('work_order_no', $workOrderNo)->orderBy('id')->first();

        if (! $workOrder || ! $this->rule->qualifies($workOrder)) {
            return null;
        }

        $row = InspectionAppHandoff::query()->firstOrCreate(
            ['work_order_id' => $workOrder->id],
            ['status' => InspectionAppHandoff::STATUS_PENDING, 'reason' => 'manual', 'rule' => InspectionAppHandoff::RULE_MANUAL],
        );
        // The office's own lever: no filter, and a held row goes too.
        $row->forceFill(['status' => InspectionAppHandoff::STATUS_PENDING, 'reason' => 'manual', 'rule' => InspectionAppHandoff::RULE_MANUAL, 'held_reason' => null])->save();

        $this->push($row->id);

        return $row->fresh();
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function externalId(array $answer): ?string
    {
        foreach ([$answer['id'] ?? null, $answer['data']['id'] ?? null, $answer['inspection']['id'] ?? null, $answer['inspectionId'] ?? null] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }

            if (is_int($candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }
}
