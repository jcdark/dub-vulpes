<?php

namespace Tests\Feature;

use App\Jobs\ExtractSongVocals;
use App\Jobs\GenerateSongAudio;
use App\Jobs\GenerateSongScore;
use App\Jobs\SingSongWithSystemVoice;
use App\Models\Project;
use App\Models\Song;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Módulo de músicas — S1 (áudio + extração de vocal), S2 (grade de letra),
 * S3 (geração YuE2 — disparo), S4 (partitura ABC), S7 (voz do sistema
 * canta) e S0.5 (card YuE2/ComfyUI na tela Engines). Os jobs que tocam GPU
 * são FAKED (Bus::fake) — os testes cobrem o contrato HTTP e a máquina de
 * estados; o conteúdo dos jobs é verificado na máquina do dono (S6).
 */
class SongsModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Song $song;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $project = Project::create(['user_id' => $this->user->id, 'name' => 'Projeto do dono']);
        $this->song = $project->songs()->create(['name' => 'Abertura', 'position' => 1]);
    }

    /** WAV real (16 kHz mono s16) — ffprobe/ffmpeg medem de verdade. */
    private function wavFile(): UploadedFile
    {
        $period = pack('v', 2000).(str_repeat(pack('v', -2000), 16).str_repeat(pack('v', 2000), 16));
        $data = str_repeat($period, 750);
        $bytes = 'RIFF'
            .pack('V', 36 + strlen($data))
            .'WAVEfmt '
            .pack('V', 16)
            .pack('v', 1)
            .pack('v', 1)
            .pack('V', 16000)
            .pack('V', 32000)
            .pack('v', 2)
            .pack('v', 16)
            .'data'
            .pack('V', strlen($data))
            .$data;

        $path = storage_path('app/tmp/test-song-'.uniqid('', true).'.wav');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'musica.wav', 'audio/wav', null, true);
    }

    /*
     |----------------------------------------------------------------------
     | S1 — áudio + extração
     |----------------------------------------------------------------------
     */

    public function test_upload_grava_original_com_duracao_e_toca(): void
    {
        Storage::fake('public');

        $this->actingAs($this->user)
            ->post(route('songs.audio.store', $this->song), ['audio' => $this->wavFile()])
            ->assertOk()
            ->assertJsonPath('long_duration', false);

        $this->song->refresh();
        $this->assertNotNull($this->song->original_audio_path);
        $this->assertStringContainsString('/original/', $this->song->original_audio_path);
        $this->assertGreaterThan(0, $this->song->original_duration_seconds);
        Storage::disk('public')->assertExists($this->song->original_audio_path);
    }

    public function test_upload_invalido_e_rejeitado(): void
    {
        Storage::fake('public');

        $this->actingAs($this->user)
            ->post(route('songs.audio.store', $this->song), [
                'audio' => UploadedFile::fake()->create('notas.txt', 5, 'text/plain'),
            ])
            ->assertSessionHasErrors('audio');
    }

    public function test_upload_marcado_com_longa_duracao_acima_de_6_min(): void
    {
        Storage::fake('public');

        // Aviso de duração (REGRAS §7): > ~6 min flag long_duration
        $this->app->instance(\App\Services\AudioProbe::class, new class extends \App\Services\AudioProbe {
            public function duration(string $absolutePath): float
            {
                return 420.0;
            }
        });

        $this->actingAs($this->user)
            ->post(route('songs.audio.store', $this->song), ['audio' => $this->wavFile()])
            ->assertOk()
            ->assertJsonPath('long_duration', true);
    }

    public function test_style_presets_salva_e_remove(): void
    {
        $this->actingAs($this->user)
            ->postJson(route('songs.style-presets.store'), [
                'name' => 'Meu estilo',
                'style' => 'retro synthwave anime insert song',
            ])
            ->assertOk()
            ->assertJsonCount(1, 'presets');

        $this->actingAs($this->user)
            ->deleteJson(route('songs.style-presets.destroy', 0))
            ->assertOk()
            ->assertJsonCount(0, 'presets');

        $this->actingAs($this->user)
            ->deleteJson(route('songs.style-presets.destroy', 0))
            ->assertStatus(404);
    }

    public function test_extract_vocals_despacha_job_e_trava_duplicado(): void
    {
        Storage::fake('public');
        $this->song->update(['original_audio_path' => 'projects/1/songs/1/original/m.mp3']);
        Bus::fake([ExtractSongVocals::class, GenerateSongAudio::class, GenerateSongScore::class, SingSongWithSystemVoice::class]);

        $this->actingAs($this->user)
            ->postJson(route('songs.extract', $this->song))
            ->assertOk()
            ->assertJsonPath('extract_status', 'processing');

        // processing de novo = 409 (guarda da rota)
        $this->song->refresh();
        $this->actingAs($this->user)
            ->postJson(route('songs.extract', $this->song))
            ->assertStatus(409);
    }

    public function test_status_entrega_estado_do_audio(): void
    {
        Storage::fake('public');
        $this->song->update(['original_audio_path' => 'projects/1/songs/1/original/m.mp3']);

        $this->actingAs($this->user)
            ->getJson(route('songs.status', $this->song))
            ->assertOk()
            ->assertJsonPath('extract_status', 'pending')
            ->assertJsonPath('score_status', 'pending');
    }

    public function test_active_audio_bloqueia_vocal_sem_extracao(): void
    {
        $this->actingAs($this->user)
            ->patchJson(route('songs.active-audio', $this->song), ['source' => 'vocal'])
            ->assertStatus(422);

        $this->song->update(['extract_status' => 'ready', 'vocal_audio_path' => 'stems/vocal.wav']);
        $this->actingAs($this->user)
            ->patchJson(route('songs.active-audio', $this->song), ['source' => 'vocal'])
            ->assertOk()
            ->assertJsonPath('active_audio_source', 'vocal');
        $this->assertSame('vocal', $this->song->fresh()->active_audio_source);
    }

    /*
     |----------------------------------------------------------------------
     | S2 — grade de letra
     |----------------------------------------------------------------------
     */

    public function test_lines_grava_em_lote_e_recarrega_fiel(): void
    {
        $this->actingAs($this->user)
            ->putJson(route('songs.lines.update', $this->song), [
                'lines' => [
                    ['romaji' => 'Ne, ima', 'lyrics_pt' => 'Né, agora', 'section_tag' => 'verse'],
                    ['romaji' => 'Kaze', 'lyrics_pt' => 'Vento / sopro', 'section_tag' => 'chorus'],
                    ['romaji' => '', 'lyrics_pt' => 'Fim', 'section_tag' => 'outro'],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(3, 'lines');

        $lines = $this->song->lines()->get();
        $this->assertSame(1, $lines[0]->position);
        $this->assertSame('verse', $lines[0]->section_tag);
        $this->assertSame(3, $lines[2]->position);
    }

    public function test_lyrics_preview_reflete_tags_e_quebra_de_linha(): void
    {
        $this->song->lines()->createMany([
            ['position' => 1, 'lyrics_pt' => 'Né, agora, por que foi que a gente brotou?', 'section_tag' => 'verse'],
            ['position' => 2, 'lyrics_pt' => 'Vento / sopro', 'section_tag' => 'chorus'],
        ]);

        $this->actingAs($this->user)
            ->getJson(route('songs.lyrics-preview', $this->song))
            ->assertOk()
            ->assertJsonPath('line_count', 5);

        $text = $this->actingAs($this->user)
            ->getJson(route('songs.lyrics-preview', $this->song))
            ->json('text');

        $this->assertSame(
            "[verse]\nNé, agora, por que foi que a gente brotou?\n[chorus]\nVento\nsopro",
            $text,
        );
    }

    /*
     |----------------------------------------------------------------------
     | S3 — geração YuE2 (disparo)
     |----------------------------------------------------------------------
     */

    public function test_generations_store_despacha_generate_song_audio(): void
    {
        Storage::fake('public');
        $this->song->update([
            'original_audio_path' => 'projects/1/songs/1/original/m.mp3',
            'original_duration_seconds' => 90,
        ]);
        $this->song->lines()->create(['position' => 1, 'lyrics_pt' => 'Verso']);
        Bus::fake([GenerateSongAudio::class]);

        $this->actingAs($this->user)
            ->postJson(route('songs.generations.store', $this->song), [
                'params' => ['style' => 'powerful anime opening, pop rock', 'seed' => 777],
            ])
            ->assertStatus(202);

        Bus::assertDispatched(GenerateSongAudio::class);
    }

    /*
     |----------------------------------------------------------------------
     | S4 — partitura
     |----------------------------------------------------------------------
     */

    public function test_score_lyrics_aceita_so_linhas_w_e_rejeita_notas(): void
    {
        Storage::fake('public');
        $abc = "X:1\nT:partitura\nM:4/4\nK:C\nVocal\nCDEF GABc\nw: la la la la\nIns\nCDEF\nw: hum hum\n";
        $path = "projects/{$this->song->project_id}/songs/{$this->song->id}/score/partitura.abc";
        Storage::disk('public')->put($path, $abc);
        $this->song->update(['score_abc_path' => $path, 'score_source' => 'sheetsage', 'score_status' => 'ready']);

        // Só w: mudou → ok
        $edited = str_replace('w: la la la la', 'w: lalala lalala', $abc);
        $this->actingAs($this->user)
            ->putJson(route('songs.score.lyrics', $this->song), ['abc' => $edited])
            ->assertOk();
        $this->assertStringContainsString('w: lalala lalala', Storage::disk('public')->get($path));

        // Linha de nota alterada → rejeitada
        $tampered = str_replace('CDEF GABc', 'CDEF GABd', $edited);
        $this->actingAs($this->user)
            ->putJson(route('songs.score.lyrics', $this->song), ['abc' => $tampered])
            ->assertStatus(422);
    }

    public function test_score_store_despacha_job(): void
    {
        Storage::fake('public');
        $this->song->update(['original_audio_path' => 'projects/1/songs/1/original/m.mp3']);
        Bus::fake([GenerateSongScore::class]);

        $this->actingAs($this->user)
            ->postJson(route('songs.score.store', $this->song))
            ->assertOk()
            ->assertJsonPath('score_status', 'processing');

        // processing de novo = 409 (duplo clique)
        $this->actingAs($this->user)
            ->postJson(route('songs.score.store', $this->song))
            ->assertStatus(409);

        Bus::assertDispatched(GenerateSongScore::class);
    }

    public function test_score_show_e_download(): void
    {
        Storage::fake('public');
        $path = "projects/{$this->song->project_id}/songs/{$this->song->id}/score/partitura.abc";
        Storage::disk('public')->put($path, "X:1\nw: teste\n");
        $this->song->update(['score_abc_path' => $path, 'score_source' => 'sheetsage', 'score_status' => 'ready']);

        $this->actingAs($this->user)
            ->getJson(route('songs.score.show', $this->song))
            ->assertOk()
            ->assertJsonPath('score_source', 'sheetsage')
            ->assertJsonPath('score_status', 'ready');

        $this->actingAs($this->user)
            ->get(route('songs.score.download', $this->song))
            ->assertOk();
    }

    /*
     |----------------------------------------------------------------------
     | S7 — voz do sistema canta
     |----------------------------------------------------------------------
     */

    public function test_sing_cria_generation_system_voice_com_knobs_sanitizados(): void
    {
        Storage::fake('public');
        Bus::fake([SingSongWithSystemVoice::class]);

        // Voz local com clipe de referência REAL no disco (o controller faz is_file)
        $voice = \App\Models\Voice::create([
            'user_id' => $this->user->id,
            'name' => 'Voz Cantora',
            'reference_audio_path' => 'voices/cantora/ref.wav',
        ]);
        Storage::disk('public')->put($voice->reference_audio_path, 'RIFF....');

        $this->actingAs($this->user)
            ->postJson(route('songs.sing', $this->song), [
                'voice_id' => $voice->id,
                'sts_engine' => 'chatterbox_vc',
                'knobs' => ['n_cfm_timesteps' => 30, 'chave_fora_do_schema' => 99],
                'vocal_volume' => 1.5,
                'instrumental_volume' => 0.8,
            ])
            ->assertStatus(202)
            ->assertJsonStructure(['generation']);

        $generation = \App\Models\SongGeneration::query()->firstOrFail();
        $this->assertSame('system_voice', $generation->engine);
        $this->assertSame('chatterbox_vc', $generation->params['sts_engine']);
        $this->assertSame(30, $generation->params['knobs']['n_cfm_timesteps']);
        // Knob fora do schema é descartado (sanitizeFor)
        $this->assertArrayNotHasKey('chave_fora_do_schema', $generation->params['knobs']);
        $this->assertSame(1.5, $generation->params['vocal_volume']);

        Bus::assertDispatched(SingSongWithSystemVoice::class);
    }

    public function test_sing_exige_voz_e_rejeita_fora_do_range(): void
    {
        $this->actingAs($this->user)
            ->postJson(route('songs.sing', $this->song), [
                'sts_engine' => 'chatterbox_vc',
            ])
            ->assertStatus(422); // sem voz nenhuma

        $this->actingAs($this->user)
            ->postJson(route('songs.sing', $this->song), [
                'voice_id' => 999,
                'sts_engine' => 'chatterbox_vc',
                'vocal_volume' => 5,
            ])
            ->assertStatus(422); // volume fora do range (0–2)
    }

    /*
     |----------------------------------------------------------------------
     | S0.5 — card YuE2/ComfyUI na tela Engines
     |----------------------------------------------------------------------
     */

    public function test_engines_page_exibe_categoria_sing(): void
    {
        $this->actingAs($this->user)
            ->get(route('settings.engines'))
            ->assertOk()
            ->assertInertia(
                fn (Assert $page) => $page
                    ->component('Settings/Engines')
                    ->has('singEngines', 1)
                    ->where('singEngines.0.id', 'yue2')
                    ->where('singDefault', 'yue2'),
            );
    }

    public function test_comfyui_status_endpoint(): void
    {
        // Config apontando para um dir inexistente: presente=false
        config(['fishdub.comfyui.dir' => 'C:/nao-existe-comfyui']);
        config(['fishdub.comfyui.python' => 'C:/nao-existe-comfyui/.venv/Scripts/python.exe']);
        config(['fishdub.comfyui.model_paths' => 'C:/nao-existe-comfyui/extra_model_paths.yaml']);

        $this->actingAs($this->user)
            ->getJson(route('settings.engines.comfyui.status'))
            ->assertOk()
            ->assertJsonPath('present', false)
            ->assertJsonPath('models_installed', false);
    }

    public function test_manual_install_yue2_bloqueia_sem_spawn(): void
    {
        // Em testes o supervisor nunca spawn → 'blocked'
        $this->actingAs($this->user)
            ->postJson(route('settings.engines.manual-install.start'), ['engine' => 'yue2'])
            ->assertOk()
            ->assertJsonPath('status', 'blocked');

        $this->actingAs($this->user)
            ->postJson(route('settings.engines.manual-install.start'), ['engine' => 'desconhecido'])
            ->assertStatus(404);
    }
}
