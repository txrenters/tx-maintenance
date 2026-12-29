<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\JobberTextMessage;
use App\Models\JobberVisit;
use App\Models\WorkOrder;
use App\Services\ConversationParticipants;
use Spatie\Activitylog\Models\Activity;

class NotificationController extends Controller
{
    public function __construct(private ConversationParticipants $participants) {}

    public function fetchNotification()
    {
        $user = auth()->user();

        // Named logs share this table but are records, not notifications: the
        // automated-messages ledger (IT Tools page) and the audit trails the
        // technician roster and template editor write — bare "created"/
        // "updated" rows that were flooding every staff bell. Only the
        // default (unnamed) log is written to be seen here.
        $query = Activity::with('subject')
            ->where(function ($q) {
                $q->whereNull('log_name')
                    ->orWhere('log_name', config('activitylog.default_log_name'));
            })
            // Invoice uploads stay in the work order's activity log but are
            // no longer bell notifications.
            ->where(function ($q) {
                $q->whereNull('event')
                    ->orWhere('event', '!=', 'invoice_uploaded');
            })
            ->latest();

        if ($user->hasAnyRole(['tenant', 'owner'])) {
            // Only their own messages; never fall back to "receiverNumber is null".
            $userNum = $user->phone;
            $userNum
                ? $query->where('properties->receiverNumber', $userNum)
                : $query->whereRaw('1 = 0');
        }

        if ($user->hasRole('vendor')) {
            // Vendors are only notified about their own WOC <-> vendor conversation
            // (conversation_type 'vendor') on work orders assigned to them. They must
            // never see tenant/owner threads or other activity on the work order.
            $workOrderIds = $user->vendor
                ? $user->vendor->workOrders()->pluck('work_orders.id')->all()
                : [];

            if (empty($workOrderIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHasMorph(
                    'subject',
                    [Conversation::class],
                    function ($q) use ($workOrderIds) {
                        $q->where('conversation_type', 'vendor')
                            ->whereIn('work_order_id', $workOrderIds);
                    }
                );
            }
        }

        $activities = $query->take(1000)->get();

        // Only staff are told who wrote in; owners, tenants and vendors never
        // see the other parties' names.
        $namesSenders = $user->hasAnyRole(['admin', 'woc', 'accounting']);

        $activities->loadMorph('subject', array_filter([
            JobberTextMessage::class => ['jobber'],
            Conversation::class => $namesSenders
                ? ['work_order.owners', 'work_order.vendors', 'work_order.requested_by', 'work_order.tenants']
                : null,
        ]));

        $result = $activities->map(function ($activity) use ($namesSenders) {
            return [
                'id' => $activity->id,
                'title' => $activity->description,
                'event' => $activity->event,
                'message' => $activity->properties['message']
                    ?? $activity->properties['filename']
                    ?? $activity->properties['jobber_error_message']
                    ?? $activity->description,
                'error_code' => $activity->properties['error_code'] ?? null,
                'error_message' => $activity->properties['error_message'] ?? null,
                'twilio_status' => $activity->properties['twilio_status'] ?? null,
                'work_order_id' => $activity->properties['work_order_id'] ?? $activity->subject?->work_order_id ?? null,
                'job_id' => $this->jobIdFor($activity),
                'subject' => $this->subjectSummary($activity->subject),
                'timestamp' => $activity->created_at->timestamp,
                'read' => $activity->properties['read'] ?? false,
                'sender' => $namesSenders ? $this->senderOf($activity) : null,
            ];
        });

        return response()->json($result);

    }

    /**
     * Who wrote the message a notification is about, as "Tenant" / "Owner"
     * and their name: matched by the number they wrote from, else the
     * thread's tenant, owner or vendor (ConversationParticipants).
     *
     * @return array{role: string, name: string}|null
     */
    private function senderOf(Activity $activity): ?array
    {
        $message = $activity->subject;

        if ($activity->event !== 'work_order_message_received' || ! $message instanceof Conversation) {
            return null;
        }

        $workOrder = $message->work_order;

        if ($workOrder && ($known = $this->participantByPhone($workOrder, $message->sender_number))) {
            return $known;
        }

        return [
            'role' => $this->participants->partyLabel($message->conversation_type),
            'name' => $this->participants->counterpartyName($message, $workOrder),
        ];
    }

    /**
     * @return array{role: string, name: string}|null
     */
    private function participantByPhone(WorkOrder $workOrder, ?string $phone): ?array
    {
        $key = $this->participants->phoneKey($phone);

        if ($key === '') {
            return null;
        }

        $candidates = collect([$workOrder->requested_by])
            ->concat($workOrder->tenants)
            ->filter()
            ->map(fn ($tenant) => ['Tenant', $tenant->mobile_phone, $tenant->first_name.' '.$tenant->last_name])
            ->concat($workOrder->owners->map(fn ($owner) => ['Owner', $owner->phone, $owner->first_name.' '.$owner->last_name]))
            ->concat($workOrder->vendors->map(fn ($vendor) => ['Vendor', $vendor->twilio_number, $vendor->name]));

        foreach ($candidates as [$role, $candidatePhone, $name]) {
            if ($this->participants->phoneKey($candidatePhone) === $key && trim((string) $name) !== '') {
                return ['role' => $role, 'name' => trim($name)];
            }
        }

        return null;
    }

    /**
     * The jobbers.id the bell's Open button routes to (jobber.jobDetails).
     *
     * A visit's own jobber_id is Jobber's encoded visit id, not a job key —
     * jobber_not_sent rows hang off the visit, so they resolve through
     * jobber_job_id instead.
     */
    private function jobIdFor(Activity $activity): int|string|null
    {
        if ($activity->subject instanceof JobberVisit) {
            return $activity->subject->jobber_job_id;
        }

        return $activity->properties['job_id'] ?? $activity->subject?->jobber_id ?? null;
    }

    /**
     * Only what the bell's buttons need to identify and reopen the thread.
     * Serializing the whole subject model shipped every message body, phone
     * number and Twilio sid in the row to the browser on each poll — the
     * fat-payload serialization pattern behind earlier production
     * out-of-memory 500s, at a thousand rows per response.
     *
     * @return array<string, mixed>|null
     */
    private function subjectSummary(?object $subject): ?array
    {
        if (! $subject) {
            return null;
        }

        $jobber = method_exists($subject, 'relationLoaded') && $subject->relationLoaded('jobber')
            ? $subject->getRelation('jobber')
            : null;

        return [
            'id' => $subject->id ?? null,
            'conversation_type' => $subject->conversation_type ?? null,
            'work_order_id' => $subject->work_order_id ?? null,
            'work_order_no' => $subject->work_order_no ?? null,
            'jobber_id' => $subject->jobber_id ?? null,
            'sender_number' => $subject->sender_number ?? null,
            'receiver_number' => $subject->receiver_number ?? null,
            'jobber' => $jobber ? ['job_status' => $jobber->job_status ?? null] : null,
        ];
    }

    /**
     * Staff may mark any bell notification; anyone else only one that their
     * own bell shows. Records kept in named logs are nobody's to mark.
     */
    private function ensureTheirs(Activity $activity): void
    {
        abort_unless(in_array($activity->log_name, [null, config('activitylog.default_log_name')], true), 404);

        $user = auth()->user();

        if ($user?->isStaff()) {
            return;
        }

        // An owner's or tenant's bell only holds messages sent to their number.
        abort_unless(
            $user?->hasRole('vendor')
                || (filled($user?->phone) && ($activity->properties['receiverNumber'] ?? null) === $user->phone),
            404,
        );

        abort_unless(
            $activity->subject_type === (new Conversation)->getMorphClass()
                && Conversation::query()
                    ->whereKey($activity->subject_id)
                    ->when($user->hasRole('vendor'), fn ($query) => $query->where('conversation_type', 'vendor'))
                    ->exists(),
            404,
        );
    }

    public function markAsRead(Activity $activity)
    {
        $this->ensureTheirs($activity);

        $props = $activity->properties ?? [];
        $props['read'] = true;

        $activity->update([
            'properties' => $props,
        ]);

        return response()->json(['message' => 'Notification marked as read']);
    }

    public function markAsUnread(Activity $activity)
    {
        $this->ensureTheirs($activity);

        $props = $activity->properties ?? [];
        $props['read'] = false;

        $activity->update([
            'properties' => $props,
        ]);

        return response()->json(['message' => 'Notification marked as unread']);
    }
}
