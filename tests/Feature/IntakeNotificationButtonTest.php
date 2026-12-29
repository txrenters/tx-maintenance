<?php

namespace Tests\Feature;

use App\Jobs\SendOwnerServiceRequestNotificationJob;
use App\Jobs\SendTenantServiceRequestNotificationJob;
use App\Jobs\SendTenantWorkOrderIntakeEmailJob;
use App\Models\Lease;
use App\Models\Tenants;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The WOC's manual "send intake notification" button.
 *
 * The shape under test is WO#44160: a PropertyWare website request imported
 * before its lease was attached, so hasNoLeaseOnFile() reads the occupied home
 * as vacant and the one-shot intake messages were muted with a real tenant on
 * the work order.
 */
class IntakeNotificationButtonTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(): Tenants
    {
        return Tenants::query()->create([
            'first_name' => 'Joseph',
            'last_name' => 'Baty',
            'email' => 'joseph@example.com',
            'mobile_phone' => '2818656037',
            'address' => '123 Oak Ridge Dr',
            'user_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * A request our team entered, imported without its lease: PropertyWare id
     * set, lease_id null, a tenant on the work order but no lease roster.
     * (A website request on a leased home had this shape too until it was let
     * through.)
     */
    private function mutedByMissingLease(): WorkOrder
    {
        return WorkOrder::factory()->create([
            'propertyware_id' => '8231845977',
            'lease_id' => null,
            'source' => 'Telephone',
            'status' => 'Open',
            'tenant_id' => $this->tenant()->id,
        ]);
    }

    public function test_a_muted_work_order_asks_for_confirmation_before_sending(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson([
                'needs_confirmation' => true,
                'reason' => 'no_lease_on_file',
            ]);

        Queue::assertNothingPushed();
    }

    /**
     * The regression this button exists for: confirming must actually reach the
     * tenant. Clearing the one-shot stamp alone is not enough, because the
     * sender re-checks the same mute and would return silently.
     */
    public function test_confirming_queues_the_send_with_force(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']), ['confirm' => true])
            ->assertOk()
            ->assertJson(['queued' => true, 'forced' => true]);

        Queue::assertPushed(
            SendTenantServiceRequestNotificationJob::class,
            fn (SendTenantServiceRequestNotificationJob $job): bool => $job->workOrderId === $workOrder->id && $job->force === true,
        );

        Queue::assertPushed(
            SendTenantWorkOrderIntakeEmailJob::class,
            fn (SendTenantWorkOrderIntakeEmailJob $job): bool => $job->force === true,
        );
    }

    public function test_the_one_shot_stamp_is_cleared_so_the_sender_runs_again(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();
        $workOrder->forceFill(['tenant_service_request_notified_at' => now()])->save();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']), ['confirm' => true])
            ->assertOk();

        $this->assertNull($workOrder->fresh()->tenant_service_request_notified_at);
    }

    public function test_an_unblocked_work_order_sends_without_confirmation_or_force(): void
    {
        Queue::fake();

        $workOrder = WorkOrder::factory()->create([
            'propertyware_id' => '8231845977',
            'lease_id' => '99001',
            'source' => 'Website',
            'status' => 'Open',
            'tenant_id' => $this->tenant()->id,
        ]);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson(['queued' => true, 'forced' => false]);

        Queue::assertPushed(
            SendTenantServiceRequestNotificationJob::class,
            fn (SendTenantServiceRequestNotificationJob $job): bool => $job->force === false,
        );
    }

    /**
     * A website request on a home the lease table shows as occupied no longer
     * waits for its lease, so the button has nothing to warn about and
     * nothing to force past.
     */
    public function test_a_website_request_on_a_leased_home_sends_without_confirmation_or_force(): void
    {
        Queue::fake();

        Lease::query()->create(['building_id' => 355958795, 'status' => 'Active', 'tenant_name' => 'Dana Tenant']);
        $workOrder = WorkOrder::factory()->create([
            'propertyware_id' => '8231845977',
            'lease_id' => null,
            'source' => 'Website',
            'building_id' => 355958795,
            'status' => 'Open',
            'tenant_id' => $this->tenant()->id,
        ]);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson(['queued' => true, 'forced' => false]);

        Queue::assertPushed(
            SendTenantServiceRequestNotificationJob::class,
            fn (SendTenantServiceRequestNotificationJob $job): bool => $job->force === false,
        );
    }

    public function test_a_website_request_on_a_home_with_no_active_lease_still_asks_first(): void
    {
        Queue::fake();

        $workOrder = WorkOrder::factory()->create([
            'propertyware_id' => '8231845978',
            'lease_id' => null,
            'source' => 'Website',
            'building_id' => 355958001,
            'status' => 'Open',
            'tenant_id' => $this->tenant()->id,
        ]);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson(['needs_confirmation' => true, 'reason' => 'no_lease_on_file']);

        Queue::assertNothingPushed();
    }

    public function test_the_owner_button_queues_only_the_owner_send(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'owner']), ['confirm' => true])
            ->assertOk()
            ->assertJson(['queued' => true, 'audience' => 'owner']);

        Queue::assertPushed(SendOwnerServiceRequestNotificationJob::class);
        Queue::assertNotPushed(SendTenantServiceRequestNotificationJob::class);
    }

    public function test_paused_automation_refuses_the_send(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();
        $workOrder->setAutomationPaused('tenant', true);
        $workOrder->save();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']), ['confirm' => true])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_an_unknown_audience_is_rejected(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'vendor']), ['confirm' => true])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    /**
     * A work order with its lease on file, so nothing mutes it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function unblocked(array $attributes = []): WorkOrder
    {
        return WorkOrder::factory()->create(array_merge([
            'propertyware_id' => '8231845977',
            'lease_id' => '99001',
            'source' => 'Website',
            'status' => 'Open',
            'tenant_id' => $this->tenant()->id,
        ], $attributes));
    }

    /**
     * WO#45069: the owner notice was sent at 8:09 AM, the button was pressed
     * again at 8:11, and the owner got the same two texts twice because the
     * button re-sent without a word.
     */
    public function test_a_notice_that_already_went_out_asks_before_sending_again(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-18 14:11:54');

        $workOrder = $this->unblocked(['owner_service_request_notified_at' => '2026-12-18 14:09:39']);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'owner']))
            ->assertOk()
            ->assertJson([
                'needs_confirmation' => true,
                'reason' => 'already_sent',
                'message' => 'The owner intake notice was already sent today at 8:09 AM. Send it again?',
            ]);

        Queue::assertNothingPushed();
        $this->assertNotNull($workOrder->fresh()->owner_service_request_notified_at);
    }

    public function test_confirming_sends_an_already_sent_notice_again(): void
    {
        Queue::fake();

        $workOrder = $this->unblocked(['owner_service_request_notified_at' => now()->subMinutes(2)]);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'owner']), ['confirm' => true])
            ->assertOk()
            ->assertJson(['queued' => true, 'forced' => false]);

        Queue::assertPushed(SendOwnerServiceRequestNotificationJob::class);
        $this->assertNull($workOrder->fresh()->owner_service_request_notified_at);
    }

    public function test_the_already_sent_warning_names_the_day_when_it_was_not_today(): void
    {
        Queue::fake();
        // 9:00 AM in Houston on the 18th; the notice went out at 2:40 PM on the 17th.
        $this->travelTo('2026-12-18 15:00:00');

        $workOrder = $this->unblocked(['tenant_service_request_notified_at' => '2026-12-17 20:40:42']);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson([
                'reason' => 'already_sent',
                'message' => 'The tenant intake notice was already sent on Dec 17 at 2:40 PM. Send it again?',
            ]);

        Queue::assertNothingPushed();
    }

    public function test_one_audience_already_notified_does_not_hold_up_the_other(): void
    {
        Queue::fake();

        $workOrder = $this->unblocked(['owner_service_request_notified_at' => now()->subMinutes(2)]);

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson(['queued' => true, 'audience' => 'tenant']);

        Queue::assertPushed(SendTenantServiceRequestNotificationJob::class);
    }

    /**
     * Muted and already sent by hand once: the repeat is the thing to warn
     * about, and confirming still has to force past the mute.
     */
    public function test_a_muted_work_order_already_sent_by_hand_warns_about_the_repeat(): void
    {
        Queue::fake();

        $workOrder = $this->mutedByMissingLease();
        $workOrder->forceFill(['tenant_service_request_notified_at' => now()->subMinutes(2)])->save();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']))
            ->assertOk()
            ->assertJson(['needs_confirmation' => true, 'reason' => 'already_sent']);

        Queue::assertNothingPushed();

        $this->actingAs(User::factory()->staff()->create())
            ->post(route('work_orders.notify_intake', [$workOrder, 'tenant']), ['confirm' => true])
            ->assertOk()
            ->assertJson(['queued' => true, 'forced' => true]);
    }
}
