<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voice;
use App\Models\VoiceBinding;
use App\Services\ElevenLabs\ElevenLabsClient;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EngineSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_engines_to_authenticated_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('settings.engines'))
            ->assertOk();
    }

    public function test_saves_and_validates_elevenlabs_key_encrypted(): void
    {
        Http::fake(['*/v1/user' => Http::response([
            'subscription' => ['tier' => 'free', 'character_count' => 10, 'character_limit' => 10000],
        ])]);

        $user = User::factory()->create();
        $key = 'sk_'.str_repeat('k', 28);

        // Ação ajax: JSON {ok, message} — sem redirect/302
        $this->actingAs($user)
            ->post(route('settings.engines.credentials.store', 'elevenlabs'), ['api_key' => $key])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame($key, app(SettingsRepository::class)->get($user, SettingKeys::API_KEY_ELEVENLABS));

        $raw = (string) \DB::table('settings')
            ->where('user_id', $user->id)
            ->where('key', SettingKeys::API_KEY_ELEVENLABS)
            ->value('value');
        $this->assertStringNotContainsString($key, $raw);
    }

    public function test_rejects_invalid_key_with_friendly_error(): void
    {
        Http::fake(['*/v1/user' => Http::response([
            'detail' => ['status' => 'invalid_api_key', 'message' => 'Invalid API key'],
        ], 401)]);

        $user = User::factory()->create();

        // O motivo exato da API vem na mensagem (não um genérico "inválida")
        $this->actingAs($user)
            ->postJson(route('settings.engines.credentials.store', 'elevenlabs'), ['api_key' => 'sk_'.str_repeat('k', 28)])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath(
                'message',
                'Chave rejeitada pelo ElevenLabs: Invalid API key. Confira se copiou a chave completa (começa com sk_) e se foi criada em elevenlabs.io → Profile + API Keys.',
            );
    }

    public function test_key_eh_aparada_antes_de_validar_e_salvar(): void
    {
        Http::fake(['*/v1/user' => Http::response([
            'subscription' => ['tier' => 'free', 'character_count' => 0, 'character_limit' => 10000],
        ])]);

        $user = User::factory()->create();
        $key = 'sk_'.str_repeat('k', 28);

        // Espaços/quebras colados não podem invalidar a chave (401 na API)
        $this->actingAs($user)
            ->post(route('settings.engines.credentials.store', 'elevenlabs'), ['api_key' => "  {$key} \n"])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame($key, app(SettingsRepository::class)->get($user, SettingKeys::API_KEY_ELEVENLABS));
    }

    public function test_key_sem_prefixo_sk_nem_chama_a_api(): void
    {
        Http::fake();
        $user = User::factory()->create();

        // Colou o ID da chave (64 hex, sem sk_) — erro amigável na hora
        $this->actingAs($user)
            ->postJson(route('settings.engines.credentials.store', 'elevenlabs'), [
                'api_key' => 'b92b65c2b75a14c5e1ea5305bfb512f35a435205722cc3724dd0ee4c4fa73e7d',
            ])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', ElevenLabsClient::keyIdUsedMessage());

        Http::assertNothingSent();
    }

    public function test_api_dizendo_que_e_o_id_da_chave_vira_erro_amigavel(): void
    {
        Http::fake(['*/v1/user' => Http::response(['detail' => [
            'status' => 'api_key_id_used_as_api_key',
            'code' => 'invalid_api_key',
            'message' => 'API key ID used as API key - only valid API keys can be used.',
        ]], 400)]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('settings.engines.credentials.store', 'elevenlabs'), ['api_key' => 'sk_'.str_repeat('k', 28)])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', ElevenLabsClient::keyIdUsedMessage());
    }

    public function test_test_endpoint_reports_plan(): void
    {
        Http::fake(['*/v1/user' => Http::response([
            'subscription' => ['tier' => 'starter', 'character_count' => 100, 'character_limit' => 30000],
        ])]);

        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::API_KEY_ELEVENLABS, 'sk_'.str_repeat('k', 28));

        // Ação ajax pura: JSON com o resultado (sem redirect/302)
        $this->actingAs($user)
            ->post(route('settings.engines.test', 'elevenlabs'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Chave válida — plano starter (cota 100/30000).');
    }

    public function test_removes_user_key(): void
    {
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::API_KEY_ELEVENLABS, 'sk_'.str_repeat('k', 28));

        $this->actingAs($user)
            ->delete(route('settings.engines.credentials.destroy', 'elevenlabs'))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNull(app(SettingsRepository::class)->get($user, SettingKeys::API_KEY_ELEVENLABS));
    }

    public function test_updates_default_engine(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patch(route('settings.engines.defaults'), ['default_tts_engine' => 'elevenlabs'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('elevenlabs', app(SettingsRepository::class)->get($user, SettingKeys::DEFAULT_TTS_ENGINE));
    }

    public function test_salva_modelo_fish_do_usuario(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('settings.engines.fish-model.store'), ['model' => 'drama-3'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message_key', 'settings.fish_model.saved');

        $this->assertSame('drama-3', app(SettingsRepository::class)->get($user, SettingKeys::FISH_MODEL));
    }

    public function test_rejeita_modelo_fish_fora_do_enum(): void
    {
        $user = User::factory()->create();

        // Valor capitalizado NÃO está no enum da API (que é minúsculo) —
        // se vazasse assim, a Fish cairia no default deles silenciosamente
        $this->actingAs($user)
            ->postJson(route('settings.engines.fish-model.store'), ['model' => 'S2.1-Pro'])
            ->assertStatus(422)
            ->assertJsonPath('message_key', 'settings.fish_model.invalid');

        $this->assertNull(app(SettingsRepository::class)->get($user, SettingKeys::FISH_MODEL));
    }

    public function test_index_expoe_modelo_fish_salvo(): void
    {
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::FISH_MODEL, 'drama-3');

        $this->actingAs($user)
            ->get(route('settings.engines'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Engines')
                ->where('fishModel', 'drama-3'));
    }

    public function test_index_normaliza_modelo_fish_que_saiu_do_enum(): void
    {
        // s2.1-pro-free foi aposentado pela Fish quando o S3-Pro entrou
        // (12/2026): o valor salvo não pode vazar para o seletor nem para o
        // header "model" — volta para o default do config
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::FISH_MODEL, 's2.1-pro-free');

        $this->actingAs($user)
            ->get(route('settings.engines'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Engines')
                ->where('fishModel', config('fish.model')));

        // o modelo novo entra na whitelist exposta ao seletor
        $this->actingAs($user)
            ->get(route('settings.engines'))
            ->assertInertia(fn ($page) => $page
                ->where('fishModels.s3-pro', 'S3-Pro')
                ->where('fishModels.s3-pro-free', 'S3-Pro (Free)'));
    }

    public function test_import_elevenlabs_voices_creates_voices_and_bindings_idempotently(): void
    {
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::API_KEY_ELEVENLABS, 'sk_'.str_repeat('k', 28));

        Http::fake(['*/v1/voices' => Http::response([
            'voices' => [
                ['voice_id' => 'el-1', 'name' => 'Rachel', 'category' => 'premade', 'preview_url' => 'https://cdn/x.mp3'],
                ['voice_id' => 'el-2', 'name' => 'Domi', 'category' => 'premade', 'preview_url' => null],
            ],
        ])]);

        $this->actingAs($user)
            ->post(route('settings.engines.elevenlabs.import'))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(2, Voice::where('user_id', $user->id)->count());
        $this->assertSame(2, VoiceBinding::where('provider', 'elevenlabs')->count());

        $binding = VoiceBinding::where('provider_voice_id', 'el-1')->first();
        $this->assertNotNull($binding);
        $this->assertSame('ready', $binding->status);
        $this->assertSame('premade', $binding->metadata['category'] ?? null);

        // segunda execução não duplica (idempotente)
        $this->actingAs($user)->post(route('settings.engines.elevenlabs.import'))->assertOk();

        $this->assertSame(2, Voice::where('user_id', $user->id)->count());
        $this->assertSame(2, VoiceBinding::where('provider', 'elevenlabs')->count());
    }

    public function test_unknown_engine_returns_404(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('settings.engines.credentials.store', 'inexistente'), ['api_key' => str_repeat('k', 30)])
            ->assertStatus(404);
    }
}
