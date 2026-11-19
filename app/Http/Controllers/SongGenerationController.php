<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateSongAudio;
use App\Models\Song;
use App\Models\SongGeneration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gerações de uma canção (coluna de resultados do estúdio). S0 entrega o
 * ciclo completo do registro (store 202 pending → status polling →
 * rename/favoritar → destroy/download); o corpo do job de geração entra na
 * S3 (GenerateSongAudio — YuE2) e a rota "voz do sistema" na S7.
 */
class SongGenerationController extends Controller
{
    public function index(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        return response()->json([
            'generations' => $this->payload($song),
        ]);
    }

    /**
     * Dispara a geração YuE2 (S3): valida os params com os ranges vencedores
     * do skill /cover (REGRAS §7 do módulo), cria o registro pending com o
     * snapshot completo e despacha GenerateSongAudio.
     */
    public function store(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        abort_unless((bool) $song->activeAudioPath(), 422, 'Faça o upload do áudio da canção antes de gerar.');
        abort_unless($song->hasAnyLyrics(), 422, 'Escreva a letra na grade antes de gerar.');

        $validated = $request->validate([
            'engine' => ['nullable', 'string', Rule::in(array_keys((array) config('engines.sing', [])))],
            'params.style' => ['required', 'string', 'max:2000'],
            'params.seed' => ['nullable', 'integer', 'min:0'],
            'params.mode' => ['nullable', 'string', Rule::in(['melody', 'full'])],
            'params.temperature' => ['nullable', 'numeric', 'min:0.1', 'max:2'],
            'params.top_p' => ['nullable', 'numeric', 'min:0.05', 'max:1'],
            'params.top_k' => ['nullable', 'integer', 'min:1', 'max:200'],
            'params.repetition_penalty' => ['nullable', 'numeric', 'min:1', 'max:2'],
            'params.steps' => ['nullable', 'integer', 'min:4', 'max:150'],
            'params.cfg' => ['nullable', 'numeric', 'min:1', 'max:12'],
            'params.sampler' => ['nullable', 'string', Rule::in(['dpm_2', 'euler', 'euler_ancestral', 'heun', 'lms', 'ddim', 'uni_pc'])],
            'params.scheduler' => ['nullable', 'string', Rule::in(['sgm_uniform', 'simple', 'normal', 'karras', 'beta'])],
            'params.use_score' => ['nullable', 'boolean'],
        ], [
            'params.style.required' => 'O style é obrigatório (ex.: "powerful anime opening, pop rock").',
        ]);

        $params = $validated['params'] ?? [];
        $params['seed'] = (int) ($params['seed'] ?? 20261121);
        $params['mode'] = (string) ($params['mode'] ?? 'melody');
        $params['temperature'] = (float) ($params['temperature'] ?? 0.7);
        $params['top_p'] = (float) ($params['top_p'] ?? 0.85);
        $params['top_k'] = (int) ($params['top_k'] ?? 50);
        $params['repetition_penalty'] = (float) ($params['repetition_penalty'] ?? 1.2);
        $params['steps'] = (int) ($params['steps'] ?? 32);
        $params['cfg'] = (float) ($params['cfg'] ?? 1.0);
        $params['sampler'] = (string) ($params['sampler'] ?? 'dpm_2');
        $params['scheduler'] = (string) ($params['scheduler'] ?? 'sgm_uniform');
        $params['use_score'] = (bool) ($params['use_score'] ?? false)
            && $song->score_abc_path !== null;

        // max_duration = duração do áudio ativo + 2 s (REGRAS §4 do módulo;
        // o stem vocal tem praticamente a mesma duração do original)
        $activeDuration = (float) ($song->original_duration_seconds ?? 0);
        $params['max_duration'] = min(900, max(10, $activeDuration + 2));

        // Persiste o último conjunto usado (painel pré-preenchido na volta)
        $song->update(['style' => $params['style'], 'last_params' => $params]);

        $generation = $song->generations()->create([
            'user_id' => $request->user()->id,
            'engine' => $validated['engine'] ?? (string) config('engines.defaults.sing', 'yue2'),
            'status' => 'pending',
            'params' => $params,
            'steps' => GenerateSongAudio::plan(),
        ]);

        GenerateSongAudio::dispatch($generation);

        return response()->json(['generation' => $generation->id], 202);
    }

    public function status(Request $request, SongGeneration $generation): JsonResponse
    {
        $this->authorizeGeneration($generation, $request);

        return response()->json([
            'id' => $generation->id,
            'status' => $generation->status,
            'stage' => $generation->stage,
            'steps' => $generation->plannedSteps(),
            'engine' => $generation->engine,
            'name' => $generation->name,
            'duration_seconds' => $generation->duration_seconds,
            'is_favorite' => $generation->is_favorite,
            'error' => $generation->error,
            'warning' => $generation->warning,
            'audio_url' => $generation->audioUrl(),
        ]);
    }

    public function update(Request $request, SongGeneration $generation): JsonResponse
    {
        $this->authorizeGeneration($generation, $request);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'is_favorite' => ['nullable', 'boolean'],
        ]);

        // Renomear move o ARQUIVO no disco junto com o registro (GUIA §13)
        if (array_key_exists('name', $validated) && $validated['name'] !== null) {
            if ($generation->audio_path && Storage::disk('public')->exists($generation->audio_path)) {
                $extension = strtolower(pathinfo($generation->audio_path, PATHINFO_EXTENSION) ?: 'mp3');
                $newPath = dirname($generation->audio_path).'/'
                    .Str::slug($validated['name']).'-'.$generation->id.'.'.$extension;
                Storage::disk('public')->move($generation->audio_path, $newPath);
                $generation->audio_path = $newPath;
            }
            $generation->name = $validated['name'];
        }

        if (array_key_exists('is_favorite', $validated)) {
            $generation->is_favorite = (bool) $validated['is_favorite'];
        }

        $generation->save();

        return response()->json([
            'generation' => [
                'id' => $generation->id,
                'name' => $generation->name,
                'is_favorite' => $generation->is_favorite,
                'audio_url' => $generation->audioUrl(),
            ],
        ]);
    }

    public function destroy(Request $request, SongGeneration $generation): JsonResponse
    {
        $this->authorizeGeneration($generation, $request);

        $disk = Storage::disk('public');
        foreach ([$generation->audio_path, $generation->lyrics_txt_path, $generation->abc_path] as $path) {
            if ($path && $disk->exists($path)) {
                $disk->delete($path);
            }
        }

        $generation->delete();

        return response()->json(['ok' => true]);
    }

    public function download(Request $request, SongGeneration $generation): StreamedResponse
    {
        $this->authorizeGeneration($generation, $request);

        abort_unless($generation->audio_path && Storage::disk('public')->exists($generation->audio_path), 404);

        $filename = ($generation->name ?? 'cover').'.mp3';

        return Storage::disk('public')->download($generation->audio_path, $filename);
    }

    /** Lista ordenada da coluna (favoritos primeiro, recentes em seguida). */
    private function payload(Song $song): array
    {
        return $song->generations()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->sortByDesc('is_favorite')
            ->values()
            ->map(fn (SongGeneration $generation) => [
                'id' => $generation->id,
                'engine' => $generation->engine,
                'status' => $generation->status,
                'name' => $generation->name,
                'duration_seconds' => $generation->duration_seconds,
                'is_favorite' => $generation->is_favorite,
                'audio_url' => $generation->audioUrl(),
                'created_at' => $generation->created_at?->toISOString(),
            ])
            ->all();
    }

    private function authorizeSong(Song $song): void
    {
        $song->loadMissing('project');
        abort_unless($song->project->user_id === auth()->id(), 403);
    }

    private function authorizeGeneration(SongGeneration $generation, Request $request): void
    {
        $generation->loadMissing(['song.project']);
        abort_unless($generation->song->project->user_id === $request->user()->id, 403);
    }
}
