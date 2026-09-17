<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    /**
     * No desktop não há mailer — o registro já nasce verificado para não
     * travar no middleware 'verified' da home ('/').
     */
    public function test_registration_in_native_context_auto_verifies_email(): void
    {
        config(['nativephp-internal.running' => true]);

        $this->post('/register', [
            'name' => 'Desktop User',
            'email' => 'desktop@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $this->assertNotNull(auth()->user()->email_verified_at);
    }
}
