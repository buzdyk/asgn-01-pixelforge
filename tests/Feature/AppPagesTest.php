<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppPagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'generate' => ['generate', 'Generate'],
            'history' => ['history', 'History'],
        ];
    }

    #[DataProvider('pages')]
    public function test_guests_are_redirected_to_the_login_page(string $route, string $component): void
    {
        $response = $this->get(route($route));

        $response->assertRedirect(route('login'));
    }

    #[DataProvider('pages')]
    public function test_authenticated_users_can_visit_the_page(string $route, string $component): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get(route($route));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component($component));
    }

    public function test_the_dashboard_is_gone(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard')->assertNotFound();
    }

    public function test_the_welcome_page_is_still_served_to_signed_in_users(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Welcome'));
    }

    public function test_passkey_login_redirects_to_generate(): void
    {
        $this->assertSame(route('generate', absolute: false), config('passkeys.redirect'));
    }
}
