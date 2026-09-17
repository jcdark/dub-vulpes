<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Engines\EngineCredentials;
use App\Services\FishAudioApi;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EngineCredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_key_takes_precedence_over_global(): void
    {
        $user = User::factory()->create();
        config(['engines.globals.elevenlabs' => 'global-key-value-123456']);
        app(SettingsRepository::class)->set($user, SettingKeys::API_KEY_ELEVENLABS, 'user-key-value-123456789');

        $credentials = app(EngineCredentials::class);

        $this->assertSame('user-key-value-123456789', $credentials->resolve($user, 'elevenlabs'));
        $this->assertSame('user', $credentials->source($user, 'elevenlabs'));
    }

    public function test_falls_back_to_global_then_null(): void
    {
        $user = User::factory()->create();
        $credentials = app(EngineCredentials::class);

        config(['engines.globals.elevenlabs' => 'global-key-value-123456']);
        $this->assertSame('global-key-value-123456', $credentials->resolve($user, 'elevenlabs'));
        $this->assertSame('global', $credentials->source($user, 'elevenlabs'));

        config(['engines.globals.elevenlabs' => null]);
        $this->assertNull($credentials->resolve($user, 'elevenlabs'));
        $this->assertNull($credentials->source($user, 'elevenlabs'));
    }

    public function test_mask_hides_key_middle(): void
    {
        $credentials = app(EngineCredentials::class);

        $this->assertSame('sk-…opqr', $credentials->mask('sk-abcdefghijklmnopqr'));
        $this->assertSame('ab…', $credentials->mask('abcdefg'));
        $this->assertNull($credentials->mask(null));
        $this->assertNull($credentials->mask(''));
    }

    /**
     * Decisão do dono (10/09/2026): a engine fish não tem fallback global —
     * a FISH_API_KEY do .env é ignorada; só a chave salva na aplicação vale.
     */
    public function test_fish_ignores_env_global_fallback(): void
    {
        config(['fish.api_key' => 'env-key-must-be-ignored-123456']);
        $user = User::factory()->create();
        $credentials = app(EngineCredentials::class);

        $this->assertNull($credentials->resolve($user, 'fish'));
        $this->assertNull($credentials->source($user, 'fish'));
    }

    public function test_fish_uses_only_the_app_saved_key(): void
    {
        config(['fish.api_key' => 'env-key-must-be-ignored-123456']);
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::API_KEY_FISH, 'user-fish-key-12345678');
        $credentials = app(EngineCredentials::class);

        $this->assertSame('user-fish-key-12345678', $credentials->resolve($user, 'fish'));
        $this->assertSame('user', $credentials->source($user, 'fish'));
    }

    public function test_fish_audio_api_make_resolves_app_key_not_env(): void
    {
        config(['fish.api_key' => 'env-key-must-be-ignored-123456']);
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::API_KEY_FISH, 'user-fish-key-12345678');
        $this->actingAs($user);

        $apiKey = new \ReflectionProperty(FishAudioApi::class, 'apiKey');
        $apiKey->setAccessible(true);

        // Sem argumento (call sites dos controllers): resolve o setting do usuário
        $this->assertSame('user-fish-key-12345678', $apiKey->getValue(FishAudioApi::make()));

        // Chave explícita (provider/verifyKey): usa a informada
        $this->assertSame('explicit-key-1234567890', $apiKey->getValue(FishAudioApi::make('explicit-key-1234567890')));
    }
}
