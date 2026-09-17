<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voice;
use App\Models\VoiceBinding;
use App\Services\FishAudioApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VoicesCanonicalTest extends TestCase
{
    use RefreshDatabase;

    /** WAV mono 16-bit de N segundos (válido para o ffprobe do AudioProbe). */
    private function wavBytes(int $seconds, int $sampleRate = 8000): string
    {
        $dataSize = $seconds * $sampleRate * 2;
        $header = 'RIFF'.pack('V', 36 + $dataSize).'WAVEfmt '.pack('V', 16)
            .pack('v', 1).pack('v', 1)
            .pack('V', $sampleRate).pack('V', $sampleRate * 2)
            .pack('v', 2).pack('v', 16)
            .'data'.pack('V', $dataSize);

        return $header.str_repeat("\x00", $dataSize);
    }

    public function test_store_local_creates_voice_with_reference(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('voices.storeLocal'), [
            'name' => 'Minha voz',
            'example_text' => 'texto do clipe',
            'language' => 'pt-BR',
            'tags' => ['narrador', 'grave'],
            'reference_audio' => UploadedFile::fake()->createWithContent('reference.wav', $this->wavBytes(12)),
            'avatar' => UploadedFile::fake()->image('avatar.png', 40, 40),
        ]);

        $response->assertRedirect();
        $voice = Voice::where('user_id', $user->id)->first();
        $this->assertNotNull($voice);
        $this->assertSame('Minha voz', $voice->name);
        $this->assertSame('pt-BR', $voice->language);
        $this->assertSame(['narrador', 'grave'], $voice->tags);
        $this->assertNotNull($voice->avatar);
        $this->assertNotNull($voice->reference_audio_path);
        $this->assertTrue(Storage::disk('public')->exists($voice->reference_audio_path));
        $this->assertTrue(Storage::disk('public')->exists($voice->avatar));
        $this->assertTrue($voice->supportsSts());
        $this->assertFalse($voice->supportsTts('fish'));
    }

    public function test_store_local_rejects_short_clip(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/voices')
            ->post(route('voices.storeLocal'), [
                'name' => 'Curta',
                'reference_audio' => UploadedFile::fake()->createWithContent('reference.wav', $this->wavBytes(2)),
            ])
            ->assertSessionHasErrors('reference_audio');

        $this->assertSame(0, Voice::count());
    }

    public function test_enable_fish_creates_binding_and_legacy_column(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Local']);
        Storage::disk('public')->put("voices/{$voice->id}/reference.wav", $this->wavBytes(12));
        $voice->update(['reference_audio_path' => "voices/{$voice->id}/reference.wav"]);

        $fakeApi = new class('test-key', 'https://fish.test') extends FishAudioApi
        {
            public function createModel(array $fields, array $voices, ?array $coverImage = null): array
            {
                return ['_id' => 'fish-new-123', 'title' => $fields['title']];
            }
        };
        $this->app->instance(FishAudioApi::class, $fakeApi);

        $response = $this->actingAs($user)
            ->postJson(route('voices.enableFish', $voice->id));

        $response->assertOk()->assertJson(['fish_voice_id' => 'fish-new-123']);

        $voice->refresh();
        $this->assertSame('fish-new-123', $voice->fish_audio_voice_id);
        $binding = $voice->binding('fish');
        $this->assertNotNull($binding);
        $this->assertSame('fish-new-123', $binding->provider_voice_id);
        $this->assertSame('ready', $binding->status);
        $this->assertTrue($voice->supportsTts('fish'));
    }

    public function test_enable_fish_api_failure_marks_binding_error(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Local']);
        Storage::disk('public')->put("voices/{$voice->id}/reference.wav", $this->wavBytes(12));
        $voice->update(['reference_audio_path' => "voices/{$voice->id}/reference.wav"]);

        $fakeApi = new class('test-key', 'https://fish.test') extends FishAudioApi
        {
            public function createModel(array $fields, array $voices, ?array $coverImage = null): array
            {
                throw new \RuntimeException('boom');
            }
        };
        $this->app->instance(FishAudioApi::class, $fakeApi);

        $this->actingAs($user)
            ->postJson(route('voices.enableFish', $voice->id))
            ->assertStatus(502);

        $binding = $voice->binding('fish');
        $this->assertNotNull($binding);
        $this->assertSame('error', $binding->status);
        $this->assertNull($voice->fresh()->fish_audio_voice_id);
    }

    public function test_adopt_creates_voice_and_binding(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson(route('voices.adopt'), ['fish_voice_id' => 'cat-999']);

        $response->assertOk();
        $voice = Voice::where('user_id', $user->id)->where('fish_audio_voice_id', 'cat-999')->first();
        $this->assertNotNull($voice);

        $binding = VoiceBinding::where('voice_id', $voice->id)->where('provider', 'fish')->first();
        $this->assertNotNull($binding);
        $this->assertSame('cat-999', $binding->provider_voice_id);
    }

    public function test_capabilities_accessor(): void
    {
        $user = User::factory()->create();

        $cloudOnly = Voice::create(['user_id' => $user->id, 'name' => 'Cloud', 'fish_audio_voice_id' => 'x']);
        $this->assertTrue($cloudOnly->capabilities['fish']);
        $this->assertFalse($cloudOnly->capabilities['local']);

        $local = Voice::create(['user_id' => $user->id, 'name' => 'Local', 'reference_audio_path' => 'voices/1/r.wav']);
        $this->assertFalse($local->capabilities['fish']);
        $this->assertTrue($local->capabilities['sts']);
    }

    public function test_update_local_updates_fields_and_rejects_stranger(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $stranger = User::factory()->create();

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Antiga',
            'reference_audio_path' => 'voices/1/r.wav',
            'language' => 'pt-PT',
        ]);

        $this->actingAs($stranger)
            ->patchJson(route('voices.updateLocal', $voice->id), ['name' => 'Hack'])
            ->assertForbidden();

        $this->actingAs($user)
            ->patchJson(route('voices.updateLocal', $voice->id), [
                'name' => 'Nova',
                'description' => 'desc',
                'example_text' => 'texto',
                'language' => 'pt-BR',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $voice->refresh();
        $this->assertSame('Nova', $voice->name);
        $this->assertSame('pt-BR', $voice->language);
        $this->assertSame('texto', $voice->example_text);
    }

    public function test_destroy_local_removes_record_and_files(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Local',
            'language' => 'pt-BR',
            'avatar' => 'voices/0/avatar.png',
        ]);
        $voice->update([
            'reference_audio_path' => "voices/{$voice->id}/reference.wav",
            'avatar' => "voices/{$voice->id}/avatar.png",
        ]);
        Storage::disk('public')->put("voices/{$voice->id}/reference.wav", $this->wavBytes(12));
        Storage::disk('public')->put("voices/{$voice->id}/avatar.png", 'img');
        $voice->bindings()->create([
            'provider' => 'elevenlabs',
            'provider_voice_id' => 'el-1',
            'status' => 'ready',
        ]);

        $this->actingAs($user)
            ->deleteJson(route('voices.destroyLocal', $voice->id))
            ->assertOk();

        $this->assertNull($voice->fresh());
        $this->assertSame(0, VoiceBinding::where('voice_id', $voice->id)->count());
        $this->assertFalse(Storage::disk('public')->exists("voices/{$voice->id}/reference.wav"));
    }
}
