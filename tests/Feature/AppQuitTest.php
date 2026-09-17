<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AppQuitTest extends TestCase
{
    use RefreshDatabase;

    public function test_quit_is_not_available_on_web(): void
    {
        $this->post(route('app.quit'))->assertNotFound();
    }

    public function test_quit_closes_app_in_native_context(): void
    {
        // o Client do NativePHP fala com a API do Electron via Http — no
        // teste a chamada é fofa (fake) e o quit apenas não pode explodir
        Http::fake();

        config(['nativephp-internal.running' => true]);

        $this->postJson(route('app.quit'))
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    public function test_is_desktop_is_shared_with_the_frontend(): void
    {
        // web: false (o CloseAppButton não renderiza)
        $this->get('/login')->assertInertia(fn ($page) => $page->where('isDesktop', false));

        config(['nativephp-internal.running' => true]);

        $this->get('/login')->assertInertia(fn ($page) => $page->where('isDesktop', true));
    }
}
