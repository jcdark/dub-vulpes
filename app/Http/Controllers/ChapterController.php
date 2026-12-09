<?php

namespace App\Http\Controllers;

use App\Jobs\ExportChapterVideo;
use App\Jobs\MixdownChapterAudio;
use App\Jobs\TranscribeChapterAudio;
use App\Models\Category;
use App\Models\Chapter;
use App\Models\ChapterExport;
use App\Models\ChapterTranscription;
use App\Models\Emotion;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\TrackClipHistory;
use App\Models\TimelineMarker;
use App\Models\Voice;
use App\Services\FishAudioApi;
use App\Services\SettingsRepository;
use App\Services\Sts\StsManager;
use App\Services\Tts\TtsManager;
use App\Support\MediaCodecs;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\Process\Process;

class ChapterController extends Controller
{
    /**
     * Tela do Editor para um capítulo.
     */
    public function show(Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        $this->purgeVideoMediaPaths($chapter);

        $chapters = $project->chapters()
            ->orderBy('id')
            ->get(['id', 'name']);

        // Locutores distintos usados em TODO o projeto: pega todas as faixas
        // de todos os capítulos do projeto (não só do capítulo em edição)
        $projectClipIds = Track::whereIn('chapter_id', $project->chapters()->pluck('id'))
            ->join('track_clips', 'track_clips.track_id', '=', 'tracks.id')
            ->pluck('track_clips.id');

        $projectTrackIds = Track::whereIn('chapter_id', $project->chapters()->pluck('id'))
            ->pluck('id');

        $usedVoiceIds = TrackClip::whereIn('track_id', $projectTrackIds)
            ->whereNotNull('voice_id')
            ->pluck('voice_id')
            ->merge(
                TrackClipHistory::whereIn('track_clip_id', $projectClipIds)
                    ->whereNotNull('voice_id')
                    ->pluck('voice_id')
            )
            ->unique();

        return Inertia::render('Editor', [
            'project' => $project->only(['id', 'name']),
            'chapter' => [
                'id' => $chapter->id,
                'name' => $chapter->name,
                'original_video_path' => $chapter->original_video_path,
                'video_url' => $chapter->original_video_path
                    ? asset('storage/'.$chapter->original_video_path)
                    : null,
                'audio_url' => $chapter->original_audio_path
                    ? asset('storage/'.$chapter->original_audio_path)
                    : null,
                'duration_seconds' => $chapter->duration_seconds,
            ],
            'chapters' => $chapters,
            // Marcadores da timeline (linha azul nomeada; pedido do dono,
            // 20/11/2026) — ordenados pelo tempo
            'markers' => TimelineMarker::where('chapter_id', $chapter->id)
                ->orderBy('time')
                ->get()
                ->map(fn (TimelineMarker $marker) => [
                    'id' => $marker->id,
                    'time' => (float) $marker->time,
                    'name' => $marker->name,
                ])->all(),
            'previousChapter' => $project->chapters()
                ->where('id', '<', $chapter->id)
                ->orderByDesc('id')
                ->first(['id', 'name']),
            'nextChapter' => $project->chapters()
                ->where('id', '>', $chapter->id)
                ->orderBy('id')
                ->first(['id', 'name']),
            'tracks' => $chapter->tracks()
                ->with(['clips', 'referenceVoice'])
                ->orderBy('position')
                ->orderBy('id')
                ->get()
                ->map(fn (Track $track) => [
                    'id' => $track->id,
                    'type' => $track->type,
                    'name' => $track->name,
                    'is_muted' => $track->is_muted,
                    'volume' => $track->volume,
                    'voice_id' => $track->voice_id,
                    'reference_voice_id' => $track->reference_voice_id,
                    'reference_voice' => $track->referenceVoice ? [
                        'id' => $track->referenceVoice->id,
                        'name' => $track->referenceVoice->name,
                        'avatar_url' => $track->referenceVoice->avatar_url,
                        'audio_url' => $track->referenceVoice->audio_url,
                    ] : null,
                    'avatar' => $track->avatar,
                    'position' => $track->position,
                    'clips' => $track->clips->map(fn (TrackClip $clip) => [
                        'id' => $clip->id,
                        'start_time' => (float) $clip->start_time,
                        'end_time' => (float) $clip->end_time,
                        'content' => $clip->content,
                        'media_path' => $clip->media_path,
                        'media_offset' => (float) $clip->media_offset,
                        'voice_id' => $clip->voice_id,
                        'is_generated' => $clip->is_generated,
                    ])->all(),
                ])->all(),
            'voices' => Voice::where('user_id', auth()->id())
                ->with(['categories', 'bindings'])
                ->orderBy('name')
                ->get()
                ->map(fn (Voice $voice) => [
                    'id' => $voice->id,
                    'name' => $voice->name,
                    'avatar' => $voice->avatar,
                    'avatar_url' => $voice->avatar_url,
                    'example_text' => $voice->example_text,
                    'fish_audio_voice_id' => $voice->fish_audio_voice_id,
                    'capabilities' => $voice->capabilities,
                    // Campos do card completo de voz (mesmo formato da página
                    // Vozes) — o modal de locutor do editor renderiza VoiceCard
                    'description' => $voice->description,
                    'language' => $voice->language,
                    'reference_audio_path' => $voice->reference_audio_path,
                    'tags' => $voice->tags ?? [],
                    'created_at' => $voice->created_at?->toISOString(),
                    'updated_at' => $voice->updated_at?->toISOString(),
                    // Prévia do ElevenLabs (binding) funciona como amostra do card
                    'preview_url' => $this->elevenlabsPreviewUrl($voice),
                    // engines em que a voz está disponível (binding pronto) —
                    // ids de engine, não booleanos (array_filter devolveria true/false);
                    // só engines ATIVAS (enabled=false não vira opção no editor)
                    'engines' => collect([
                        'fish' => ! empty($voice->fish_audio_voice_id),
                        'elevenlabs' => $voice->bindings->contains(
                            fn ($binding) => $binding->provider === 'elevenlabs' && ! empty($binding->provider_voice_id)
                        ),
                        'chatterbox' => $voice->supportsTts('chatterbox'),
                        'qwen3' => $voice->supportsTts('qwen3'),
                        'omnivoice' => $voice->supportsTts('omnivoice'),
                        'fish_speech_v1' => $voice->supportsTts('fish_speech_v1'),
                        'fish_speech_v2' => $voice->supportsTts('fish_speech_v2'),
                        'drama3' => $voice->supportsTts('drama3'),
                    ])
                        ->filter(fn ($supported, $id) => $supported
                            && config("engines.tts.{$id}.enabled", true) !== false)
                        ->keys()->values()->all(),
                    'categories' => $voice->categories
                        ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])
                        ->all(),
                ])->all(),
            'categories' => Category::orderBy('name')
                ->get(['id', 'name']),
            'emotions' => Emotion::orderBy('emotion_br')
                ->get(['id', 'emotion_br', 'emotion_en', 'emotion_es', 'emotion_fr', 'emotion_ch']),
            'engines' => app(TtsManager::class)->available(auth()->user()),
            'engineDefault' => app(SettingsRepository::class)->get(
                auth()->user(),
                SettingKeys::DEFAULT_TTS_ENGINE,
            ) ?? (string) config('engines.defaults.tts', 'fish'),
            // Modelos de geração Fish Audio (radios do modal Gerar Áudio) e o
            // modelo corrente do usuário como default
            'fishModels' => collect(config('fish.models'))
                ->map(fn ($label, $id) => ['id' => $id, 'label' => $label])
                ->values()->all(),
            'fishModel' => FishAudioApi::normalizeModel(
                app(SettingsRepository::class)->get(auth()->user(), SettingKeys::FISH_MODEL),
            ),
            // STS default/labels para o modal de passos TTS→STS
            'stsEngines' => app(StsManager::class)->available(auth()->user()),
            'stsDefault' => app(StsManager::class)->defaultEngine(auth()->user()),
            // Modelos Whisper já baixados no cache local (item do TranscribeModal)
            'downloadedWhisperModels' => $this->downloadedWhisperModels(),
            'envProfile' => $this->readEnvProfile(),
            'generationStrategy' => app(SettingsRepository::class)->get(
                auth()->user(),
                SettingKeys::GENERATION_STRATEGY,
            ) ?? (string) config('fishdub.generation_strategy', 'tts'),
            'usedVoices' => Voice::whereIn('id', $usedVoiceIds)
                ->where('user_id', auth()->id())
                ->orderBy('name')
                ->get()
                ->map(fn (Voice $voice) => [
                    'id' => $voice->id,
                    'fish_audio_voice_id' => $voice->fish_audio_voice_id,
                    'name' => $voice->name,
                    'avatar_url' => $voice->avatar_url,
                ])->all(),
        ]);
    }

    /**
     * Dispara a transcrição do áudio original do capítulo (WhisperX).
     */
    public function transcribe(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);
        abort_unless($chapter->original_audio_path, 422, 'Faça o upload do vídeo/áudio do capítulo antes de transcrever.');

        $validated = $request->validate([
            'model' => ['nullable', 'string', Rule::in(['small', 'medium', 'large-v3'])],
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        $transcription = $chapter->transcriptions()->create([
            'user_id' => $request->user()->id,
            'status' => 'processing',
            'model' => $validated['model'] ?? 'medium',
            'language' => $validated['language'] ?? 'pt',
        ]);

        TranscribeChapterAudio::dispatch($transcription);

        if ($request->wantsJson()) {
            return response()->json(['id' => $transcription->id, 'status' => $transcription->status]);
        }

        return back()->with('status', 'Transcrevendo áudio... você será notificado ao concluir.');
    }

    /**
     * Status da transcrição (polling do editor).
     */
    public function transcriptionStatus(Project $project, Chapter $chapter, ChapterTranscription $transcription)
    {
        $this->authorizeAccess($project);
        abort_unless($transcription->chapter_id === $chapter->id, 404);

        return response()->json([
            'id' => $transcription->id,
            'status' => $transcription->status,
            'error' => $transcription->error,
            'segments_count' => $transcription->segments_count,
            'duration_seconds' => $transcription->duration_seconds !== null ? (float) $transcription->duration_seconds : null,
        ]);
    }

    /**
     * Download do SRT gerado.
     */
    public function transcriptionSrt(Project $project, Chapter $chapter, ChapterTranscription $transcription)
    {
        $this->authorizeAccess($project);
        abort_unless($transcription->chapter_id === $chapter->id, 404);
        abort_unless($transcription->status === 'ready' && $transcription->srt_path, 422, 'SRT ainda não disponível.');

        return response()->download(
            Storage::disk('public')->path($transcription->srt_path),
            basename($transcription->srt_path),
        );
    }

    /**
     * Aplica a transcrição na timeline: cria clips de legenda a partir dos
     * segmentos do JSON (já alinhados). Sem track_id sempre cria uma faixa
     * NOVA (nunca toca nas faixas existentes); com track_id, replace apaga
     * clips da faixa escolhida (igual importSubtitle) e append soma.
     */
    public function transcriptionApply(Request $request, Project $project, Chapter $chapter, ChapterTranscription $transcription)
    {
        $this->authorizeAccess($project);
        abort_unless($transcription->chapter_id === $chapter->id, 404);
        abort_unless($transcription->status === 'ready' && $transcription->json_path, 422, 'A transcrição ainda não concluiu.');

        $validated = $request->validate([
            'track_id' => ['nullable', 'integer'],
            'mode' => ['required', Rule::in(['replace', 'append'])],
        ]);

        $track = null;
        if (! empty($validated['track_id'])) {
            $track = Track::where('chapter_id', $chapter->id)
                ->where('type', 'subtitle')
                ->findOrFail($validated['track_id']);
        } else {
            $track = $chapter->tracks()->create([
                'type' => 'subtitle',
                'name' => 'Legenda (transcrição)',
                'position' => (int) $chapter->tracks()->max('position') + 1,
            ]);
        }

        $segments = json_decode((string) Storage::disk('public')->get($transcription->json_path), true)['segments'] ?? [];
        abort_unless(count($segments) > 0, 422, 'Transcrição sem segmentos.');

        if ($validated['mode'] === 'replace') {
            $track->clips()->delete();
        }

        foreach ($segments as $segment) {
            $track->clips()->create([
                'start_time' => (float) ($segment['start'] ?? 0),
                'end_time' => (float) ($segment['end'] ?? 0),
                'content' => (string) ($segment['text'] ?? ''),
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json(['created' => count($segments)]);
        }

        return back()->with('status', count($segments).' clips de legenda criados.');
    }

    /**
     * Upload do vídeo original do capítulo.
     */
    public function uploadVideo(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        $request->validate([
            'video' => [
                'required',
                'file',
                'mimetypes:video/mp4,video/x-matroska,video/x-matroska-3d',
            ],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        $folder = 'video/'.$project->id.'-'.Str::slug($project->name);
        $extension = $request->file('video')->getClientOriginalExtension() ?: 'mp4';
        $filename = Str::slug($chapter->name).'.'.$extension;

        $path = $request->file('video')->storeAs($folder, $filename, 'public');

        // Duração oficial via ffprobe (confiável, independente do frontend)
        $duration = $this->probeDuration(Storage::disk('public')->path($path));
        if ($duration <= 0.0) {
            $duration = (float) $request->integer('duration_seconds', 0);
        }

        // Extrai a primeira faixa de áudio do vídeo em FLAC (faixa "Áudio Original")
        $audioPath = $this->extractAudioFlac($path, $folder, $chapter->name);
        $chapter->update(['original_audio_path' => $audioPath]);

        $chapter->update([
            'original_video_path' => $path,
            'duration_seconds' => (int) round($duration),
        ]);

        $this->ensureOriginalTracks($chapter, (int) round($duration));

        return back();
    }

    /**
     * Remove o vídeo original do capítulo (mantém as faixas de áudio/legenda).
     */
    public function destroyVideo(Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        if ($chapter->original_video_path) {
            Storage::disk('public')->delete($chapter->original_video_path);
        }
        if ($chapter->original_audio_path) {
            Storage::disk('public')->delete($chapter->original_audio_path);
        }

        $chapter->update([
            'original_video_path' => '',
            'original_audio_path' => null,
            'duration_seconds' => 0,
        ]);

        // Remove apenas os clips das faixas de vídeo (faixas de áudio/legenda intactas)
        $chapter->tracks()->where('type', 'video')->get()
            ->each(fn ($track) => $track->clips()->delete());

        return back();
    }

    /**
     * Dispara o mixdown do capítulo (todas as faixas de áudio -> um FLAC),
     * em background via queue worker.
     */
    public function mixdownAudio(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        abort_if(
            $chapter->tracks()
                ->where('type', 'audio')
                ->where('is_muted', false)
                ->whereHas('clips', fn ($q) => $q->whereNotNull('media_path'))
                ->exists() === false,
            422,
            'Nenhuma faixa de áudio com mídia para mixar (verifique o mute).',
        );

        // Evita exports duplicados concorrentes para o mesmo capítulo
        $pending = ChapterExport::where('chapter_id', $chapter->id)
            ->where('kind', 'audio')
            ->where('status', 'processing')
            ->first();
        if ($pending) {
            // Órfão (worker reiniciado no meio do job): não trava para sempre
            if ($pending->updated_at->lt(now()->subHours(2))) {
                $pending->update(['status' => 'failed', 'error' => 'Interrompido por reinício do worker — exporte novamente.', 'completed_at' => now()]);
            } else {
                return response()->json($this->mixdownPayload($pending));
            }
        }

        $validated = $request->validate([
            // Trecho exportado (seleção inicial/final da timeline): null =
            // exporta o capítulo inteiro
            'start' => ['nullable', 'numeric', 'min:0'],
            'end' => ['nullable', 'numeric', 'min:0', 'gt:start'],
        ]);

        $export = ChapterExport::create([
            'chapter_id' => $chapter->id,
            'user_id' => auth()->id(),
            'kind' => 'audio',
            'status' => 'processing',
            // Opções do diálogo "Salvar áudio" (formato/codec/kHz/kbps/bits)
            'meta' => [
                'audio_export' => MediaCodecs::audioExportOptions($request->only([
                    'format', 'codec', 'sample_rate', 'bitrate', 'bit_depth',
                ])),
                'range' => isset($validated['start']) && isset($validated['end'])
                    ? ['start' => (float) $validated['start'], 'end' => (float) $validated['end']]
                    : null,
            ],
        ]);

        MixdownChapterAudio::dispatch($export);

        return response()->json($this->mixdownPayload($export));
    }

    /**
     * Status do mixdown (polling do frontend).
     */
    public function mixdownStatus(Project $project, Chapter $chapter, ChapterExport $export)
    {
        $this->authorizeAccess($project);
        abort_unless($export->chapter_id === $chapter->id, 404);
        abort_unless($export->user_id === auth()->id(), 403);

        return response()->json($this->mixdownPayload($export->refresh()));
    }

    /**
     * Download do arquivo mixado (extensão do codec configurado).
     */
    public function mixdownDownload(Project $project, Chapter $chapter, ChapterExport $export)
    {
        $this->authorizeAccess($project);
        abort_unless($export->chapter_id === $chapter->id, 404);
        abort_unless($export->user_id === auth()->id(), 403);
        abort_unless($export->status === 'ready' && $export->file_path, 404, 'Arquivo não disponível.');

        return Storage::disk('public')->download(
            $export->file_path,
            Str::slug($chapter->name).'-mixdown.'.pathinfo((string) $export->file_path, PATHINFO_EXTENSION),
        );
    }

    private function mixdownPayload(ChapterExport $export): array
    {
        return [
            'id' => $export->id,
            'status' => $export->status,
            'error' => $export->error,
            'url' => $export->status === 'ready' && $export->file_path
                ? route('chapters.mixdown.download', [
                    $export->chapter->project_id,
                    $export->chapter_id,
                    $export->id,
                ])
                : null,
        ];
    }

    /**
     * Dispara a exportação de vídeo do capítulo (vídeo original + mix da
     * timeline), codificada com os codecs de Configurações → Multimídia.
     */
    public function exportVideo(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);
        abort_unless($chapter->original_video_path !== '', 422, 'O capítulo não tem vídeo original.');

        $pending = ChapterExport::where('chapter_id', $chapter->id)
            ->where('kind', 'video')
            ->where('status', 'processing')
            ->first();
        if ($pending) {
            // Órfão (worker reiniciado no meio do job): não trava para sempre
            if ($pending->updated_at->lt(now()->subHours(2))) {
                $pending->update(['status' => 'failed', 'error' => 'Interrompido por reinício do worker — exporte novamente.', 'completed_at' => now()]);
            } else {
                return response()->json($this->videoExportPayload($pending));
            }
        }

        $validated = $request->validate([
            // Trecho exportado (seleção inicial/final da timeline): null =
            // exporta o capítulo inteiro
            'start' => ['nullable', 'numeric', 'min:0'],
            'end' => ['nullable', 'numeric', 'min:0', 'gt:start'],
        ]);

        $export = ChapterExport::create([
            'chapter_id' => $chapter->id,
            'user_id' => auth()->id(),
            'kind' => 'video',
            'status' => 'processing',
            'progress' => 0,
            'meta' => [
                'stage' => 'queued',
                'range' => isset($validated['start']) && isset($validated['end'])
                    ? ['start' => (float) $validated['start'], 'end' => (float) $validated['end']]
                    : null,
            ],
        ]);

        ExportChapterVideo::dispatch($export);

        return response()->json($this->videoExportPayload($export));
    }

    /**
     * Status da exportação de vídeo (polling): inclui o progresso da
     * conversão (percentual, quadros e fps) relatado pelo ffmpeg.
     */
    public function exportVideoStatus(Project $project, Chapter $chapter, ChapterExport $export)
    {
        $this->authorizeAccess($project);
        abort_unless($export->chapter_id === $chapter->id, 404);
        abort_unless($export->user_id === auth()->id(), 403);

        return response()->json($this->videoExportPayload($export->refresh()));
    }

    /**
     * Download do vídeo exportado.
     */
    public function exportVideoDownload(Project $project, Chapter $chapter, ChapterExport $export)
    {
        $this->authorizeAccess($project);
        abort_unless($export->chapter_id === $chapter->id, 404);
        abort_unless($export->user_id === auth()->id(), 403);
        abort_unless($export->status === 'ready' && $export->file_path, 404, 'Arquivo não disponível.');

        return Storage::disk('public')->download(
            $export->file_path,
            Str::slug($chapter->name).'-video.'.pathinfo((string) $export->file_path, PATHINFO_EXTENSION),
        );
    }

    private function videoExportPayload(ChapterExport $export): array
    {
        return [
            'id' => $export->id,
            'status' => $export->status,
            'error' => $export->error,
            'progress' => $export->progress,
            'meta' => $export->meta,
            'url' => $export->status === 'ready' && $export->file_path
                ? route('chapters.videoExport.download', [
                    $export->chapter->project_id,
                    $export->chapter_id,
                    $export->id,
                ])
                : null,
        ];
    }

    /**
     * Duração do vídeo em segundos via ffprobe.
     */
    private function probeDuration(string $absolutePath): float
    {
        if (! file_exists($absolutePath)) {
            return 0.0;
        }

        $process = new Process([
            (string) config('fishdub.ffprobe', 'ffprobe'),
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $absolutePath,
        ]);
        $process->setTimeout(60);
        $process->run();

        return $process->isSuccessful() ? (float) trim($process->getOutput()) : 0.0;
    }

    /**
     * Extrai a primeira faixa de áudio do vídeo em FLAC.
     */
    private function extractAudioFlac(string $videoPath, string $folder, string $chapterName): ?string
    {
        $absoluteVideo = Storage::disk('public')->path($videoPath);
        if (! file_exists($absoluteVideo)) {
            return null;
        }

        $audioPath = $folder.'/'.Str::slug($chapterName).'-audio.flac';
        $absoluteAudio = Storage::disk('public')->path($audioPath);

        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'),
            '-y',
            '-i', $absoluteVideo,
            '-map', '0:a:0', // primeira faixa de áudio
            '-vn', '-c:a', 'flac',
            $absoluteAudio,
        ]);
        $process->setTimeout(600);
        $process->run();

        if ($process->isSuccessful() && file_exists($absoluteAudio)) {
            return $audioPath;
        }

        logger()->error('Falha ao extrair áudio FLAC do vídeo', [
            'chapter' => $chapterName,
            'video' => $videoPath,
            'error' => $process->getErrorOutput(),
        ]);

        return null;
    }

    /**
     * Cria um novo capítulo (nova dublagem).
     */
    public function store(Request $request, Project $project)
    {
        $this->authorizeAccess($project);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $position = (int) $project->chapters()->max('position') + 1;

        $chapter = $project->chapters()->create([
            'name' => $validated['name'],
            'original_video_path' => '',
            'duration_seconds' => 0,
            'position' => $position,
        ]);

        return back();
    }

    /**
     * Reordena os capítulos (dublagens) de um projeto.
     * Recebe: ['order' => [chapterId, chapterId, ...]]
     */
    public function reorder(Request $request, Project $project)
    {
        $this->authorizeAccess($project);

        $validated = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['integer', 'exists:chapters,id'],
        ]);

        $chapterIds = $project->chapters()->pluck('id')->all();
        // valida que todos os ids enviados pertencem ao projeto
        abort_unless(count(array_intersect($validated['order'], $chapterIds)) === count($validated['order']), 422);

        foreach ($validated['order'] as $index => $chapterId) {
            $project->chapters()
                ->where('id', $chapterId)
                ->update(['position' => $index]);
        }

        return back();
    }

    /**
     * Renomeia um capítulo (dublagem).
     */
    public function update(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $chapter->update(['name' => $validated['name']]);

        return back();
    }

    /**
     * Remove um capítulo (dublagem): registros em banco (cascade) e
     * todos os arquivos (vídeo, áudios, legendas, exportações).
     */
    public function destroy(Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        $disk = Storage::disk('public');

        // Arquivos do capítulo (áudios importados, stems, exportações, legendas)
        $disk->deleteDirectory("projects/{$project->id}/chapters/{$chapter->id}");

        // Vídeo original e áudio extraído (ficam fora da pasta do projeto)
        if ($chapter->original_video_path) {
            $disk->delete($chapter->original_video_path);
        }
        if ($chapter->original_audio_path) {
            $disk->delete($chapter->original_audio_path);
        }

        // Exportações de faixas (file_path em track_exports) — o cascade
        // apaga os registros, os arquivos são removidos antes disso
        $chapter->tracks()->pluck('id')->each(function (int $trackId) use ($disk) {
            TrackExport::where('track_id', $trackId)
                ->whereNotNull('file_path')
                ->pluck('file_path')
                ->each(fn (string $path) => $disk->delete($path));
        });

        $chapter->delete();

        return back();
    }

    private function authorizeAccess(Project $project): void
    {
        abort_unless($project->user_id === auth()->id(), 403);
    }

    /**
     * Perfil de hardware detectado pelo setup_env.py
     * (storage/app/env-profile.json) — aviso de CPU do TranscribeModal.
     * O cache de fish:env expira em 1 dia; o arquivo é a fonte da verdade.
     */
    private function readEnvProfile(): ?array
    {
        $path = storage_path('app'.DIRECTORY_SEPARATOR.'env-profile.json');
        if (! is_file($path)) {
            return null;
        }

        $profile = json_decode((string) file_get_contents($path), true);

        return is_array($profile) && $profile !== [] ? $profile : null;
    }

    /**
     * Modelos Whisper (small|medium|large-v3) já presentes no cache local
     * (FISHDUB_MODELS_DIR/hub, layout do HF usado pelo WhisperX) — evita
     * recomendar um download que já foi feito.
     *
     * @return array<int, string>
     */
    private function downloadedWhisperModels(): array
    {
        $hub = rtrim((string) config('fishdub.models_dir'), '/\\').DIRECTORY_SEPARATOR.'hub';
        if (! is_dir($hub)) {
            return [];
        }

        $models = [];
        foreach (['small', 'medium', 'large-v3'] as $model) {
            if (is_dir($hub.DIRECTORY_SEPARATOR.'models--Systran--faster-whisper-'.$model)) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /**
     * Limpa media_path de clips de áudio que apontam para arquivos de vídeo
     * (fallback antigo que fazia a exportação processar o MKV inteiro).
     */
    private function purgeVideoMediaPaths(Chapter $chapter): void
    {
        $chapter->tracks()
            ->where('type', 'audio')
            ->get()
            ->each(function (Track $track) {
                $track->clips()
                    ->whereNotNull('media_path')
                    ->get()
                    ->each(function (TrackClip $clip) {
                        $ext = strtolower(pathinfo($clip->media_path, PATHINFO_EXTENSION));
                        if (in_array($ext, ['mkv', 'mp4', 'avi', 'mov', 'webm', 'wmv', 'm4v'], true)) {
                            $clip->update(['media_path' => null]);
                        }
                    });
            });
    }

    /**
     * Cria as faixas de vídeo e áudio do vídeo original (idempotente).
     */
    private function ensureOriginalTracks(Chapter $chapter, int $durationSeconds): void
    {
        $videoTrack = $chapter->tracks()->firstOrCreate(
            ['type' => 'video', 'name' => 'Vídeo Original'],
            ['is_muted' => false, 'volume' => 1.0],
        );

        $audioTrack = $chapter->tracks()->firstOrCreate(
            ['type' => 'audio', 'name' => 'Áudio Original'],
            // muda por padrão: o vídeo é apenas guia visual; a dublagem
            // vem das demais faixas de áudio criadas pelo usuário
            ['is_muted' => true, 'volume' => 1.0],
        );

        if ($durationSeconds > 0) {
            $videoTrack->clips()->updateOrCreate(
                ['start_time' => 0],
                [
                    'end_time' => $durationSeconds,
                    'media_path' => $chapter->original_video_path,
                    'is_generated' => false,
                ],
            );

            $audioTrack->clips()->updateOrCreate(
                ['start_time' => 0],
                [
                    'end_time' => $durationSeconds,
                    // Nunca aponta para o vídeo: se a extração do FLAC falhou,
                    // o clip fica sem mídia até um novo upload
                    'media_path' => $chapter->original_audio_path,
                    'is_generated' => false,
                ],
            );
        }
    }

    /**
     * Recorta o TRECHO de um clip da timeline (media_offset + duração do
     * corte) em um MP3 materializado na pasta de áudio do capítulo — o modal
     * de voz de referência leva esse arquivo pequeno, nunca a mídia inteira
     * da faixa. Responde com o próprio MP3 (download stream).
     */
    public function referenceAudio(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        $data = $request->validate([
            'clip_id' => ['required', 'integer'],
        ]);

        $clip = $chapter->tracks()->with('clips')->get()
            ->flatMap->clips
            ->firstWhere('id', (int) $data['clip_id']);
        abort_unless($clip !== null && $clip->media_path, 404, 'Clip de áudio não encontrado.');

        $source = Storage::disk('public')->path($clip->media_path);
        abort_unless(is_file($source), 404, 'O arquivo de áudio do clip não foi encontrado.');

        $offset = max(0.0, (float) $clip->media_offset);
        $duration = min(30.0, (float) $clip->end_time - (float) $clip->start_time);
        abort_unless($duration > 0, 422, 'O clip não tem duração utilizável.');

        $folder = "projects/{$project->id}/chapters/{$chapter->id}/audio";
        Storage::disk('public')->makeDirectory($folder);
        $relative = $folder.'/'.Str::slug(pathinfo($clip->media_path, PATHINFO_FILENAME))
            .'-trecho-'.uniqid('', true).'.mp3';
        $absolute = Storage::disk('public')->path($relative);

        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'),
            '-y',
            '-ss', number_format($offset, 3, '.', ''),
            '-t', number_format($duration, 3, '.', ''),
            '-i', $source,
            '-vn',
            '-ac', '1',
            '-ar', '44100',
            '-b:a', '128k',
            $absolute,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($absolute)) {
            logger()->error('Falha ao recortar áudio do clip para voz de referência', [
                'chapter_id' => $chapter->id,
                'clip_id' => $clip->id,
                'exit_code' => $process->getExitCode(),
                'stderr_tail' => substr($process->getErrorOutput(), -500),
            ]);
            abort(500, 'Falha ao recortar o áudio do clip.');
        }

        return response()->download($absolute, basename($relative), ['Content-Type' => 'audio/mpeg']);
    }

    /**
     * Captura um frame do vídeo original no instante pedido (segundos) e
     * devolve o JPEG. Usado pelo editor para pré-preencher o avatar de uma
     * voz de referência criada a partir de um clip da timeline.
     */
    public function referenceFrame(Request $request, Project $project, Chapter $chapter)
    {
        $this->authorizeAccess($project);
        abort_unless($chapter->project_id === $project->id, 404);

        $data = $request->validate([
            'time' => ['required', 'numeric', 'min:0'],
        ]);

        abort_unless(
            is_string($chapter->original_video_path) && $chapter->original_video_path !== '',
            422,
            'O capítulo não tem vídeo para capturar o frame.'
        );

        $videoAbs = Storage::disk('public')->path($chapter->original_video_path);
        abort_unless(is_file($videoAbs), 422, 'O arquivo de vídeo do capítulo não foi encontrado.');

        $tmpDir = storage_path('app/tmp/ref-frame-'.uniqid('', true));
        if (! mkdir($tmpDir, 0777, true) && ! is_dir($tmpDir)) {
            abort(500, 'Falha ao criar diretório temporário.');
        }

        try {
            $output = $tmpDir.'/frame.jpg';
            $process = new Process([
                config('fishdub.ffmpeg', 'ffmpeg'),
                '-y',
                '-ss', (string) $data['time'],
                '-i', $videoAbs,
                '-frames:v', '1',
                '-q:v', '2',
                $output,
            ]);
            $process->setTimeout(60);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($output)) {
                logger()->error('Falha ao capturar frame do vídeo para voz de referência', [
                    'chapter_id' => $chapter->id,
                    'exit_code' => $process->getExitCode(),
                    'stderr_tail' => substr($process->getErrorOutput(), -500),
                ]);
                abort(500, 'Falha ao capturar o frame do vídeo.');
            }

            $bytes = file_get_contents($output);
            abort_if($bytes === false, 500, 'Falha ao ler o frame capturado.');

            return response($bytes, 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'no-store',
            ]);
        } finally {
            // Windows/antivírus pode segurar o diretório: pequena tentativa de retry
            array_map('unlink', glob($tmpDir.'/*') ?: []);
            for ($i = 0; $i < 5; $i++) {
                if (@rmdir($tmpDir)) {
                    break;
                }
                usleep(150_000);
            }
        }
    }

    /**
     * Prévia do ElevenLabs (binding) como amostra do card de voz — mesma
     * regra do VoiceController::localVoices na página Vozes.
     */
    protected function elevenlabsPreviewUrl(Voice $voice): ?string
    {
        $metadata = $voice->binding('elevenlabs')?->metadata;

        return is_array($metadata) && is_string($metadata['preview_url'] ?? null)
            ? $metadata['preview_url']
            : null;
    }
}
