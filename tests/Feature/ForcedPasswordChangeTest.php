<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\PortalSso\InteractsWithPortal;
use Tests\TestCase;

/**
 * Accounts are created with the email as the password. Anyone still using it must
 * set a new password before they can open anything else.
 */
class ForcedPasswordChangeTest extends TestCase
{
    use InteractsWithPortal;
    use RefreshDatabase;

    private function userWithEmailAsPassword(array $attributes = []): User
    {
        $email = $attributes['email'] ?? 'vendor@example.com';

        return User::factory()->create([...$attributes, 'email' => $email, 'password' => Hash::make($email)]);
    }

    public function test_signing_in_with_the_email_as_password_lands_on_the_change_page(): void
    {
        $user = $this->userWithEmailAsPassword();

        $this->post('/login', ['email' => $user->email, 'password' => $user->email]);

        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertRedirect(route('password.change'));
    }

    public function test_every_other_page_sends_them_back_to_the_change_page(): void
    {
        $this->actingAs($this->userWithEmailAsPassword());

        $this->get('/user/settings')->assertRedirect(route('password.change'));
        $this->get('/inbox')->assertRedirect(route('password.change'));
    }

    public function test_the_existing_profile_password_form_is_blocked_too(): void
    {
        $user = $this->userWithEmailAsPassword();

        $this->actingAs($user)->put('/user/password', [
            'current_password' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect(route('password.change'));

        $this->assertTrue(Hash::check($user->email, $user->fresh()->password));
    }

    public function test_background_json_requests_are_refused(): void
    {
        $this->actingAs($this->userWithEmailAsPassword());

        $this->getJson('/dashboard')
            ->assertStatus(403)
            ->assertJson(['message' => 'Set a new password to continue.']);
    }

    public function test_the_change_page_renders(): void
    {
        $this->actingAs($this->userWithEmailAsPassword());

        $this->get(route('password.change'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/ChangePassword'));
    }

    public function test_they_can_still_log_out(): void
    {
        $this->actingAs($this->userWithEmailAsPassword());

        $this->post('/logout');

        $this->assertGuest();
    }

    public function test_a_password_stored_in_another_letter_case_still_counts(): void
    {
        $user = User::factory()->create(['email' => 'Vendor@Example.com', 'password' => Hash::make('vendor@example.com')]);

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('password.change'));
    }

    public function test_saving_a_new_password_lets_them_in(): void
    {
        $user = $this->userWithEmailAsPassword();

        $this->actingAs($user)->post(route('password.change.update'), [
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertTrue(Hash::check('a-new-password', $user->fresh()->password));
        $this->get('/dashboard')->assertOk();
    }

    public function test_accounting_goes_to_its_own_landing_page_after_the_change(): void
    {
        $this->setUpPortal();
        config(['portal.enabled' => false]);
        $user = $this->userWithEmailAsPassword();
        $user->assignRole('accounting');

        $this->actingAs($user)->post(route('password.change.update'), [
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect(route('work_orders.waiting_on_payment'));
    }

    public function test_the_new_password_cannot_be_the_email(): void
    {
        $user = $this->userWithEmailAsPassword();

        $this->actingAs($user)->post(route('password.change.update'), [
            'password' => 'VENDOR@example.com',
            'password_confirmation' => 'VENDOR@example.com',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check($user->email, $user->fresh()->password));
    }

    public function test_the_new_password_must_be_confirmed(): void
    {
        $user = $this->userWithEmailAsPassword();

        $this->actingAs($user)->post(route('password.change.update'), [
            'password' => 'a-new-password',
            'password_confirmation' => 'something-else',
        ])->assertSessionHasErrors('password');
    }

    public function test_someone_with_their_own_password_is_not_interrupted(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->get(route('password.change'))->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_someone_with_their_own_password_cannot_use_the_no_current_password_form(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('password.change.update'), [
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('password.change'))->assertRedirect('/login');
    }

    public function test_staff_who_sign_in_through_the_portal_are_not_asked(): void
    {
        $this->setUpPortal();
        $staff = $this->userWithEmailAsPassword(['email' => 'woc@example.com']);
        $staff->assignRole('woc');

        $this->actingAs($staff)
            ->withSession(['portal.refresh_token' => 'token', 'portal.checked_at' => now()->getTimestamp()])
            ->get('/dashboard')
            ->assertOk();
    }

    public function test_the_profile_password_form_refuses_the_email(): void
    {
        $user = User::factory()->create(['email' => 'vendor@example.com']);

        $this->actingAs($user)->put('/user/password', [
            'current_password' => 'password',
            'password' => 'vendor@example.com',
            'password_confirmation' => 'vendor@example.com',
        ])->assertSessionHasErrorsIn('updatePassword', 'password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }
}
