<?php

namespace Tests\Feature;

use App\Jobs\GenerateSongAudio;
use App\Models\Project;
use App\Models\Song;
use App\Models\SongGeneration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Módulo de dublagem de músicas — S0 Fundação: CRUD de canções (filhas de
 * projeto, irmãs dos capítulos) + ciclo completo do registro de geração na
 * coluna de resultados (store 202 pending → status → rename/favoritar →
 * destroy com arquivo → download).
 */
class SongsTest extends TestCase
{
    use RefreshDatabase;

    private function createSong(User $user, string $name = 'Minha música'): Song
    {
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto do dono']);

        $this->actingAs($user)
            ->post(route('projects.songs.store', $project), ['name' => $name])
            ->assertRedirect();

        return Song::query()->where('project_id', $project->id)->firstOrFail();
    }

    public function test_store_cria_cancao_no_projeto_e_redireciona_para_estudio(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto do dono']);

        $this->actingAs($user)
            ->post(route('projects.songs.store', $project), ['name' => 'Abertura 1'])
            ->assertRedirect(route('songs.show', Song::query()->firstOrFail()));

        $song = Song::query()->firstOrFail();
        $this->assertSame('Abertura 1', $song->name);
        $this->assertSame(1, $song->position);
        $this->assertSame('original', $song->active_audio_source);
        $this->assertSame('pending', $song->extract_status);
    }

    public function test_show_entrega_payload_do_estudio(): void
    {
        $user = User::factory()->create();
        $song = $this->createSong($user, 'Abertura 1');

        $this->actingAs($user)
            ->get(route('songs.show', $song))
            ->assertOk()
            ->assertInertia(
                fn (Assert $page) => $page
                    ->component('Songs/Show')
                    ->where('song.name', 'Abertura 1')
                    ->where('song.project.name', 'Projeto do dono')
                    ->has('lines')
                    ->has('generations')
                    ->has('singEngines')
                    ->where('defaultSingEngine', 'yue2')
            );
    }

    public function test_update_renomeia_cancao(): void
    {
        $user = User::factory()->create();
        $song = $this->createSong($user, 'Abertura 1');

        $this->actingAs($user)
            ->patch(route('songs.update', $song), ['name' => 'Encerramento'])
            ->assertRedirect(route('songs.show', $song));

        $this->assertSame('Encerramento', $song->fresh()->name);
    }

    public function test_destroy_apaga_diretorio_do_storage_e_registros(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $song = $this->createSong($user);
        $audioPath = "projects/{$song->project_id}/songs/{$song->id}/geracoes/cover.mp3";
        $generation = SongGeneration::create([
            'song_id' => $song->id,
            'user_id' => $user->id,
            'engine' => 'yue2',
            'status' => 'ready',
            'params' => [],
            'audio_path' => $audioPath,
        ]);
        Storage::disk('public')->put($audioPath, 'MP3-FALSO');

        $this->actingAs($user)
            ->delete(route('songs.destroy', $song))
            ->assertRedirect(route('songs.index'));

        $this->assertSame(0, Song::count());
        $this->assertSame(0, SongGeneration::count());
        Storage::disk('public')->assertMissing($audioPath);
    }

    public function test_generation_ciclo_store_status_update_destroy(): void
    {
        Storage::fake('public');
        Bus::fake([GenerateSongAudio::class]);
        $user = User::factory()->create();
        $song = $this->createSong($user);
        $audioPath = "projects/{$song->project_id}/songs/{$song->id}/geracoes/cover-1.mp3";
        $song->update(['original_audio_path' => "projects/{$song->project_id}/songs/{$song->id}/original/musica.mp3"]);
        $song->lines()->create(['position' => 1, 'lyrics_pt' => 'Primeiro verso']);

        // store: 202 + registro pending com o snapshot completo dos params
        // (defaults vencedores pré-preenchidos — REGRAS §7 do módulo)
        $response = $this->actingAs($user)
            ->postJson(route('songs.generations.store', $song), [
                'params' => ['style' => 'powerful anime opening, pop rock'],
                'hack' => true,
            ])
            ->assertStatus(202)
            ->assertJsonStructure(['generation']);

        $generation = SongGeneration::findOrFail($response->json('generation'));
        $this->assertSame('pending', $generation->status);
        $this->assertSame('yue2', $generation->engine);
        $this->assertSame('powerful anime opening, pop rock', $generation->params['style']);
        $this->assertSame(20261121, $generation->params['seed']);
        $this->assertSame(0.7, $generation->params['temperature']);
        $this->assertSame(1.2, $generation->params['repetition_penalty']);
        // max_duration = duração ativa + 2 s, com piso de 10 s (REGRAS §4)
        $this->assertSame(10, $generation->params['max_duration']);
        // Etapas do plano gravadas no registro (modal de progresso)
        $this->assertSame('preparing', $generation->steps[0]['key']);
        // O style vira o style corrente da canção (painel pré-preenchido)
        $this->assertSame('powerful anime opening, pop rock', $song->fresh()->style);

        // status (polling)
        $this->actingAs($user)
            ->getJson(route('song-generations.status', $generation))
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('engine', 'yue2');

        // rename + favoritar
        $this->actingAs($user)
            ->patchJson(route('song-generations.update', $generation), ['name' => 'Cover vencedor'])
            ->assertOk()
            ->assertJsonPath('generation.name', 'Cover vencedor');
        $this->actingAs($user)
            ->patchJson(route('song-generations.update', $generation), ['is_favorite' => true])
            ->assertOk()
            ->assertJsonPath('generation.is_favorite', true);

        // download sem áudio = 404
        $this->actingAs($user)
            ->get(route('song-generations.download', $generation))
            ->assertNotFound();

        // destroy com arquivo: arquivo sai do disco
        Storage::disk('public')->put($audioPath, 'MP3-FALSO');
        $generation->update(['audio_path' => $audioPath]);
        $this->actingAs($user)
            ->deleteJson(route('song-generations.destroy', $generation))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame(0, SongGeneration::count());
        Storage::disk('public')->assertMissing($audioPath);
    }

    public function test_generation_sem_letra_ou_sem_audio_e_rejeitado(): void
    {
        $user = User::factory()->create();
        $song = $this->createSong($user);

        // Sem áudio original
        $this->actingAs($user)
            ->postJson(route('songs.generations.store', $song), [
                'params' => ['style' => 'pop'],
            ])
            ->assertStatus(422);

        // Com áudio mas sem letra na grade
        $song->update(['original_audio_path' => 'projects/1/songs/1/original/x.mp3']);
        $this->actingAs($user)
            ->postJson(route('songs.generations.store', $song), [
                'params' => ['style' => 'pop'],
            ])
            ->assertStatus(422);
    }

    public function test_outro_usuario_nao_acessa_nem_cria_nem_deleta(): void
    {
        $user = User::factory()->create();
        $song = $this->createSong($user);
        $generation = SongGeneration::create([
            'song_id' => $song->id,
            'user_id' => $user->id,
            'engine' => 'yue2',
            'status' => 'pending',
            'params' => [],
        ]);
        $other = User::factory()->create();

        $this->actingAs($other)->get(route('songs.show', $song))->assertForbidden();
        $this->actingAs($other)->patch(route('songs.update', $song), ['name' => 'X'])->assertForbidden();
        $this->actingAs($other)->delete(route('songs.destroy', $song))->assertForbidden();
        $this->actingAs($other)->postJson(route('songs.generations.store', $song), [])->assertForbidden();
        $this->actingAs($other)->getJson(route('song-generations.status', $generation))->assertForbidden();
        $this->actingAs($other)->deleteJson(route('song-generations.destroy', $generation))->assertForbidden();
        $this->assertSame(1, Song::count());
    }
}
