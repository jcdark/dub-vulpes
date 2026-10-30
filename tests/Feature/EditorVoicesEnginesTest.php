<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\Track;
use App\Models\User;
use App\Models\Voice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Payload `voices[].engines` da tela do Editor: precisa listar IDS de engine
 * ('fish', 'chatterbox', ...) — o modal "Gerar Áudio" filtra locutores e
 * "Outras vozes" por essa lista. Regressão: o array_filter antigo devolvia
 * booleanos (JSON [1]) e `.includes('fish')` nunca casava, esvaziando a
 * lista de locutores em TODAS as engines ao trocar o motor.
 */
class EditorVoicesEnginesTest extends TestCase
{
    use RefreshDatabase;

    public function test_engines_da_voz_sao_ids_de_engine(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);

        $cloud = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Fish',
            'fish_audio_voice_id' => 'fish-model-123',
        ]);
        $local = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Local',
            'reference_audio_path' => 'voices/2/reference.wav',
            'example_text' => 'Texto de exemplo',
        ]);
        // Clonada na nuvem com clipe salvo, SEM a transcrição do clipe: entra
        // nos seletores de drama3/fish_speech (critério do clipe) — na
        // GERAÇÃO o clipe é transcrito sozinho antes de gerar
        $localSemTexto = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Local Sem Transcrição',
            'reference_audio_path' => 'voices/3/reference.wav',
            'example_text' => null,
        ]);

        // Track de áudio vinculada à voz da nuvem: vira "locutor" no modal
        Track::create([
            'chapter_id' => $chapter->id,
            'type' => 'audio',
            'name' => 'Locução',
            'voice_id' => $cloud->id,
        ]);

        $response = $this->actingAs($user)
            ->get(route('editor.show', [$project, $chapter]))
            ->assertOk();

        $voices = collect($response->viewData('page')['props']['voices']);

        // Nenhuma entrada booleana: todas as engines são strings (id da engine)
        $engines = $voices->pluck('engines')->flatten();
        $this->assertGreaterThan(0, $engines->count());
        $engines->each(fn ($engine) => $this->assertIsString($engine));

        $cloudPayload = $voices->firstWhere('id', $cloud->id);
        $this->assertSame(['fish'], $cloudPayload['engines']);

        $localPayload = $voices->firstWhere('id', $local->id);
        $this->assertNotContains('fish', $localPayload['engines']);
        $this->assertContains('chatterbox', $localPayload['engines']);
        // Qwen3-TTS usa o mesmo critério do Chatterbox (clipe de referência)
        $this->assertContains('qwen3', $localPayload['engines']);
        // OmniVoice idem: clonagem zero-shot pelo clipe de referência
        $this->assertContains('omnivoice', $localPayload['engines']);
        $this->assertContains('fish_speech_v1', $localPayload['engines']);
        // fish_speech_v2: engine desabilitada (enabled=false, pendente de
        // desenvolvimento) — não aparece nas engines da voz
        $this->assertNotContains('fish_speech_v2', $localPayload['engines']);
        // Drama-3 usa o MESMO critério do Fish Speech (clipe de referência):
        // voz sem transcrição TAMBÉM entra — a geração transcreve o clipe
        // sozinha antes de gerar (VoiceReferenceTranscriber::ensureForEngine)
        $this->assertContains('drama3', $localPayload['engines']);
        $semTexto = $voices->firstWhere('id', $localSemTexto->id);
        $this->assertContains('drama3', $semTexto['engines']);
        $this->assertContains('fish_speech_v1', $semTexto['engines']);
        // Nuvem (fish) continua exigindo binding/clipe de nuvem
        $this->assertNotContains('fish', $semTexto['engines']);
    }

    public function test_editor_expoe_sts_e_modelos_whisper_baixados(): void
    {
        // Cache de modelos com layout do HF usado pelo WhisperX
        $modelsDir = sys_get_temp_dir().'/fishdub-models-'.uniqid();
        $hub = $modelsDir.'/hub';
        mkdir($hub.'/models--Systran--faster-whisper-medium', 0777, true);
        mkdir($hub.'/models--Systran--faster-whisper-large-v3', 0777, true);
        config(['fishdub.models_dir' => $modelsDir]);

        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);

        $response = $this->actingAs($user)
            ->get(route('editor.show', [$project, $chapter]))
            ->assertOk();

        $props = $response->viewData('page')['props'];

        // Modelos já baixados (ordem fixa small, medium, large-v3)
        $this->assertSame(['medium', 'large-v3'], $props['downloadedWhisperModels']);

        // Labels STS para o modal de passos TTS → STS
        $stsIds = collect($props['stsEngines'])->pluck('id');
        $this->assertContains('chatterbox_vc', $stsIds);
        $this->assertIsString($props['stsDefault']);

        // Sem cache de modelos: lista vazia
        config(['fishdub.models_dir' => sys_get_temp_dir().'/fishdub-models-inexistente']);
        $props2 = $this->actingAs($user)
            ->get(route('editor.show', [$project, $chapter]))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertSame([], $props2['downloadedWhisperModels']);
    }
}
