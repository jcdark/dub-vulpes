<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Idioma da interface (pt/en/es/fr/ch): preferência do usuário salva via
 * settings.engines.defaults e compartilhada pelo Inertia (locale).
 */
class UiLocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_patch_defaults_salva_idioma_da_interface(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('settings.engines.defaults'), ['ui_locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(
            'en',
            app(SettingsRepository::class)->get($user, SettingKeys::UI_LOCALE),
        );
    }

    public function test_patch_defaults_rejeita_idioma_desconhecido(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('settings.engines.defaults'), ['ui_locale' => 'de'])
            ->assertStatus(422);
    }
}
