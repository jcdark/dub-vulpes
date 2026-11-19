<?php

namespace App\Http\Controllers;

use App\Jobs\ExtractSongVocals;
use App\Jobs\GenerateSongScore;
use App\Jobs\SingSongWithSystemVoice;
use App\Models\Project;
use App\Models\ReferenceVoice;
use App\Models\Song;
use App\Models\SongGeneration;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\Music\LyricsBuilder;
use App\Services\SettingsRepository;
use App\Services\Sts\StsManager;
use App\Services\Sts\StsParams;
use App\Support\EnginePaths;
use App\Support\SettingKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Módulo de Dublagem de Músicas (covers) — docs/MODULO_MUSICAS. A canção é
 * entidade própria, filha de projeto, irmã dos capítulos; NADA aqui toca no
 * pipeline de dublagem (REGRAS §1). Regiões do estúdio: áudio (upload +
 * extração de vocal), grade de letra, partitura, geração YuE2 e a rota
 * "voz do sistema canta" (STS sobre o stem vocal — S7).
 */
class SongController extends Controller
{
    public function index(): Response
    {
        $songs = Song::query()
            ->whereHas('project', fn ($query) => $query->where('user_id', auth()->id()))
            ->with(['project:id,name', 'latestGeneration:id,song_id,engine,status,duration_seconds,created_at'])
            ->orderByDesc('updated_at')
            ->get(['id', 'project_id', 'name', 'original_duration_seconds', 'extract_status', 'active_audio_source', 'updated_at'])
            ->map(fn (Song $song) => [
                'id' => $song->id,
                'project_id' => $song->project_id,
                'project_name' => $song->project->name,
                'name' => $song->name,
                'extract_status' => $song->extract_status,
                'original_duration_seconds' => $song->original_duration_seconds,
                'updated_at' => $song->updated_at?->toISOString(),
                'latest_generation' => $song->latestGeneration ? [
                    'status' => $song->latestGeneration->status,
                    'engine' => $song->latestGeneration->engine,
                    'duration_seconds' => $song->latestGeneration->duration_seconds,
                ] : null,
            ]);

        $projects = Project::where('user_id', auth()->id())
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Songs/Index', [
            'songs' => $songs,
            'projects' => $projects,
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        abort_unless($project->user_id === auth()->id(), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $song = $project->songs()->create([
            'name' => $validated['name'],
            'position' => ((int) $project->songs()->max('position')) + 1,
        ]);

        return redirect()->route('songs.show', $song);
    }

    public function show(Request $request, Song $song): Response
    {
        $song->load(['project:id,user_id,name', 'lines']);
        abort_unless($song->project->user_id === auth()->id(), 403);

        // Coluna de resultados: criados mais recentes primeiro, favoritos no
        // topo (sort estável do PHP 8+ preserva a ordem dentro de cada grupo)
        $generations = $song->generations()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->sortByDesc('is_favorite')
            ->values();

        // Categoria Sing (config/engines.php): hoje só o YuE2 — a categoria
        // já nasce preparada para uma segunda engine selecionável no futuro
        // (ex.: ACE-Step, decisão do dono em 19/11/2026)
        $singEngines = collect(config('engines.sing', []))
            ->filter(fn ($config) => ($config['enabled'] ?? true) !== false)
            ->map(fn ($config, $id) => ['id' => (string) $id, 'label' => (string) ($config['label'] ?? $id)])
            ->values();

        return Inertia::render('Songs/Show', [
            'song' => $this->payload($song),
            'lines' => $song->lines->map(
                fn ($line) => $line->only(['id', 'position', 'romaji', 'lyrics_pt', 'section_tag']),
            ),
            'generations' => $generations->map(fn (SongGeneration $generation) => $this->generationPayload($generation)),
            'singEngines' => $singEngines,
            'defaultSingEngine' => (string) config('engines.defaults.sing', 'yue2'),
            // Rota "voz do sistema canta" (S7): vozes elegíveis + knobs STS
            'singingOptions' => $this->singingOptions($request),
            'stylePresets' => $this->stylePresets($request),
        ]);
    }

    public function update(Request $request, Song $song): RedirectResponse
    {
        $song->load('project');
        abort_unless($song->project->user_id === auth()->id(), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $song->update(['name' => $validated['name']]);

        return redirect()->route('songs.show', $song);
    }

    public function destroy(Song $song): RedirectResponse
    {
        $song->load('project');
        abort_unless($song->project->user_id === auth()->id(), 403);

        // Todos os arquivos da canção (original, stems, letra, score,
        // gerações) vivem sob o mesmo diretório no disco public
        Storage::disk('public')->deleteDirectory(
            "projects/{$song->project_id}/songs/{$song->id}",
        );

        $song->delete(); // cascade apaga lines e generations

        return redirect()->route('songs.index');
    }

    /*
     |----------------------------------------------------------------------
     | S1 — Áudio original + extração de vocal
     |----------------------------------------------------------------------
     */

    /** Upload do áudio original (mp3/wav/flac/m4a/ogg) com duração via ffprobe. */
    public function storeAudio(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        $validated = $request->validate([
            'audio' => ['required', 'file', 'mimes:mp3,wav,flac,m4a,ogg', 'max:512000'],
        ]);

        $duration = app(AudioProbe::class)->duration($validated['audio']->getRealPath());
        if ($duration <= 0) {
            abort(422, 'Não consegui ler a duração do arquivo — confira se é um áudio válido.');
        }

        // Um único original por canção: substitui (o antigo sai do disco)
        $disk = Storage::disk('public');
        $slug = Str::slug(pathinfo($validated['audio']->getClientOriginalName() ?: 'audio', PATHINFO_FILENAME)) ?: 'audio';
        $extension = strtolower($validated['audio']->getClientOriginalExtension() ?: 'mp3');
        $path = "projects/{$song->project_id}/songs/{$song->id}/original/{$slug}.{$extension}";

        if ($song->original_audio_path && $song->original_audio_path !== $path && $disk->exists($song->original_audio_path)) {
            $disk->delete($song->original_audio_path);
        }

        $disk->putFileAs(dirname($path), $validated['audio'], basename($path));

        // Trocar o original invalida os stems antigos (viriam de outra mídia)
        if ($song->original_audio_path && $song->original_audio_path !== $path) {
            foreach ([$song->vocal_audio_path, $song->instrumental_audio_path] as $stem) {
                if ($stem && $disk->exists($stem)) {
                    $disk->delete($stem);
                }
            }
            $song->forceFill([
                'extract_status' => 'pending',
                'extract_error' => null,
                'extracted_at' => null,
                'vocal_audio_path' => null,
                'instrumental_audio_path' => null,
                'active_audio_source' => 'original',
            ]);
        }

        $song->forceFill([
            'original_audio_path' => $path,
            'original_duration_seconds' => round($duration, 3),
        ])->save();

        return response()->json([
            'audio_path' => $path,
            'audio_url' => asset('storage/'.$path),
            'duration_seconds' => round($duration, 3),
            // Aviso de duração (REGRAS §7 do módulo: > ~6 min provavelmente é
            // episódio/compilação — o front confirma antes da extração)
            'long_duration' => $duration > 360,
        ]);
    }

    /** Dispara a extração de vocal (Demucs two-stems) na fila. */
    public function extractVocals(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        abort_unless((bool) $song->original_audio_path, 422, 'Faça o upload do áudio original antes de extrair o vocal.');
        abort_unless($song->extract_status !== 'processing', 409, 'A extração já está em andamento.');

        // processing desde o dispatch (o job confirma/renova) — evita duplo
        // clique enfileirando duas extrações
        $song->update(['extract_status' => 'processing', 'extract_error' => null]);
        ExtractSongVocals::dispatch($song);

        return response()->json(['extract_status' => 'processing']);
    }

    /** Polling da extração (e do estado geral do áudio da canção). */
    public function extractionStatus(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        return response()->json([
            'extract_status' => $song->extract_status,
            'extract_error' => $song->extract_error,
            'original_duration_seconds' => $song->original_duration_seconds,
            'vocal_url' => $song->vocal_audio_path ? asset('storage/'.$song->vocal_audio_path) : null,
            'instrumental_url' => $song->instrumental_audio_path ? asset('storage/'.$song->instrumental_audio_path) : null,
            'active_audio_source' => $song->active_audio_source,
            'score_status' => $song->score_status,
            'score_error' => $song->score_error,
        ]);
    }

    /** Áudio ATIVO da canção (original × vocal) — usado na geração/partitura. */
    public function updateActiveAudio(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        $validated = $request->validate([
            'source' => ['required', 'string', Rule::in(['original', 'vocal'])],
        ]);

        if ($validated['source'] === 'vocal') {
            abort_unless($song->extract_status === 'ready', 422, 'Extraia o vocal antes de usá-lo como áudio ativo.');
        }

        $song->update(['active_audio_source' => $validated['source']]);

        return response()->json(['active_audio_source' => $song->active_audio_source]);
    }

    /*
     |----------------------------------------------------------------------
     | S2 — Grade de letra (Romaji | pt-BR)
     |----------------------------------------------------------------------
     */

    /** Gravação em lote do grid (uma linha = um verso). */
    public function updateLines(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        $validated = $request->validate([
            'lines' => ['present', 'array'],
            'lines.*.romaji' => ['nullable', 'string'],
            'lines.*.lyrics_pt' => ['required', 'string'],
            'lines.*.section_tag' => ['nullable', 'string', Rule::in(['verse', 'pre-chorus', 'chorus', 'bridge', 'outro'])],
            'lines.*.moras' => ['nullable', 'integer', 'min:0'],
            'lines.*.syllables' => ['nullable', 'integer', 'min:0'],
        ]);

        $lines = $validated['lines'];

        // A canção inteira é substituída numa transação (ordem = índice)
        \Illuminate\Support\Facades\DB::transaction(function () use ($song, $lines): void {
            $song->lines()->delete();

            foreach (array_values($lines) as $index => $entry) {
                $song->lines()->create([
                    'position' => $index + 1,
                    'romaji' => $entry['romaji'] ?? null,
                    'lyrics_pt' => $entry['lyrics_pt'],
                    'section_tag' => $entry['section_tag'] ?? null,
                    'moras' => $entry['moras'] ?? null,
                    'syllables' => $entry['syllables'] ?? null,
                ]);
            }
        });

        return response()->json([
            'lines' => $song->lines()->get()
                ->map(fn ($line) => $line->only(['id', 'position', 'romaji', 'lyrics_pt', 'section_tag'])),
        ]);
    }

    /** Preview do letra_ptbr.txt que entrará no node 5 (tags + quebras `/`). */
    public function lyricsPreview(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        $text = app(LyricsBuilder::class)->build($song);

        return response()->json([
            'text' => $text,
            'line_count' => substr_count($text, "\n") + 1,
        ]);
    }

    /*
     |----------------------------------------------------------------------
     | S4 — Partitura ABC
     |----------------------------------------------------------------------
     */

    /** Dispara a geração da partitura (SheetSage2, sub-workflow nodes 1-4). */
    public function storeScore(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        abort_unless((bool) $song->activeAudioPath(), 422, 'Faça o upload do áudio antes de gerar a partitura.');
        abort_unless($song->score_status !== 'processing', 409, 'A partitura já está em andamento.');

        // processing desde o dispatch (o job confirma) — evita duplo clique
        $song->update(['score_status' => 'processing', 'score_error' => null]);
        GenerateSongScore::dispatch($song);

        return response()->json(['score_status' => 'processing']);
    }

    /** Conteúdo atual do .abc (visualizador com w: editáveis). */
    public function showScore(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        $abc = $song->score_abc_path && Storage::disk('public')->exists($song->score_abc_path)
            ? (string) Storage::disk('public')->get($song->score_abc_path)
            : null;

        return response()->json([
            'abc' => $abc,
            'score_source' => $song->score_source,
            'score_status' => $song->score_status,
            'score_error' => $song->score_error,
        ]);
    }

    /** Grava de volta o .abc validando que SÓ as linhas de letra (w:) mudaram. */
    public function updateScoreLyrics(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        abort_unless($song->score_abc_path && Storage::disk('public')->exists($song->score_abc_path), 404, 'A canção não tem partitura salva.');

        $validated = $request->validate([
            'abc' => ['required', 'string'],
        ]);

        $saved = (string) Storage::disk('public')->get($song->score_abc_path);
        $submitted = str_replace("\r\n", "\n", $validated['abc']);
        $saved = str_replace("\r\n", "\n", $saved);

        // O middleware global TrimStrings tira quebras de CONTORNO do corpo
        // JSON — normalizar antes de comparar (linhas internas preservadas)
        $submittedLines = explode("\n", rtrim($submitted, "\n"));
        $savedLines = explode("\n", rtrim($saved, "\n"));

        // Regra do dono (GUIA §7): notas READ-ONLY — só linhas w: mudam
        if (count($submittedLines) !== count($savedLines)) {
            abort(422, 'A partitura editada não tem o mesmo número de linhas do arquivo salvo — só as linhas de letra (w:) podem mudar.');
        }

        foreach ($savedLines as $index => $savedLine) {
            if ($submittedLines[$index] === $savedLine) {
                continue;
            }

            $isLyricLine = str_starts_with(trim($savedLine), 'w:');
            if (! $isLyricLine) {
                abort(422, 'Linha '.($index + 1).' altera notas (somente linhas "w:" de letra podem ser editadas).');
            }
        }

        Storage::disk('public')->put($song->score_abc_path, $submitted);

        return response()->json(['ok' => true]);
    }

    public function downloadScore(Request $request, Song $song): StreamedResponse
    {
        $this->authorizeSong($song);

        abort_unless($song->score_abc_path && Storage::disk('public')->exists($song->score_abc_path), 404);

        return Storage::disk('public')->download($song->score_abc_path, Str::slug($song->name).'.abc');
    }

    /*
     |----------------------------------------------------------------------
     | S7 — Voz do sistema canta (STS sobre o stem vocal + mix)
     |----------------------------------------------------------------------
     */

    /**
     * Cria a geração "system_voice" e despacha SingSongWithSystemVoice: o
     * vocal extraído convertido para o timbre de uma voz do app + mix com o
     * instrumental (REGRAS §4 do módulo).
     */
    public function sing(Request $request, Song $song): JsonResponse
    {
        $this->authorizeSong($song);

        $stsEngines = array_keys((array) config('engines.sts', []));
        $validated = $request->validate([
            'voice_id' => ['nullable', 'integer'],
            'reference_voice_id' => ['nullable', 'integer'],
            'sts_engine' => ['required', 'string', Rule::in($stsEngines)],
            'knobs' => ['nullable', 'array'],
            'vocal_volume' => ['nullable', 'numeric', 'min:0', 'max:2'],
            'instrumental_volume' => ['nullable', 'numeric', 'min:0', 'max:2'],
        ]);

        abort_unless(isset($validated['voice_id']) xor isset($validated['reference_voice_id']), 422,
            'Escolha uma voz do sistema ou uma voz de referência.');

        // Timbre: voz local = clipe canônico; ReferenceVoice = áudio dela
        $referencePath = null;
        $voiceId = null;
        $referenceVoiceId = null;

        if (! empty($validated['voice_id'])) {
            /** @var Voice|null $voice */
            $voice = Voice::query()->where('user_id', $request->user()->id)->find($validated['voice_id']);
            abort_unless($voice !== null && $voice->reference_audio_path, 422, 'A voz escolhida não tem clipe de referência.');
            abort_unless(is_file(Storage::disk('public')->path($voice->reference_audio_path)), 422, 'O clipe de referência da voz não foi encontrado no disco.');

            $referencePath = Storage::disk('public')->path($voice->reference_audio_path);
            $voiceId = (int) $voice->id;
        } else {
            /** @var ReferenceVoice|null $reference */
            $reference = ReferenceVoice::query()->where('user_id', $request->user()->id)->find($validated['reference_voice_id']);
            abort_unless($reference !== null, 422, 'A voz de referência escolhida não existe.');
            abort_unless(is_file($reference->absoluteAudioPath()), 422, 'O áudio da voz de referência não foi encontrado no disco.');

            $referencePath = $reference->absoluteAudioPath();
            $referenceVoiceId = (int) $reference->id;
        }

        // Knobs: defaults da calibração da voz de referência (quando for o
        // caso) + os valores da requisição sanitizados pelo schema do motor
        $params = app(StsParams::class);
        $knobs = $validated['knobs'] ?? [];
        if ($referenceVoiceId !== null) {
            /** @var ReferenceVoice|null $reference */
            $reference = ReferenceVoice::query()->find($referenceVoiceId);
            if ($reference !== null) {
                // Defaults = última calibração da voz para este motor (o dono
                // ajustou no modal Voz de referência — Voice Lab reusa)
                $knobs = $params->effective($reference, $validated['sts_engine']) + $knobs;
            }
        }
        $knobs = $params->sanitizeFor($validated['sts_engine'], $knobs);

        $generation = $song->generations()->create([
            'user_id' => $request->user()->id,
            'engine' => 'system_voice',
            'status' => 'pending',
            'params' => [
                'sts_engine' => $validated['sts_engine'],
                'voice_id' => $voiceId,
                'reference_voice_id' => $referenceVoiceId,
                'reference_path' => $referencePath,
                'knobs' => $knobs,
                'vocal_volume' => (float) ($validated['vocal_volume'] ?? 1.0),
                'instrumental_volume' => (float) ($validated['instrumental_volume'] ?? 1.0),
            ],
        ]);

        SingSongWithSystemVoice::dispatch($generation);

        return response()->json(['generation' => $generation->id], 202);
    }

    /** Vozes elegíveis para o select (S7) — vozes locais com STS + referências. */
    private function singingOptions(Request $request): array
    {
        $params = app(StsParams::class);
        $manager = app(StsManager::class);

        $engines = [];
        foreach (config('engines.sts', []) as $id => $config) {
            $engines[] = [
                'id' => (string) $id,
                'label' => (string) ($config['label'] ?? $id),
                'configured' => $manager->engine((string) $id)->installed(),
                'schema' => $params->schema((string) $id),
                'defaults' => $params->visibleDefaults((string) $id),
            ];
        }

        $voices = Voice::query()
            ->where('user_id', $request->user()->id)
            ->whereNotNull('reference_audio_path')
            ->orderBy('name')
            ->get(['id', 'name', 'avatar', 'reference_audio_path'])
            ->map(fn (Voice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'avatar_url' => $voice->avatar_url,
            ])->all();

        $references = $request->user()->referenceVoices()
            ->orderBy('name')
            ->get()
            ->map(fn (ReferenceVoice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'avatar_url' => $voice->avatar_url,
                'audio_url' => $voice->audio_url,
            ])->all();

        return [
            'sts_engines' => $engines,
            'voices' => $voices,
            'reference_voices' => $references,
        ];
    }

    /** Presets de style do usuário (S6) + os iniciais do skill /cover. */
    private function stylePresets(Request $request): array
    {
        $defaults = [
            ['name' => 'OP energico', 'style' => 'powerful anime opening, pop rock'],
            ['name' => 'Balada emocional', 'style' => 'gentle emotional female vocals, soft orchestral anime ending ballad'],
        ];

        // A tabela settings guarda string — o array vem serializado
        $saved = app(SettingsRepository::class)->get($request->user(), SettingKeys::SONG_STYLE_PRESETS);
        $decoded = is_array($saved) ? $saved : json_decode((string) $saved, true);

        return [
            'defaults' => $defaults,
            'saved' => is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [],
        ];
    }

    /** Salva o style corrente como preset do usuário (módulo de músicas). */
    public function storeStylePreset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'style' => ['required', 'string', 'max:2000'],
        ]);

        $repository = app(SettingsRepository::class);
        $saved = $repository->get($request->user(), SettingKeys::SONG_STYLE_PRESETS);
        $presets = is_array($saved) ? $saved : (json_decode((string) $saved, true) ?? []);
        $presets = array_values(array_filter(is_array($presets) ? $presets : [], 'is_array'));

        $presets[] = [
            'name' => $validated['name'],
            'style' => $validated['style'],
        ];

        // A tabela settings guarda string — o array vai serializado
        $repository->set($request->user(), SettingKeys::SONG_STYLE_PRESETS, json_encode($presets));

        return response()->json(['presets' => $presets]);
    }

    /** Remove um preset salvo (índice na lista do usuário). */
    public function destroyStylePreset(Request $request, int $index): JsonResponse
    {
        $repository = app(SettingsRepository::class);
        $saved = $repository->get($request->user(), SettingKeys::SONG_STYLE_PRESETS);
        $presets = is_array($saved) ? $saved : (json_decode((string) $saved, true) ?? []);
        $presets = array_values(array_filter(is_array($presets) ? $presets : [], 'is_array'));

        abort_unless(isset($presets[$index]), 404, 'Preset não encontrado.');

        unset($presets[$index]);
        $presets = array_values($presets);
        $repository->set($request->user(), SettingKeys::SONG_STYLE_PRESETS, json_encode($presets));

        return response()->json(['presets' => $presets]);
    }

    /*
     |----------------------------------------------------------------------
     | Helpers
     |----------------------------------------------------------------------
     */

    private function payload(Song $song): array
    {
        return [
            'id' => $song->id,
            'project' => $song->project->only(['id', 'name']),
            'name' => $song->name,
            'original_audio_path' => $song->original_audio_path,
            'original_audio_url' => $song->original_audio_path ? asset('storage/'.$song->original_audio_path) : null,
            'original_duration_seconds' => $song->original_duration_seconds,
            'vocal_audio_path' => $song->vocal_audio_path,
            'vocal_audio_url' => $song->vocal_audio_path ? asset('storage/'.$song->vocal_audio_path) : null,
            'instrumental_audio_path' => $song->instrumental_audio_path,
            'instrumental_audio_url' => $song->instrumental_audio_path ? asset('storage/'.$song->instrumental_audio_path) : null,
            'extract_status' => $song->extract_status,
            'extract_error' => $song->extract_error,
            'active_audio_source' => $song->active_audio_source,
            'active_audio_url' => $song->activeAudioPath() ? asset('storage/'.$song->activeAudioPath()) : null,
            'style' => $song->style,
            'last_params' => $song->last_params,
            'score_abc_path' => $song->score_abc_path,
            'score_source' => $song->score_source,
            'score_status' => $song->score_status,
            'score_error' => $song->score_error,
        ];
    }

    private function generationPayload(SongGeneration $generation): array
    {
        return [
            'id' => $generation->id,
            'engine' => $generation->engine,
            'status' => $generation->status,
            'name' => $generation->name,
            'duration_seconds' => $generation->duration_seconds,
            'is_favorite' => $generation->is_favorite,
            'similarity' => $generation->params['similarity'] ?? null,
            'audio_url' => $generation->audioUrl(),
            'created_at' => $generation->created_at?->toISOString(),
        ];
    }

    private function authorizeSong(Song $song): void
    {
        $song->loadMissing('project');
        abort_unless($song->project->user_id === auth()->id(), 403);
    }
}
