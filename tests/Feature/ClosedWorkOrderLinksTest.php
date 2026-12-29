<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Owner;
use App\Models\OwnerPortalToken;
use App\Models\Tenants;
use App\Models\TenantUploadToken;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Services\VendorPortalLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every no-login link to a work order goes dead when the work order closes, so
 * an old text message is not a standing key to someone's details.
 */
class ClosedWorkOrderLinksTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'link-under-test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Queue::fake();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function audiences(): array
    {
        return ['tenant' => ['tenant'], 'owner' => ['owner'], 'vendor' => ['vendor']];
    }

    private function workOrderWithLinkFor(string $audience): WorkOrder
    {
        $userId = User::factory()->create()->id;
        $person = ['first_name' => 'Dana', 'last_name' => 'Person', 'email' => 'dana@example.com', 'user_id' => $userId];
        $workOrder = WorkOrder::factory()->create([
            'status' => 'Open',
            'work_order_no' => 43361,
            'description' => 'Water dripping from the roof',
        ]);

        if ($audience === 'tenant') {
            $workOrder->update(['tenant_id' => Tenants::query()->create($person)->id]);
            TenantUploadToken::create(['token' => self::TOKEN, 'work_order_id' => $workOrder->id, 'purpose' => TenantUploadToken::PURPOSE_WORK_ORDER]);
        } elseif ($audience === 'owner') {
            $owner = Owner::query()->create([...$person, 'percentage_ownership' => 100]);
            $workOrder->owners()->attach($owner->id);
            OwnerPortalToken::create(['token' => self::TOKEN, 'work_order_id' => $workOrder->id, 'owner_id' => $owner->id]);
        } else {
            $vendor = Vendor::query()->create(['propertyware_id' => 'V-1', 'name' => 'Dana Plumbing', 'vendor_type' => 'General', 'is_active' => true, 'user_id' => $userId]);
            $workOrder->vendors()->attach($vendor->id, ['access_token' => self::TOKEN]);
        }

        return $workOrder;
    }

    #[DataProvider('audiences')]
    public function test_a_link_is_off_while_its_work_order_is_closed(string $audience): void
    {
        $workOrder = $this->workOrderWithLinkFor($audience);
        $url = route("{$audience}.portal.show", self::TOKEN);

        $this->get($url)->assertOk();

        foreach (WorkOrder::CLOSED_STATUSES as $status) {
            $workOrder->update(['status' => $status]);

            $this->get($url)
                ->assertStatus(410)
                ->assertInertia(fn (Assert $page) => $page
                    ->component('PortalClosed')
                    ->missing('workOrder'))
                ->assertDontSee('Dana')
                ->assertDontSee('43361')
                ->assertDontSee('Water dripping');
        }

        $workOrder->update(['status' => 'Open']);

        $this->get($url)->assertOk();
    }

    #[DataProvider('audiences')]
    public function test_nothing_can_be_sent_through_a_closed_work_orders_link(string $audience): void
    {
        $workOrder = $this->workOrderWithLinkFor($audience);
        $workOrder->update(['status' => 'Closed']);
        $message = route("{$audience}.portal.message", self::TOKEN);

        $this->post($message, ['message' => 'Hello'])->assertRedirect(route("{$audience}.portal.show", self::TOKEN));
        $this->postJson($message, ['message' => 'Hello'])->assertStatus(410);

        $this->assertSame(0, Conversation::query()->count());
    }

    public function test_a_tenant_document_and_new_request_are_closed_too(): void
    {
        $this->workOrderWithLinkFor('tenant')->update(['status' => 'Closed']);

        $this->get(route('tenant.portal.document', [self::TOKEN, 1]))->assertStatus(410);
        $this->post(route('tenant.portal.request.store', self::TOKEN), ['description' => 'The sink leaks'])->assertRedirect();

        $this->assertSame(1, WorkOrder::query()->withoutGlobalScopes()->count());
    }

    public function test_staff_are_not_offered_a_closed_work_orders_vendor_links(): void
    {
        $workOrder = $this->workOrderWithLinkFor('vendor');
        $links = app(VendorPortalLinkService::class);

        $this->assertCount(1, $links->linksFor($workOrder->fresh()));

        $workOrder->update(['status' => 'Closed']);

        $this->assertCount(0, $links->linksFor($workOrder->fresh()));
    }
}
