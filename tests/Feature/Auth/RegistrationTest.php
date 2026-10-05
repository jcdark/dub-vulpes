<?php

namespace Tests\Feature\Auth;

use App\Models\WorkGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->component('Auth/Register'));
    }

    public function test_new_users_can_register(): void
    {
        $group = WorkGroup::create(['name' => 'Dub Squad']);

        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'work_group_id' => $group->id,
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertSame($group->id, auth()->user()->work_group_id);
    }

    /**
     * Grupo de trabalho virou campo obrigatório do cadastro (decisão do dono).
     */
    public function test_registration_requires_a_work_group(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrors('work_group_id');
        $this->assertGuest();
    }

    public function test_registration_rejects_unknown_work_group(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'work_group_id' => 999,
        ]);

        $response->assertSessionHasErrors('work_group_id');
        $this->assertGuest();
    }

    /**
     * No desktop não há mailer — o registro já nasce verificado para não
     * travar no middleware 'verified' da home ('/').
     */
    public function test_registration_in_native_context_auto_verifies_email(): void
    {
        config(['nativephp-internal.running' => true]);

        $group = WorkGroup::create(['name' => 'Studio Local']);

        $this->post('/register', [
            'name' => 'Desktop User',
            'email' => 'desktop@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'work_group_id' => $group->id,
        ]);

        $this->assertAuthenticated();
        $this->assertNotNull(auth()->user()->email_verified_at);
    }
}
