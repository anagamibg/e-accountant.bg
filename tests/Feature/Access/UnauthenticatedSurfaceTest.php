<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the portal answers to nobody at all.
 *
 * Every route that reads a customer's figures is bound to a policy, but a
 * framework feature can register a route of its own without one. These are
 * the tests that notice when it does.
 */
class UnauthenticatedSurfaceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A local disk with 'serve' registers a GET and a PUT on storage/{path}
     * with no middleware, no policy and no audit entry. The private disk's
     * root is a directory of customers' books, so nothing may be mounted
     * over it.
     */
    #[Test]
    public function the_storage_directory_is_not_served_over_http(): void
    {
        $this->get('/storage/companies/1/imports/anything.xls')->assertNotFound();
        $this->get('/storage/whatever')->assertNotFound();

        $registered = collect(Route::getRoutes())
            ->map(fn ($route): string => $route->uri())
            ->filter(fn (string $uri): bool => str_starts_with($uri, 'storage/'))
            ->all();

        $this->assertSame([], $registered, 'A disk is being served directly by the web server.');
    }

    /** Both halves of the reset flow cost an email or a guess, so both are bounded. */
    #[Test]
    public function asking_for_a_password_reset_link_is_throttled(): void
    {
        $user = User::factory()->client()->create();

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->post(route('password.email'), ['email' => $user->email])
                ->assertStatus(302);
        }

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertStatus(429);
    }

    #[Test]
    public function redeeming_a_reset_token_is_throttled(): void
    {
        $user = User::factory()->client()->create();
        $payload = [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ];

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->post(route('password.update'), $payload)->assertStatus(302);
        }

        $this->post(route('password.update'), $payload)->assertStatus(429);
    }

    /** The invitation mints a reset token and mails it, so it is bounded too. */
    #[Test]
    public function inviting_a_user_over_and_over_is_throttled(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $invited = User::factory()->client()->create();

        $this->actingAs($superadmin);

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->post(route('superadmin.users.invite', $invited))->assertStatus(302);
        }

        $this->post(route('superadmin.users.invite', $invited))->assertStatus(429);
    }
}
