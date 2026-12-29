<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Services\DescriptionChangeAlertService;
use App\Services\InspectionApp\HandoffService;
use App\Services\PropertyWareService;
use App\Services\TaskService;
use App\Services\WorkOrderNoteSyncService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function Symfony\Component\Clock\now;

class UpdateWorkOrderStatus extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'update:work-orders-status';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Retrieve work orders from PropertyWare API and update work order details';

    protected PropertyWareService $propertyWareService;

    protected DescriptionChangeAlertService $descriptionChangeAlertService;

    public function __construct(PropertyWareService $propertyWareService, DescriptionChangeAlertService $descriptionChangeAlertService)
    {
        parent::__construct();
        $this->propertyWareService = $propertyWareService;
        $this->descriptionChangeAlertService = $descriptionChangeAlertService;
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $startedAt = microtime(true);

        $fetchStart = microtime(true);
        $work_orders = $this->propertyWareService->getWorkOrdersViaRestAPI() ?? [];
        $fetchMs = (int) round((microtime(true) - $fetchStart) * 1000);

        if (empty($work_orders)) {
            Log::warning('No work orders returned from Propertyware API.');

            return;
        }

        Log::info('Work Orders updates are running.', [
            'rest_fetch_ms' => $fetchMs,
            'work_order_count' => count($work_orders),
        ]);

        try {
            foreach (array_chunk($work_orders, 100) as $workOrderChunk) {
                foreach ($workOrderChunk as $order) {
                    $data = (array) $order;

                    $ID = $data['id'] ?? null;

                    if ($ID) {

                        $workOrder = WorkOrder::where('propertyware_id', $data['id'])->first();

                        if ($workOrder) {
                            $previousDescription = $workOrder->description;
                            $incomingDescription = $data['description'] ?? null;

                            $work_order_data = [
                                'status' => $data['status'] ?? $workOrder->status,
                                'authorized_to_enter' => $data['authorizedToEnter'] ?? $workOrder->authorized_to_enter,
                                'category' => $data['category'] ?? $workOrder->category,
                                'completed_date' => $data['completedDate'] ?? $workOrder->completed_date,
                                'cost_estimate' => $data['costEstimate'] ?? $workOrder->cost_estimate,
                                'description' => $data['description'] ?? $workOrder->description,
                                'hour_estimate' => $data['hourEstimate'] ?? $workOrder->hour_estimate,
                                'priority' => $data['priority'] ?? $workOrder->priority,
                                'required_materials' => $data['requiredMaterials'] ?? $workOrder->required_materials,
                                'source' => $data['source'] ?? $workOrder->source,
                                'specific_location' => $data['specificLocation'] ?? $workOrder->specific_location,
                                'type' => $data['type'] ?? $workOrder->type,
                                'total_cost' => $data['actualCost'] ?? $workOrder->total_cost,
                                'scheduled_end_date' => ! empty($data['scheduledEndDate']) ? Carbon::parse($data['scheduledEndDate'])->toDateString() : null,
                                'is_approved' => $data['approved'] ?? $workOrder->is_approved,
                            ];

                            $customFieldData = [];

                            if (isset($data['customFields']) && is_array($data['customFields'])) {
                                foreach ($data['customFields'] as $customField) {
                                    if ($customField['fieldName'] == 'Service Status') {

                                        $service_status_id = DB::table('service_status')
                                            ->whereLike('name', '%'.($customField['value'] ?? '').'%')
                                            ->value('id');

                                        $work_order_data['service_status_id'] = $service_status_id ?? 1;

                                    } elseif ($customField['fieldName'] == 'Zone') {
                                        $work_order_data['zone'] = $customField['value'];
                                    } elseif ($customField['fieldName'] == 'Additional work needed- Reschedule') {
                                        $work_order_data['additional_work_needed_reschedule'] = $customField['value'];
                                    } elseif ($customField['fieldName'] == 'Management Plan') {
                                        $work_order_data['management_plan'] = $customField['value'];
                                    } elseif ($customField['fieldName'] == 'closing comment') {
                                        $work_order_data['closing_comments'] = empty($workOrder->closing_comments) ? $customField['value'] : $workOrder->closing_comments;
                                    }
                                }
                            }

                            // Only the columns that really differ, or this
                            // fifteen-minute sync re-saves every work order
                            // (false vs 0 on is_approved alone did it) and the
                            // HVAC board's "moved" counter never settles.
                            $workOrder->update($workOrder->importChanges($work_order_data));

                            // Alert staff when PropertyWare changed the
                            // description of an existing work order (e.g. a
                            // tenant editing their request after intake).
                            $this->descriptionChangeAlertService->detectAndAlert(
                                $workOrder,
                                $previousDescription,
                                $incomingDescription,
                                'rest_status_sync'
                            );

                            // $this->processNotes($data, $workOrder->id);

                            if (! empty($customFieldData)) {
                                DB::table('work_order_custom_fields')->where('work_order_id', $workOrder->id)->delete();
                                DB::table('work_order_custom_fields')->insert($customFieldData);
                            }

                            if (! empty($data['assignedVendors'])) {

                                $incomingVendorIds = [];

                                foreach ($data['assignedVendors'] as $vendor) {
                                    $vendorId = DB::table('vendors')
                                        ->where('propertyware_id', $vendor['id'])
                                        ->value('id');

                                    if (! $vendorId) {
                                        $vendorId = $this->createVendor($vendor);
                                    }

                                    $incomingVendorIds[] = $vendorId;

                                    $this->recordVendorAssignment($workOrder->id, $vendorId);
                                }

                                // REMOVE vendors not in the new list
                                DB::table('work_order_vendors')
                                    ->where('work_order_id', $workOrder->id)
                                    ->whereNotIn('vendor_id', $incomingVendorIds)
                                    ->delete();

                                // PropertyWare-side status changes never generate
                                // checklist tasks; without them a vendor cannot
                                // move the status forward from their portal.
                                TaskService::backfillVendorTasks($workOrder, $incomingVendorIds);
                            }
                        }
                    }
                }
            }

            Log::info('Successfully updated Work order details! Work Order Count: '.count($work_orders), [
                'total_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'rest_fetch_ms' => $fetchMs,
            ]);
        } catch (\Throwable $th) {
            Log::error('Updating Work order failed: '.$th->getMessage());
        }

    }

    /**
     * Record that a vendor is assigned to a work order, leaving created_at
     * alone once the row exists.
     *
     * created_at is the assignment date the tenant vendor-contact follow-up
     * ages off. This sync runs every fifteen minutes, so stamping created_at
     * on update kept every assignment permanently one sync old and that
     * follow-up could never fire.
     */
    private function recordVendorAssignment(int $workOrderId, int $vendorId): void
    {
        $touched = DB::table('work_order_vendors')
            ->where('work_order_id', $workOrderId)
            ->where('vendor_id', $vendorId)
            ->update(['updated_at' => now()]);

        if ($touched === 0) {
            DB::table('work_order_vendors')->insert([
                'work_order_id' => $workOrderId,
                'vendor_id' => $vendorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Newly assigned in PropertyWare: one of our own crews means the
            // technicians' inspection app gets the work order now.
            app(HandoffService::class)->consider($workOrderId, 'status_sync');
        }
    }

    private function createVendor(array $vendorData): ?int
    {
        $address = trim(implode(' ', array_filter([
            $vendorData['address'] ?? null,
            $vendorData['address2'] ?? null,
            $vendorData['city'] ?? null,
            $vendorData['state'] ?? null,
            $vendorData['country'] ?? null,
            $vendorData['zip'] ?? null,
        ])));

        // PropertyWare sends "" for a vendor with no e-mail; the user row is
        // keyed on a per-vendor placeholder in that case (see userEmailFor).
        $pwEmail = $vendorData['email'] ?? null;
        $vendorEmail = Vendor::userEmailFor($pwEmail, $vendorData['id']);

        $usersData = [
            'email' => $vendorEmail,
            'name' => $vendorData['name'],
            'phone' => $vendorData['phone'] ?? null,
            'company' => $vendorData['companyName'] ?? null,
            'address' => $address,
            'password' => User::unknownPassword(),
        ];

        $user = $this->createOrUpdateUser($usersData, 'vendor');

        $vendorsData = [
            'propertyware_id' => $vendorData['id'],
            'name' => $vendorData['name'],
            'name_on_check' => $vendorData['name'],
            'email' => filled($pwEmail) ? $pwEmail : null,
            'user_id' => $user->id,
            'is_active' => $vendorData['active'],
        ];

        $vendor = Vendor::create($vendorsData);

        return $vendor->id;
    }

    /**
     * Refresh PropertyWare's notes on the work order; dashboard notes are
     * left alone (see WorkOrderNoteSyncService, which accepts the REST
     * shape's lowercase id). Unused today — the REST payload carries no notes.
     */
    private function processNotes(array $data, int $work_order): void
    {
        app(WorkOrderNoteSyncService::class)->syncFromPropertyWare(
            $work_order,
            is_array($data['notes'] ?? null) ? $data['notes'] : [],
        );
    }

    private function createOrUpdateUser(array $data, string $role): User
    {
        $user = User::updateOrCreate(['email' => $data['email']], $data);
        $user->assignRole($role);

        return $user;
    }
}
