<?php

namespace Tests\Feature;

use App\Jobs\SendTenantAppointmentNotificationJob;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\ServiceSchedule;
use App\Models\Technician;
use App\Models\Tenants;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Models\WorkOrderTask;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who may open what: nobody signs up, an email is never a password, and an
 * account sees only what its role allows.
 */
class OpenAccessTest extends TestCase
{
    use RefreshDatabase;

    private WorkOrder $workOrder;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'woc', 'accounting', 'vendor', 'tenant', 'owner'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->workOrder = WorkOrder::factory()->create(['work_order_no' => 9100, 'status' => 'Open']);
    }

    private function userWithRole(?string $role): User
    {
        $user = User::factory()->create();

        if ($role !== null) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function vendorOn(?WorkOrder $workOrder): User
    {
        $user = $this->userWithRole('vendor');
        $vendor = Vendor::query()->create([
            'propertyware_id' => 'V-'.$user->id,
            'name' => 'Test Vendor',
            'is_active' => true,
            'user_id' => $user->id,
        ]);
        $workOrder?->vendors()->attach($vendor->id);

        return $user;
    }

    public function test_nobody_can_sign_up(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'X', 'email' => 'x@example.com'])->assertMethodNotAllowed();

        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function addressesThatWereOpen(): array
    {
        return [
            'change a task' => ['POST', '/api/work_orders/{task}/task/change'],
            'undo a task' => ['POST', '/api/work_orders/tasks/{task}/undo'],
            'complete all tasks' => ['POST', '/api/work_orders/{workOrder}/tasks/bulk-complete'],
            'generate tasks' => ['POST', '/api/work_orders/{workOrder}/generate_tasks'],
            'change the status' => ['POST', '/api/work_orders/{workOrder}/service_status/change'],
            'read schedules' => ['GET', '/api/service_schedule/{workOrder}/vendor'],
            'add a schedule' => ['POST', '/api/service_schedule/submit'],
            'job messages' => ['POST', '/api/notification/jobber/messages'],
            'conversation page' => ['GET', '/conversations/{workOrder}'],
        ];
    }

    #[DataProvider('addressesThatWereOpen')]
    public function test_a_visitor_is_turned_away(string $method, string $path): void
    {
        $this->json($method, $this->fill($path))->assertUnauthorized();
    }

    #[DataProvider('addressesThatWereOpen')]
    public function test_an_account_with_no_role_is_turned_away(string $method, string $path): void
    {
        $status = $this->actingAs($this->userWithRole(null))
            ->json($method, $this->fill($path), ['work_order_id' => $this->workOrder->id])
            ->status();

        // Not found where the record itself is already hidden from them.
        $this->assertContains($status, [403, 404]);
    }

    private function fill(string $path): string
    {
        $task = WorkOrderTask::query()->create([
            'description' => 'Check the filter',
            'status' => 'pending',
            'work_order_id' => $this->workOrder->id,
            'assigned_user_id' => User::factory()->create()->id,
        ]);

        return strtr($path, ['{task}' => $task->id, '{workOrder}' => $this->workOrder->id]);
    }

    public function test_the_phone_lookup_is_gone(): void
    {
        $this->getJson('/api/v1/conversations?phone=5555550100')->assertNotFound();
    }

    #[DataProvider('staffPages')]
    public function test_an_account_with_no_role_opens_no_staff_page(string $path): void
    {
        $this->actingAs($this->userWithRole(null))->get($path)->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function staffPages(): array
    {
        return [
            'dashboard' => ['/dashboard'],
            'inbox' => ['/inbox'],
            'export' => ['/work_orders/export/all'],
            'conversation logs' => ['/conversation-logs'],
            'automated messages' => ['/it-tools/automated-messages'],
        ];
    }

    #[DataProvider('officeOnlyPages')]
    public function test_a_vendor_does_not_open_office_pages(string $path): void
    {
        $this->actingAs($this->vendorOn($this->workOrder))->get($path)->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function officeOnlyPages(): array
    {
        return [
            'export' => ['/work_orders/export/all'],
            'conversation logs' => ['/conversation-logs'],
        ];
    }

    public function test_a_vendor_reads_schedules_of_their_own_work_order_only(): void
    {
        $path = "/api/service_schedule/{$this->workOrder->id}/vendor";

        $this->actingAs($this->vendorOn($this->workOrder))->getJson($path)->assertOk();
        $this->actingAs($this->vendorOn(null))->getJson($path)->assertNotFound();
    }

    public function test_a_vendor_does_not_do_office_work_on_their_own_work_order(): void
    {
        $this->actingAs($this->vendorOn($this->workOrder));

        $this->postJson("/api/work_orders/{$this->workOrder->id}/service_status/change")->assertForbidden();
        $this->postJson("/api/work_orders/{$this->workOrder->id}/generate_tasks")->assertForbidden();
        $this->postJson('/notification/messages', ['data' => ['jobber_id' => 1]])->assertForbidden();
    }

    public function test_a_vendor_schedules_only_themselves_and_only_the_work_orders_tenant(): void
    {
        $user = $this->vendorOn($this->workOrder);
        $other = $this->vendorOn($this->workOrder);
        $stranger = Tenants::factory()->create();
        $visit = ['title' => 'Visit', 'date' => now()->addDay()->toDateString(), 'work_order_id' => $this->workOrder->id];
        Queue::fake();

        $this->actingAs($user);
        $this->postJson('/api/service_schedule/submit', $visit + ['vendor_id' => $other->vendor->id])->assertForbidden();
        $this->postJson('/api/service_schedule/submit', $visit + ['vendor_id' => $user->vendor->id, 'tenant_id' => $stranger->id])->assertForbidden();
        $this->assertDatabaseCount('service_schedules', 0);

        $technician = Technician::factory()->create();
        $this->postJson('/api/service_schedule/submit?notify_tenant=1', $visit + ['vendor_id' => $user->vendor->id, 'technician_ids' => [$technician->id], 'notify_tenant' => true])->assertRedirect();
        $this->assertDatabaseCount('service_schedules', 1);
        $this->assertDatabaseCount('service_schedule_technicians', 0);
        Queue::assertPushed(SendTenantAppointmentNotificationJob::class, fn ($job) => ! (new \ReflectionProperty($job, 'sentByStaff'))->getValue($job));
    }

    public function test_a_notification_is_marked_only_by_someone_who_can_read_its_message(): void
    {
        $message = Conversation::query()->create([
            'message' => 'On my way',
            'conversation_type' => 'vendor',
            'sender_number' => '+15555550100',
            'receiver_number' => '+15555550101',
            'work_order_id' => $this->workOrder->id,
        ]);
        $activity = activity()->performedOn($message)->log('Message received');
        $path = "/api/notifications/{$activity->id}/mark-as-read";

        $this->actingAs($this->vendorOn(null))->putJson($path)->assertNotFound();
        $this->assertNull($activity->fresh()->properties['read'] ?? null);

        $this->actingAs($this->userWithRole('woc'))->putJson($path)->assertOk();
        $this->assertTrue($activity->fresh()->properties['read']);
    }

    public function test_an_unlinked_account_sees_no_work_orders(): void
    {
        foreach ([null, 'vendor', 'owner', 'tenant'] as $role) {
            $this->actingAs($this->userWithRole($role));

            $this->assertSame(0, WorkOrder::query()->scoped()->count(), (string) $role);
            $this->assertStringContainsString('1 = 0', Invoice::query()->toSql(), (string) $role);
            $this->assertStringContainsString('1 = 0', ServiceSchedule::query()->toSql(), (string) $role);
        }

        $this->actingAs($this->userWithRole('accounting'));
        $this->assertSame(1, WorkOrder::query()->scoped()->count());
    }

    public function test_an_email_does_not_work_as_a_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('someone@example.com'), 'email' => 'someone@example.com']);

        $this->post('/login', ['email' => $user->email, 'password' => 'Someone@Example.com'])->assertSessionHasErrors('change_password');
        // The same answer for an email with no account.
        $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'nobody@example.com'])->assertSessionHasErrors('change_password');

        $this->assertGuest();
    }

    public function test_no_reset_link_goes_to_a_made_up_address(): void
    {
        Notification::fake();
        $placeholder = User::factory()->create(['email' => 'someone@texasrenter.com']);
        $real = User::factory()->create(['email' => 'someone@texasrenters.com']);

        $this->post('/forgot-password', ['email' => 'Someone@TexasRenter.com'])->assertSessionHasNoErrors();
        $this->post('/forgot-password', ['email' => $real->email])->assertSessionHasNoErrors();

        Notification::assertNotSentTo($placeholder, ResetPassword::class);
        Notification::assertSentTo($real, ResetPassword::class);
    }

    public function test_a_reset_refuses_the_email_as_the_new_password(): void
    {
        $user = User::factory()->create(['email' => 'someone@example.com']);
        $reset = fn (string $password) => $this->post('/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);

        $reset('SOMEONE@example.com')->assertSessionHasErrors('password');
        $reset('a-better-password')->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('a-better-password', $user->fresh()->password));
    }

    public function test_guessing_from_many_networks_locks_the_email_but_not_its_owner(): void
    {
        $user = User::factory()->create();
        $signIn = fn (string $password, string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $user->email, 'password' => $password]);

        $signIn('password', '198.51.100.1');
        $this->assertAuthenticated();
        $this->post('/logout');

        foreach (range(1, 10) as $i) {
            $signIn('wrong', "203.0.113.{$i}");
        }

        $signIn('password', '203.0.113.99')->assertSessionHasErrors('email');
        $this->assertGuest();

        $signIn('password', '198.51.100.1');
        $this->assertAuthenticated();
    }

    public function test_reset_emails_are_limited_and_the_answer_never_says_who_has_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        foreach (range(1, 5) as $i) {
            $this->travel(2)->minutes();
            $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors()->assertSessionHas('status');
        }

        $this->post('/forgot-password', ['email' => 'nobody@example.com'])->assertSessionHasNoErrors()->assertSessionHas('status');

        Notification::assertSentToTimes($user, ResetPassword::class, 3);
    }

    public function test_a_visitor_cannot_choose_the_address_that_limits_see(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])->get('/login', ['X-Forwarded-For' => '10.9.9.9']);
        $this->assertSame('198.51.100.1', request()->ip());

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])->get('/login', ['X-Forwarded-For' => '10.9.9.9']);
        $this->assertSame('10.9.9.9', request()->ip());
    }

    #[DataProvider('signInForms')]
    public function test_the_bot_check_guards_the_form_once_its_keys_are_set(string $path): void
    {
        config(['services.turnstile' => ['site_key' => 'site', 'secret_key' => 'secret']]);
        Http::fake(['challenges.cloudflare.com/*' => Http::sequence()->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])->push(['success' => true])]);
        $user = User::factory()->create();
        $form = ['email' => $user->email, 'password' => 'password'];

        $this->post($path, $form)->assertSessionHasErrors('bot_check');
        $this->post($path, $form + ['cf-turnstile-response' => 'used'])->assertSessionHasErrors('bot_check');
        $this->post($path, $form + ['cf-turnstile-response' => 'good'])->assertSessionHasNoErrors();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function signInForms(): array
    {
        return ['sign in' => ['/login'], 'forgot password' => ['/forgot-password']];
    }
}
