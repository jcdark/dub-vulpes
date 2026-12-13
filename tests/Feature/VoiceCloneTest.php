<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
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

    /**
     * Áudio MUDO (silêncio digital): treino da Fish e clonagem local aceitam
     * sem erro e produzem voz genérica — o PRIMERAVOICE.flac muto virou
     * modelo "trained" na voz padrão da Fish (13/12/2026). Recusa na entrada.
     */
    public function test_clone_rejeita_audio_mudo(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $mudo = $this->gerarWav('anullsrc=r=44100:cl=mono');

        $response = $this->actingAs($user)->post(route('voices.clone'), [
            'title' => 'Primera muda',
            'visibility' => 'private',
            'engine' => 'fish_speech_v1',
            'voices' => [$mudo],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('mudo', (string) $response->json('message'));
        $this->assertSame(0, Voice::where('user_id', $user->id)->count());
    }

    /** Áudio com conteúdo real (seno audível) passa na validação de mudo. */
    public function test_clone_aceita_audio_com_conteudo(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $seno = $this->gerarWav('sine=frequency=440:sample_rate=44100');

        $this->actingAs($user)->post(route('voices.clone'), [
            'title' => 'Voz audível',
            'visibility' => 'private',
            'engine' => 'fish_speech_v1',
            'voices' => [$seno],
        ])->assertOk();

        $this->assertNotNull(Voice::where('user_id', $user->id)->where('name', 'Voz audível')->first());
    }

    /** WAV real (não fake) gerado pelo ffmpeg com o filtro lavfi indicado. */
    private function gerarWav(string $filtroLavfi): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'fishdub-wav-').'.wav';
        (new Process([
            'ffmpeg', '-y', '-hide_banner', '-loglevel', 'error',
            '-f', 'lavfi', '-t', '2', '-i', $filtroLavfi,
            '-c:a', 'pcm_s16le', $path,
        ]))->setTimeout(60)->mustRun();

        return new UploadedFile($path, 'referencia.wav', 'audio/wav', null, true);
    }
}
