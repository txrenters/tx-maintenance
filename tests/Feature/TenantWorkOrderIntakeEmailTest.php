<?php

namespace Tests\Feature;

use App\Models\Building;
use App\Models\Lease;
use App\Models\Tenants;
use App\Models\TenantUploadToken;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\MicrosoftGraphMailService;
use App\Services\TenantWorkOrderEmailSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class TenantWorkOrderIntakeEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.work_order.tenant_intake_email' => false]);
    }

    /**
     * Swap the Graph mailer for a spy so nothing leaves the machine, and hand
     * back the captured send arguments.
     */
    private function fakeGraph(bool $expectSend = true, int $times = 1): object
    {
        $captured = new class
        {
            public bool $sent = false;

            public string $to = '';

            public string $subject = '';

            public string $html = '';

            /** @var array<int, string> every address sent to, in order */
            public array $recipients = [];

            /** @var array<int, string> every rendered body, in order */
            public array $bodies = [];
        };

        $mock = Mockery::mock(MicrosoftGraphMailService::class);

        if ($expectSend) {
            $mock->shouldReceive('sendMail')
                ->times($times)
                ->andReturnUsing(function ($to, $cc, $subject, $html) use ($captured) {
                    $captured->sent = true;
                    $captured->to = $to;
                    $captured->subject = $subject;
                    $captured->html = $html;
                    $captured->recipients[] = $to;
                    $captured->bodies[] = $html;

                    // Distinct ids per send, as Graph gives: the sent-mail
                    // table keys on graph_message_id.
                    $n = count($captured->recipients);

                    return [
                        'graph_message_id' => 'msg-'.$n,
                        'graph_conversation_id' => 'conv-'.$n,
                        'internet_message_id' => '<msg-'.$n.'@example.com>',
                    ];
                });
        } else {
            $mock->shouldReceive('sendMail')->never();
        }

        $this->app->instance(MicrosoftGraphMailService::class, $mock);

        return $captured;
    }

    private function makeWorkOrder(?string $email = 'dana@example.com', array $attributes = []): WorkOrder
    {
        $tenant = Tenants::query()->create([
            'first_name' => 'Dana',
            'last_name' => 'Tenant',
            'email' => $email,
            'mobile_phone' => '5125559999',
            'user_id' => User::factory()->create()->id,
        ]);

        return WorkOrder::factory()->create(array_merge([
            'status' => 'Open',
            'work_order_no' => 43900,
            'description' => 'Water heater is leaking in the garage',
            'tenant_id' => $tenant->id,
        ], $attributes));
    }

    private function send(WorkOrder $workOrder): bool
    {
        return app(TenantWorkOrderEmailSender::class)->sendIntakeConfirmation($workOrder);
    }

    public function test_it_emails_the_tenant_with_the_portal_link(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph();

        $workOrder = $this->makeWorkOrder();

        $this->assertTrue($this->send($workOrder));

        $token = TenantUploadToken::query()
            ->where('work_order_id', $workOrder->id)
            ->where('purpose', TenantUploadToken::PURPOSE_WORK_ORDER)
            ->firstOrFail();

        $this->assertTrue($captured->sent);
        $this->assertSame('dana@example.com', $captured->to);
        $this->assertStringContainsString('We received your service request', $captured->subject);
        $this->assertStringContainsString('Work Order #43900', $captured->subject);

        // The branded shell, the button, and the link itself.
        $this->assertStringContainsString('View Work Order #43900', $captured->html);
        $this->assertStringContainsString($token->token, $captured->html);
        $this->assertStringContainsString('Water heater is leaking in the garage', $captured->html);

        // Recorded for reply threading.
        $this->assertDatabaseHas('tenant_email_notifications', [
            'to_email' => 'dana@example.com',
            'direction' => 'outbound',
        ]);
    }

    public function test_it_is_silent_when_the_gate_is_off(): void
    {
        $this->fakeGraph(expectSend: false);

        $this->assertFalse($this->send($this->makeWorkOrder()));

        $this->assertDatabaseCount('tenant_email_notifications', 0);
    }

    public function test_it_skips_the_synthetic_importer_placeholder_address(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        // What PropertyWare writes when a tenant has no address on file.
        $this->assertFalse($this->send($this->makeWorkOrder('t-1234@texasrenter.com')));
    }

    public function test_it_skips_a_blank_or_invalid_address(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        $this->assertFalse($this->send($this->makeWorkOrder('')));
        $this->assertFalse($this->send($this->makeWorkOrder('not-an-email')));
    }

    public function test_it_respects_the_tenant_automation_mute(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        $workOrder = $this->makeWorkOrder();
        $workOrder->setAutomationPaused('tenant', true);

        $this->assertFalse($this->send($workOrder->fresh()));
    }

    public function test_it_skips_a_turnover_work_order(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        // WO#43729: a turnover has no tenant awaiting repairs.
        $workOrder = $this->makeWorkOrder();
        $workOrder->update(['type' => 'Turnover']);

        $this->assertFalse($this->send($workOrder->fresh()));
    }

    public function test_a_website_request_without_its_lease_is_emailed_right_away(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph();

        Lease::query()->create(['building_id' => 355958795, 'status' => 'Active', 'tenant_name' => 'Dana Tenant']);
        $workOrder = $this->makeWorkOrder('dana@example.com', [
            'propertyware_id' => 45069001,
            'lease_id' => null,
            'source' => 'Website',
            'building_id' => 355958795,
        ]);

        $this->assertTrue($this->send($workOrder));
        $this->assertSame('dana@example.com', $captured->to);
    }

    public function test_a_website_request_on_a_home_with_no_active_lease_still_waits(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        $workOrder = $this->makeWorkOrder('dana@example.com', [
            'propertyware_id' => 45069004,
            'lease_id' => null,
            'source' => 'Website',
            'building_id' => 355958001,
        ]);

        $this->assertFalse($this->send($workOrder));
    }

    public function test_a_staff_entered_request_without_its_lease_still_waits(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        $workOrder = $this->makeWorkOrder('dana@example.com', [
            'propertyware_id' => 45069002,
            'lease_id' => null,
            'source' => 'Telephone',
        ]);

        $this->assertFalse($this->send($workOrder));
    }

    public function test_it_skips_a_work_order_marked_vacant(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        $workOrder = $this->makeWorkOrder();
        $workOrder->update(['skip_automated_tasks' => true]);

        $this->assertFalse($this->send($workOrder->fresh()));
    }

    public function test_a_send_failure_never_breaks_intake(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);

        $mock = Mockery::mock(MicrosoftGraphMailService::class);
        $mock->shouldReceive('sendMail')->andThrow(new \RuntimeException('Graph is down'));
        $this->app->instance(MicrosoftGraphMailService::class, $mock);

        // Logged and swallowed, not thrown.
        $this->assertFalse($this->send($this->makeWorkOrder()));
    }

    public function test_a_work_order_our_team_entered_says_so(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph();

        // Entered in PropertyWare by a coordinator: Source left at "None".
        $workOrder = $this->makeWorkOrder(attributes: ['source' => 'None']);

        $this->assertTrue($this->send($workOrder));

        // The mailer appends its reply-threading tag after the subject.
        $this->assertStringStartsWith('A work order has been created — Work Order #43900', $captured->subject);
        $this->assertStringContainsString('New Work Order', $captured->html);
        $this->assertStringContainsString('A work order has been created', $captured->html);
        $this->assertStringContainsString('by our team', $captured->html);
        $this->assertStringContainsString('contact you regarding scheduling or', $captured->html);
        $this->assertStringContainsString('Work order description', $captured->html);
        $this->assertStringContainsString('Water heater is leaking in the garage', $captured->html);
        $this->assertStringContainsString('View Work Order #43900', $captured->html);
        $this->assertStringNotContainsString('we have received', $captured->html);
        $this->assertStringNotContainsString('What you told us', $captured->html);
    }

    public function test_a_tenant_portal_request_keeps_the_request_received_email(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph();

        $workOrder = $this->makeWorkOrder(attributes: ['source' => 'Tenant Portal']);

        $this->assertTrue($this->send($workOrder));

        $this->assertStringStartsWith('We received your service request — Work Order #43900', $captured->subject);
        $this->assertStringContainsString('Service Request Received', $captured->html);
        $this->assertStringContainsString('What you told us', $captured->html);
        $this->assertStringNotContainsString('by our team', $captured->html);
    }

    /**
     * A tenant on the property's lease roster (work_order_tenants), as the
     * PropertyWare import fills it in.
     */
    private function addLeaseTenant(WorkOrder $workOrder, string $firstName, ?string $email): Tenants
    {
        $tenant = Tenants::query()->create([
            'first_name' => $firstName,
            'last_name' => 'Lease',
            'email' => $email,
            'mobile_phone' => null,
            'user_id' => User::factory()->create()->id,
        ]);

        $workOrder->tenants()->attach($tenant->id);

        return $tenant;
    }

    public function test_the_lease_tenants_are_emailed_when_the_requester_is_not_on_the_lease(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph(times: 2);

        // WO#44111: Requested By was the technician who logged the inspection
        // finding — a perfectly deliverable company address that must not get
        // the "created for your home" email.
        $workOrder = $this->makeWorkOrder('mvr@txhomemp.com', ['source' => 'Inspection']);
        $this->addLeaseTenant($workOrder, 'Forrest', 'forrest@example.com');
        $this->addLeaseTenant($workOrder, 'Marisol', 'marisol@example.com');

        $this->assertTrue($this->send($workOrder));

        $this->assertSame(['forrest@example.com', 'marisol@example.com'], $captured->recipients);
        $this->assertStringContainsString('Hi Forrest', $captured->bodies[0]);
        $this->assertStringContainsString('Hi Marisol', $captured->bodies[1]);
        $this->assertStringContainsString('by our team', $captured->bodies[0]);

        $this->assertDatabaseCount('tenant_email_notifications', 2);
        $this->assertDatabaseMissing('tenant_email_notifications', ['to_email' => 'mvr@txhomemp.com']);

        // A re-run (lease arrival) must not email the household twice.
        $this->assertFalse($this->send($workOrder->fresh()));
        $this->assertDatabaseCount('tenant_email_notifications', 2);
    }

    public function test_the_requester_on_the_lease_is_emailed_alone(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph();

        $workOrder = $this->makeWorkOrder(attributes: ['source' => 'Tenant Portal']);
        $workOrder->tenants()->attach($workOrder->tenant_id);
        $this->addLeaseTenant($workOrder, 'Marisol', 'marisol@example.com');

        $this->assertTrue($this->send($workOrder));

        $this->assertSame(['dana@example.com'], $captured->recipients);
    }

    public function test_the_other_lease_tenant_stands_in_for_a_requester_with_no_usable_address(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $captured = $this->fakeGraph();

        $workOrder = $this->makeWorkOrder('t-1234@texasrenter.com');
        $workOrder->tenants()->attach($workOrder->tenant_id);
        $this->addLeaseTenant($workOrder, 'Marisol', 'marisol@example.com');

        $this->assertTrue($this->send($workOrder));

        $this->assertSame(['marisol@example.com'], $captured->recipients);
        $this->assertStringContainsString('Hi Marisol', $captured->html);
    }

    public function test_it_is_silent_when_no_lease_tenant_has_a_real_address_either(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        $workOrder = $this->makeWorkOrder('mvr@txhomemp.com', ['source' => 'Inspection']);
        $this->addLeaseTenant($workOrder, 'Forrest', 't-7641137158@texasrenter.com');

        $this->assertFalse($this->send($workOrder));
        $this->assertDatabaseCount('tenant_email_notifications', 0);
    }

    public function test_the_lease_roster_never_revives_a_vacant_or_opted_out_work_order(): void
    {
        config(['services.work_order.tenant_intake_email' => true]);
        $this->fakeGraph(expectSend: false);

        foreach ([
            ['type' => 'Turnover'],
            ['category' => 'Re-key'],
            ['category' => 'Cleaning'],
            ['skip_automated_tasks' => true],
        ] as $attributes) {
            $workOrder = $this->makeWorkOrder('mvr@txhomemp.com', ['source' => 'Inspection'] + $attributes);
            $this->addLeaseTenant($workOrder, 'Forrest', 'forrest@example.com');

            $this->assertFalse($this->send($workOrder), json_encode($attributes).' must send nothing.');
        }

        $this->assertDatabaseCount('tenant_email_notifications', 0);
    }

    // --- Tenant easy fix ---

    private function enableEasyFix(): void
    {
        config([
            'services.work_order.tenant_intake_email' => true,
            'services.twilio.tenant_easy_fix_sms' => true,
        ]);

        $items = config('tenant_easy_fix.items');

        foreach ($items as $index => $item) {
            if ($item['key'] === 'disposal_jammed') {
                $items[$index]['video_url'] = 'https://youtu.be/disposal';
            }
        }

        config(['tenant_easy_fix.items' => $items]);
    }

    public function test_a_disposal_request_is_emailed_the_how_to_video(): void
    {
        $this->enableEasyFix();
        $captured = $this->fakeGraph();

        $workOrder = $this->makeWorkOrder(attributes: [
            'source' => 'Tenant Portal',
            'propertyware_id' => 43900001,
            'lease_id' => 555001,
            'description' => 'Garbage disposal is humming but not turning',
            'category' => 'Garbage Disposal',
        ]);

        $this->assertTrue($this->send($workOrder));

        $this->assertStringContainsString('A quick fix for your garbage disposal', $captured->subject);
        $this->assertStringContainsString('Work Order #43900', $captured->subject);
        $this->assertStringContainsString('A Quick Fix You Can Try', $captured->html);
        $this->assertStringContainsString('garbage disposal', $captured->html);
        $this->assertStringContainsString('https://youtu.be/disposal', $captured->html);
        $this->assertStringContainsString('Watch the how-to video', $captured->html);
        $this->assertStringContainsString('safe reset/un-jamming procedure', $captured->html);
        $this->assertStringNotContainsString('confirming that we have received', $captured->html);

        // The easy-fix photo link, so a photo through it stops the reminders.
        $token = TenantUploadToken::query()
            ->where('work_order_id', $workOrder->id)
            ->where('purpose', TenantUploadToken::PURPOSE_TENANT_EASY_FIX)
            ->firstOrFail();
        $this->assertStringContainsString($token->token, $captured->html);
        $this->assertSame(1, $token->notified_count);

        $this->assertSame('disposal_jammed', $workOrder->fresh()->easy_fix_key);
    }

    public function test_the_gate_off_keeps_the_request_received_email(): void
    {
        $this->enableEasyFix();
        config(['services.twilio.tenant_easy_fix_sms' => false]);
        $captured = $this->fakeGraph();

        $workOrder = $this->makeWorkOrder(attributes: [
            'source' => 'Tenant Portal',
            'propertyware_id' => 43900001,
            'lease_id' => 555001,
            'description' => 'Garbage disposal is humming but not turning',
            'category' => 'Garbage Disposal',
        ]);

        $this->assertTrue($this->send($workOrder));

        $this->assertStringContainsString('We received your service request', $captured->subject);
        // The how-to video stays out; the app block at the foot of every tenant
        // email carries its own videos, so "no youtu.be at all" is not the test.
        $this->assertStringNotContainsString('https://youtu.be/disposal', $captured->html);
        $this->assertStringNotContainsString('Watch the how-to video', $captured->html);
    }

    public function test_a_refrigerator_request_is_emailed_the_handbook_video_like_any_other_easy_fix(): void
    {
        // Whether the fridge is a non-realty item under the lease is the
        // WOC's call by hand; the automation only sends the how-to.
        $this->enableEasyFix();
        $captured = $this->fakeGraph();

        $building = Building::query()->create([
            'propertyware_id' => 'B-700OAK',
            'name' => 'Oak',
            'address' => '700 Oak St',
            'city' => 'Houston',
            'state_region' => 'TX',
            'custom_fields' => [['fieldName' => 'Included Appliances', 'value' => 'None', 'dataType' => 'Text']],
        ]);
        $workOrder = $this->makeWorkOrder(attributes: [
            'source' => 'Tenant Portal',
            'propertyware_id' => 43900001,
            'lease_id' => 555001,
            'description' => 'Refrigerator stopped cooling',
            'category' => 'Refrigerator',
            'building_id' => $building->propertyware_id,
        ]);

        $this->assertTrue($this->send($workOrder));

        $this->assertStringContainsString('A quick fix for your refrigerator', $captured->subject);
        $this->assertStringContainsString('Watch the how-to video', $captured->html);
        $this->assertStringContainsString('https://www.youtube.com/watch?v=Xj2jEaL_D_w', $captured->html);
        $this->assertStringNotContainsString('non-realty', $captured->html);
        $this->assertSame('refrigerator_not_cooling', $workOrder->fresh()->easy_fix_key);
    }
}
