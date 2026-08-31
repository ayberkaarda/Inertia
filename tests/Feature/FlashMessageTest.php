<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Guards finding #30: `HandleInertiaRequests::share()` must forward the
 * session flash bag (`message` / `error` / `success`) as a `flash` prop, or
 * every `->with(...)` a controller sets dies in the session unseen.
 */
class FlashMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_message_flash_reaches_the_next_inertia_response(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        // store() redirects `back()->with('message', ...)` on success.
        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'New Hire',
                'email' => 'new-hire@example.com',
                'password' => 'password123',
                'role' => 'user',
            ])
            ->assertRedirect();

        // The flash was set on the redirect above; it is only visible on the
        // request that follows, so re-request the admin page it sent the
        // browser back to.
        $page = $this->actingAs($admin)->get(route('admin.users'));

        $page->assertOk();
        $this->assertSame('User created successfully! 🚀', $page->inertiaProps('flash.message'));
        $this->assertNull($page->inertiaProps('flash.error'));
        $this->assertNull($page->inertiaProps('flash.success'));
    }

    public function test_an_error_flash_reaches_the_next_inertia_response(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $self = $admin;

        // destroy() refuses self-deletion via `->with('error', ...)`.
        $this->actingAs($admin)
            ->delete(route('admin.users.destroy', $self))
            ->assertRedirect();

        $page = $this->actingAs($admin)->get(route('admin.users'));

        $page->assertOk();
        $this->assertSame('You cannot delete yourself!', $page->inertiaProps('flash.error'));
        $this->assertNull($page->inertiaProps('flash.message'));
    }

    public function test_a_flash_key_that_was_never_set_is_null_not_missing(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $page = $this->actingAs($admin)->get(route('admin.users'));

        $page->assertOk();
        $this->assertNull($page->inertiaProps('flash.message'));
        $this->assertNull($page->inertiaProps('flash.error'));
        $this->assertNull($page->inertiaProps('flash.success'));
    }

    public function test_the_admin_password_reset_prop_stays_independent_of_the_flash_bag(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'user']);

        $this->actingAs($admin)
            ->post(route('admin.users.password', $target))
            ->assertRedirect();

        $page = $this->actingAs($admin)->get(route('admin.users'));

        $page->assertOk();
        // passwordReset is shared from its own session key by
        // UserManagementController::index(), independent of the flash bag.
        $this->assertNotNull($page->inertiaProps('passwordReset'));
        $this->assertNull($page->inertiaProps('flash.message'));
        $this->assertNull($page->inertiaProps('flash.error'));
        $this->assertNull($page->inertiaProps('flash.success'));
    }
}
