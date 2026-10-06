<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Clonar Voz com motor LOCAL (ex.: Fish Speech V1 — S1-mini): a voz nasce
 * apenas no banco local, SEM chamar a Fish Audio API. O bug do teste do
 * dono (05/10) chamava createModel na nuvem mesmo com motor local e levava
 * "HTTP 401: No permission" sem credencial.
 */
class VoiceCloneTest extends TestCase
{
    use RefreshDatabase;

    public function test_clone_with_local_engine_does_not_touch_fish_audio(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('voices.clone'), [
            'title' => 'Julio Voice',
            'description' => 'Teste',
            'visibility' => 'private',
            'engine' => 'fish_speech_v1',
            'language' => 'pt',
            'voices' => [UploadedFile::fake()->create('gravacao.wav', 200, 'audio/wav')],
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $voice = Voice::where('user_id', $user->id)->where('name', 'Julio Voice')->first();
        $this->assertNotNull($voice);
        $this->assertSame('fish_speech_v1', $voice->local_engine);
        $this->assertNotNull($voice->reference_audio_path);
        Storage::disk('public')->assertExists($voice->reference_audio_path);

        // Voz exclusivamente local: nenhum binding Fish pode existir
        $this->assertSame(0, $voice->bindings()->count());
    }

    public function test_clone_with_local_engine_stores_cover_image(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('voices.clone'), [
            'title' => 'Voz com capa',
            'visibility' => 'private',
            'engine' => 'fish_speech_v1',
            'voices' => [UploadedFile::fake()->create('ref.wav', 200, 'audio/wav')],
            'cover_image' => UploadedFile::fake()->image('capa.jpg'),
        ])->assertOk();

        $voice = Voice::where('user_id', $user->id)->where('name', 'Voz com capa')->first();
        $this->assertNotNull($voice);
        $this->assertNotNull($voice->avatar);
        Storage::disk('public')->assertExists($voice->avatar);
    }
}
