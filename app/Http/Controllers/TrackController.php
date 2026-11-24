<?php

namespace App\Http\Controllers;

use App\Jobs\ConvertClipVoiceSts;
use App\Jobs\ExportTrackAudio;
use App\Jobs\GenerateClipAudio;
use App\Jobs\SplitAudioStems;
use App\Jobs\SplitClipStems;
use App\Models\Chapter;
use App\Models\ChapterSplit;
use App\Models\ClipGeneration;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\TrackClipHistory;
use App\Models\TrackExport;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\ClipHistory;
use App\Services\SettingsRepository;
use App\Services\SubtitleParser;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Services\Tts\TtsManager;
use App\Services\Tts\TtsProvider;
use App\Services\VoiceReferenceTranscriber;
use App\Support\MediaCodecs;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TrackController extends Controller
{
    public const MIN_CLIP_DURATION = 0.2; // segundos

    /**
     * Remove a faixa e todos os seus clips.
     */
    public function destroy(Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);

        $track->clips()->delete();
        $track->delete();

        return back();
    }

    /**
     * Exporta os clips de legenda como arquivo .srt (download).
     */
    public function exportSrt(Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);
        abort_unless($track->type === 'subtitle', 422, 'Exportação SRT é exclusiva de faixas de legenda.');

        $srt = '';
        $index = 1;
        foreach ($track->clips()->orderBy('start_time')->get() as $clip) {
            $srt .= $index++."\n";
            $srt .= self::srtTime((float) $clip->start_time).' --> '.self::srtTime((float) $clip->end_time)."\n";
            $srt .= $clip->content."\n\n";
        }

        return response($srt, 200, [
            'Content-Type' => 'application/x-subrip',
            'Content-Disposition' => 'attachment; filename="'.Str::slug($track->name).'.srt"',
        ]);
    }

    private static function srtTime(float $seconds): string
    {
        $ms = (int) round(($seconds - floor($seconds)) * 1000);
        $h = (int) floor($seconds / 3600);
        $m = (int) floor(($seconds - $h * 3600) / 60);
        $s = (int) floor($seconds - $h * 3600 - $m * 60);

        return sprintf('%02d:%02d:%02d,%03d', $h, $m, $s, $ms);
    }

    /**
     * Dispara a exportação dos clips de áudio em background (queue worker).
     * O frontend faz polling em exportAudioStatus e baixa via exportAudioDownload.
     */
    public function exportAudio(Request $request, Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);
        abort_unless($track->type === 'audio', 422, 'Exportação de áudio é exclusiva de faixas de áudio.');

        abort_if($track->clips()->count() === 0, 422, 'Nenhum clip de áudio para exportar.');

        // Trecho exportado (seleção inicial/final da timeline): null = exporta
        // a faixa inteira (mesmo contrato do mixdown do capítulo)
        $validated = $request->validate([
            'start' => ['nullable', 'numeric', 'min:0'],
            'end' => ['nullable', 'numeric', 'min:0', 'gt:start'],
        ]);

        // Opções do diálogo "Salvar áudio" (regra do dono, 06/11/2026):
        // formato/codec/kHz/kbps/bits — normalizadas pelo catálogo multimídia
        $options = MediaCodecs::audioExportOptions($request->only([
            'format', 'codec', 'sample_rate', 'bitrate', 'bit_depth',
        ]));

        // O trecho entra nas options: o cache (json_encode) passa a diferenciar
        // exportações de trechos diferentes — e o job recorta só essa parte
        if (isset($validated['start'], $validated['end'])) {
            $options['range'] = [
                'start' => (float) $validated['start'],
                'end' => (float) $validated['end'],
            ];
        }

        // Reaproveita exportação concluída se a faixa não mudou E as opções
        // pedidas são as mesmas (formato diferente = exportação nova).
        // Faixas importadas podem ter updated_at NULL — sem o guard o
        // where('> NULL') lançava "Illegal operator and value combination"
        // e o Salvar Áudio nem chegava ao ffmpeg (bug do 22/11/2026)
        $existing = TrackExport::where('track_id', $track->id)
            ->where('status', 'ready')
            ->when($track->updated_at, fn ($q) => $q->where('created_at', '>', $track->updated_at))
            ->where('options', json_encode($options))
            ->first();
        if ($existing) {
            return response()->json($this->exportPayload($existing));
        }

        $export = TrackExport::create([
            'track_id' => $track->id,
            'user_id' => auth()->id(),
            'status' => 'processing',
            'options' => $options,
        ]);

        ExportTrackAudio::dispatch($export);

        return response()->json($this->exportPayload($export));
    }

    /**
     * Status da exportação (polling do frontend).
     */
    public function exportAudioStatus(Project $project, Chapter $chapter, Track $track, TrackExport $export)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($export->track_id === $track->id, 404);
        abort_unless($export->user_id === auth()->id(), 403);

        return response()->json($this->exportPayload($export->refresh()));
    }

    /**
     * Download do arquivo FLAC exportado.
     */
    public function exportAudioDownload(Project $project, Chapter $chapter, Track $track, TrackExport $export)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($export->track_id === $track->id, 404);
        abort_unless($export->user_id === auth()->id(), 403);
        abort_unless($export->status === 'ready' && $export->file_path, 404, 'Arquivo não disponível.');

        return Storage::disk('public')->download(
            $export->file_path,
            Str::slug($track->name).'.'.pathinfo((string) $export->file_path, PATHINFO_EXTENSION),
        );
    }

    private function exportPayload(TrackExport $export): array
    {
        return [
            'id' => $export->id,
            'status' => $export->status,
            'error' => $export->error,
            'url' => $export->status === 'ready' && $export->file_path
                ? route('tracks.exportAudio.download', [
                    $export->track->chapter->project_id,
                    $export->track->chapter_id,
                    $export->track_id,
                    $export->id,
                ])
                : null,
        ];
    }

    /**
     * Autosave: persiste o estado completo das faixas e clips de um capítulo.
     * Estrutura esperada:
     * ['tracks' => [
     *     ['id' => int, 'name' => string, 'is_muted' => bool,
     *      'volume' => float (0-1), 'position' => int,
     *      'clips' => [['id' => int, 'start_time' => float, 'end_time' => float]]],
     * ]]
     */
    public function autosave(Request $request, Project $project, Chapter $chapter)
    {
        abort_unless($project->user_id === auth()->id(), 403);

        $validated = $request->validate([
            'tracks' => ['required', 'array'],
            'tracks.*.id' => ['required', 'integer'],
            'tracks.*.name' => ['required', 'string', 'max:255'],
            'tracks.*.is_muted' => ['required', 'boolean'],
            'tracks.*.volume' => ['required', 'numeric', 'between:0,1'],
            'tracks.*.position' => ['required', 'integer', 'min:0'],
            'tracks.*.clips' => ['required', 'array'],
            'tracks.*.clips.*.id' => ['required', 'integer'],
            'tracks.*.clips.*.start_time' => ['required', 'numeric', 'min:0'],
            'tracks.*.clips.*.end_time' => ['required', 'numeric', 'min:0'],
            'tracks.*.clips.*.media_offset' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $trackIds = $chapter->tracks()->pluck('id')->all();

        foreach ($validated['tracks'] as $trackData) {
            if (! in_array($trackData['id'], $trackIds, true)) {
                continue; // ignora faixas de outro capítulo
            }

            $chapter->tracks()
                ->whereKey($trackData['id'])
                ->update([
                    'name' => $trackData['name'],
                    'is_muted' => $trackData['is_muted'],
                    'volume' => $trackData['volume'],
                    'position' => $trackData['position'],
                ]);

            foreach ($trackData['clips'] as $clipData) {
                $existing = TrackClip::where('track_id', $trackData['id'])
                    ->whereKey($clipData['id'])
                    ->first();
                if (! $existing) {
                    continue;
                }
                // media_offset ausente no payload = mantém o gravado — NUNCA
                // zera (o offset é o "ponto de corte" da mídia; zerar faz o
                // clip voltar a tocar desde o início do arquivo)
                $existing->update([
                    'start_time' => $clipData['start_time'],
                    'end_time' => $clipData['end_time'],
                    'media_offset' => $clipData['media_offset'] ?? $existing->media_offset,
                ]);
            }
        }

        return response()->json(['saved_at' => now()->toIso8601String()]);
    }

    public function store(Request $request, Project $project, Chapter $chapter)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($chapter->project_id === $project->id, 404);

        $validated = $request->validate([
            'type' => ['required', 'in:audio,subtitle'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $chapter->tracks()->create([
            'type' => $validated['type'],
            'name' => $validated['name'],
        ]);

        return back();
    }

    /**
     * Reordena as faixas de um capítulo.
     * Recebe: ['order' => [trackId, trackId, ...]]
     */
    public function reorder(Request $request, Project $project, Chapter $chapter)
    {
        abort_unless($project->user_id === auth()->id(), 403);

        $validated = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['integer', 'exists:tracks,id'],
        ]);

        $trackIds = $chapter->tracks()->pluck('id')->all();
        // o frontend pode enviar apenas as faixas visíveis (sem a de vídeo);
        // valida apenas que todos os ids enviados pertencem ao capítulo
        abort_unless(count(array_intersect($validated['order'], $trackIds)) === count($validated['order']), 422);

        foreach ($validated['order'] as $index => $trackId) {
            $chapter->tracks()->where('id', $trackId)->update(['position' => $index]);
        }

        return back();
    }

    public function update(Request $request, Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'is_muted' => ['sometimes', 'boolean'],
            'volume' => ['sometimes', 'numeric', 'between:0,2'],
            'voice_id' => [
                'sometimes',
                'nullable',
                Rule::exists('voices', 'id')->where('user_id', auth()->id()),
            ],
            'reference_voice_id' => [
                'sometimes',
                'nullable',
                Rule::exists('reference_voices', 'id')->where('user_id', auth()->id()),
            ],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $track->update($validated);

        return back();
    }

    /**
     * Importa legenda .srt ou .ass/.ssa para uma faixa de legenda,
     * criando um clip por bloco. ASS/SSA é convertido para texto puro + tempos.
     */
    public function importSubtitle(Request $request, Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);
        abort_unless($track->type === 'subtitle', 422, 'A faixa precisa ser do tipo legenda.');

        // Sem regra mimes: o finfo não reconhece SRT (com BOM detecta
        // application/octet-stream) e reprovava uploads reais. O gate é a
        // extensão original do arquivo, checada abaixo.
        $request->validate([
            'subtitle' => ['required', 'file'],
        ]);

        $file = $request->file('subtitle');
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, ['srt', 'ass', 'ssa'], true)) {
            return back()->withErrors(['subtitle' => 'Envie um arquivo .srt, .ass ou .ssa.']);
        }

        try {
            $blocks = SubtitleParser::parse($file->getContent(), $extension);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['subtitle' => $e->getMessage()]);
        }

        if (empty($blocks)) {
            return back()->withErrors(['subtitle' => 'Nenhum bloco de legenda encontrado no arquivo.']);
        }

        // Remove clips existentes e cria um por bloco
        $track->clips()->delete();
        foreach ($blocks as $block) {
            $track->clips()->create([
                'start_time' => $block['start'],
                'end_time' => $block['end'],
                'content' => $block['text'],
            ]);
        }

        // Guarda o arquivo original
        $file->store("projects/{$project->id}/chapters/{$chapter->id}/subtitles", 'public');

        return back();
    }

    /**
     * Importa um arquivo de áudio (mp3, flac, wav, aac, ogg, opus, wma, m4a)
     * para uma faixa de áudio, criando um clip do tamanho do arquivo,
     * posicionado no playhead (ou onde o usuário soltar).
     */
    public function importAudio(Request $request, Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);
        abort_unless($track->type === 'audio', 422, 'A faixa precisa ser do tipo áudio.');

        $validated = $request->validate([
            'audio' => [
                'required',
                'file',
                'mimes:mp3,flac,wav,aac,ogg,opus,wma,m4a,mp4a,weba',
            ],
            'start_time' => ['nullable', 'numeric', 'min:0'],
        ]);

        $file = $validated['audio'];
        $folder = "projects/{$project->id}/chapters/{$chapter->id}/audio";
        $filename = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))
            .'-'.uniqid().'.'.strtolower($file->getClientOriginalExtension());

        $path = $file->storeAs($folder, $filename, 'public');

        // Duração real via ffprobe (confiável)
        $duration = $this->probeAudioDuration(Storage::disk('public')->path($path));
        if ($duration <= 0.0) {
            Storage::disk('public')->delete($path);

            return back()->withErrors(['audio' => 'Não foi possível ler o arquivo de áudio.']);
        }

        $startTime = (float) ($validated['start_time'] ?? 0);

        $track->clips()->create([
            'start_time' => $startTime,
            'end_time' => $startTime + $duration,
            'media_path' => $path,
            'media_offset' => 0,
        ]);

        return back();
    }

    /**
     * Conversão manual de timbre por clip ("Converter com STS", T5):
     * substitui o áudio pelo mesmo conteúdo no timbre da voz de referência
     * vinculada à faixa (sem voz canônica) ou da voz escolhida.
     */
    public function convertVoice(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($track->type === 'audio', 422, 'Conversão de voz é exclusiva de faixas de áudio.');
        abort_unless($clip->media_path !== null, 422, 'O clip não possui áudio para converter.');

        $validated = $request->validate([
            'voice_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('voices', 'id')->where('user_id', auth()->id()),
            ],
        ]);

        // Sem voz canônica escolhida, o timbre-alvo é a voz de referência
        // vinculada à faixa (fluxo "Converter com STS" do menu do clip)
        $voice = isset($validated['voice_id']) ? Voice::findOrFail($validated['voice_id']) : null;
        $hasTrackReference = $track->referenceVoice !== null;
        abort_unless(
            ($hasTrackReference && $voice === null) || $voice?->reference_audio_path !== null,
            422,
            'Conversão exige uma voz de referência vinculada à faixa ou uma voz escolhida com clipe de referência.',
        );

        $generation = ClipGeneration::create([
            'user_id' => $request->user()->id,
            'clip_id' => $clip->id,
            'track_id' => $track->id,
            'kind' => 'convert',
            'engine' => (string) config('engines.defaults.sts', 'chatterbox_vc'),
            'voice_id' => $voice?->id,
            'strategy' => 'sts_only',
        ]);
        ConvertClipVoiceSts::dispatch($generation);

        if ($request->wantsJson()) {
            return response()->json(['generation' => $generation->id, 'status' => $generation->status]);
        }

        return back()->with('status', 'Convertendo o timbre do clip com STS...');
    }

    /**
     * Resolve a engine de TTS do request (explícita → default do usuário →
     * config) e devolve [provider, nome, label]. Engines de nuvem e locais
     * (T4) compartilham o contrato TtsProvider.
     *
     * @return array{TtsProvider, string, string}
     */
    private function resolveTtsEngine(Request $request, ?string $engine)
    {
        $manager = app(TtsManager::class);

        abort_unless($engine === null || $manager->has($engine), 422, 'Engine desconhecida.');

        $engine ??= $manager->defaultEngine();

        return [$manager->engine($engine), $engine, (string) config("engines.tts.{$engine}.label", $engine)];
    }

    /**
     * Duração de um arquivo de áudio em segundos via ffprobe.
     */
    private function probeAudioDuration(string $absolutePath): float
    {
        return app(AudioProbe::class)->duration($absolutePath);
    }

    /**
     * Dispara a separação Vocal/Instrumental em background.
     * Ao concluir, o job cria as faixas 'Vocal' e 'Background'.
     */
    public function splitStems(Project $project, Chapter $chapter)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($chapter->original_video_path !== '', 422, 'Carregue um vídeo antes de separar o áudio.');

        SplitAudioStems::dispatch($chapter);

        return back()->with('status', 'Separando vocal e instrumental... você será notificado ao concluir.');
    }

    /**
     * Dispara a separação Vocal/Instrumental do áudio de um clip, em background.
     * Modos: 'vocal', 'instrumental' ou 'both'. Ao concluir, o job cria
     * faixas de áudio novas com os stems gerados.
     */
    public function splitClipStems(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($track->type === 'audio', 422, 'Separação é exclusiva de faixas de áudio.');
        abort_unless($clip->media_path !== null, 422, 'O clip selecionado não possui arquivo de áudio.');

        $validated = $request->validate([
            'mode' => ['required', 'in:vocal,instrumental,both'],
        ]);

        $split = ChapterSplit::create([
            'chapter_id' => $chapter->id,
            'clip_id' => $clip->id,
            'user_id' => auth()->id(),
            'mode' => $validated['mode'],
            'status' => 'processing',
        ]);

        SplitClipStems::dispatch($split);

        return response()->json([
            'id' => $split->id,
            'status' => $split->status,
            'mode' => $split->mode,
        ]);
    }

    /**
     * Status da separação de um clip (polling do frontend).
     */
    public function splitClipStemsStatus(Project $project, Chapter $chapter, ChapterSplit $split)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($split->chapter_id === $chapter->id, 404);
        abort_unless($split->user_id === auth()->id(), 403);

        return response()->json([
            'id' => $split->id,
            'status' => $split->status,
            'error' => $split->error,
        ]);
    }

    /**
     * Move um clip horizontalmente (altera start_time/end_time).
     */
    public function moveClip(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);

        $validated = $request->validate([
            'start_time' => ['required', 'numeric', 'min:0'],
        ]);

        $duration = (float) $clip->end_time - (float) $clip->start_time;
        $clip->update([
            'start_time' => $validated['start_time'],
            'end_time' => $validated['start_time'] + $duration,
        ]);

        return back();
    }

    /**
     * Substitui todos os clips de uma faixa pelo estado recebido (usado no undo).
     */
    public function syncClips(Request $request, Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);

        $validated = $request->validate([
            'clips' => ['required', 'array'],
            'clips.*.id' => ['required', 'integer'],
            'clips.*.start_time' => ['required', 'numeric', 'min:0'],
            'clips.*.end_time' => ['required', 'numeric', 'min:0'],
            'clips.*.media_offset' => ['nullable', 'numeric', 'min:0'],
        ]);

        $receivedIds = [];
        foreach ($validated['clips'] as $clipData) {
            if ($clipData['id'] > 0) {
                $receivedIds[] = $clipData['id'];
                $existing = TrackClip::where('track_id', $track->id)
                    ->whereKey($clipData['id'])
                    ->first();
                if (! $existing) {
                    continue;
                }
                // media_offset ausente no payload = mantém o gravado (o undo
                // de sessões antigas não envia) — NUNCA zera (o offset é o
                // "ponto de corte" da mídia; zerar faz o clip voltar a tocar
                // desde o início do arquivo — bug do 20/11/2026)
                $existing->update([
                    'start_time' => $clipData['start_time'],
                    'end_time' => $clipData['end_time'],
                    'media_offset' => $clipData['media_offset'] ?? $existing->media_offset,
                ]);
            } else {
                $track->clips()->create([
                    'start_time' => $clipData['start_time'],
                    'end_time' => $clipData['end_time'],
                    'media_offset' => $clipData['media_offset'] ?? 0,
                ]);
            }
        }
        // remove clips que não vieram no sync (ex: metade do split no undo)
        $track->clips()->whereNotIn('id', $receivedIds)->delete();

        return response()->json(['synced' => true]);
    }

    /**
     * Remove um clip individual.
     */
    public function destroyClip(Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);

        $clip->delete();

        return back();
    }

    /**
     * Divide um clip no tempo indicado (tecla 'S').
     */
    public function moveClipToTrack(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip, Track $targetTrack)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($targetTrack->chapter_id === $chapter->id, 404);
        abort_unless($track->type === $targetTrack->type, 422, 'Só é possível mover entre faixas do mesmo tipo.');

        $validated = $request->validate([
            'start_time' => ['required', 'numeric', 'min:0'],
        ]);

        $duration = (float) $clip->end_time - (float) $clip->start_time;
        $clip->update([
            'track_id' => $targetTrack->id,
            'start_time' => $validated['start_time'],
            'end_time' => $validated['start_time'] + $duration,
        ]);

        return back();
    }

    public function storeClip(Request $request, Project $project, Chapter $chapter, Track $track)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($track->chapter_id === $chapter->id, 404);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
            'start_time' => ['required', 'numeric', 'min:0'],
            'end_time' => ['required', 'numeric', 'min:0'],
        ]);

        $track->clips()->create($validated);

        return back();
    }

    /**
     * Divide um clip no tempo indicado (tecla 'S').
     */
    public function splitClip(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);

        $validated = $request->validate([
            'split_at' => ['required', 'numeric', 'min:0'],
        ]);

        $splitAt = round((float) $validated['split_at'], 3);
        $start = (float) $clip->start_time;
        $end = (float) $clip->end_time;

        // Fora do clip ou muito perto das bordas: ignora
        if ($splitAt <= $start + self::MIN_CLIP_DURATION || $splitAt >= $end - self::MIN_CLIP_DURATION) {
            return back();
        }

        $clip->update(['end_time' => $splitAt]);

        $rightClip = $track->clips()->create([
            'start_time' => $splitAt,
            'end_time' => $end,
            // metade direita começa onde a esquerda terminou dentro da mídia
            'media_offset' => (float) $clip->media_offset + ($splitAt - (float) $clip->start_time),
            'content' => $clip->content,
            'media_path' => $clip->media_path,
            'is_generated' => $clip->is_generated,
        ]);

        // O front cria a metade direita com id TEMPORÁRIO (split otimista):
        // devolve os ids reais para reconciliar o estado local — sem isso,
        // edições posteriores (trim/move) batem em id inexistente (404) e
        // o autosave ignora o clip para sempre
        if ($request->wantsJson()) {
            return response()->json([
                'left_id' => $clip->id,
                'right_id' => $rightClip->id,
            ]);
        }

        return back();
    }

    /**
     * Atualiza um clip: texto (legenda) e/ou tempos (start/end).
     */
    public function updateClip(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);

        $validated = $request->validate([
            'content' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'start_time' => ['sometimes', 'numeric', 'min:0'],
            'end_time' => ['sometimes', 'numeric', 'min:0'],
            'media_offset' => ['sometimes', 'numeric', 'min:0'],
        ]);

        if (isset($validated['start_time']) && isset($validated['end_time'])) {
            abort_unless($validated['end_time'] > $validated['start_time'], 422, 'Fim deve ser maior que o início.');
        }

        $clip->update($validated);

        return back();
    }

    /**
     * Gera (ou regera) o áudio da fala de um clip de legenda.
     * Recebe o texto (editável no modal) e o locutor (voz vinculada a uma
     * faixa de áudio). Se o clip de destino já possui content/media_path,
     * o estado anterior é arquivado em track_clip_histories.
     */
    public function generateAudio(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($track->type === 'subtitle', 422, 'Geração de áudio é exclusiva de clips de legenda.');

        $validated = $request->validate([
            'text' => ['required', 'string', 'max:5000'],
            'voice_id' => [
                'required',
                'integer',
                Rule::exists('voices', 'id')->where('user_id', auth()->id()),
            ],
            'target_track_id' => [
                'required',
                'integer',
                Rule::exists('tracks', 'id')->where('chapter_id', $chapter->id)->where('type', 'audio'),
            ],
            'engine' => ['nullable', 'string'],
            // Modelo de geração Fish Audio (radios do modal); outras engines
            // não enviam — null = usa o modelo das configurações
            'model' => ['nullable', 'string', Rule::in(array_keys((array) config('fish.models')))],
            // Prosódia do modal (19/11/2026): velocidade da API (0.5–2.0) e
            // tom em semitons (pós-geração). Range = range do próprio Fish
            'speed' => ['nullable', 'numeric', 'between:0.5,2'],
            'pitch' => ['nullable', 'numeric', 'between:-12,12'],
        ]);

        $targetTrack = Track::findOrFail($validated['target_track_id']);
        $voice = Voice::findOrFail($validated['voice_id']);

        // Engine de TTS: explícita no request → default do usuário → config.
        // Engines de nuvem e locais (T4) compartilham o mesmo contrato.
        [$provider, $engineName, $engineLabel] = $this->resolveTtsEngine($request, $validated['engine'] ?? null);
        $style = $request->input('style');
        abort_unless($style === null || array_key_exists($style, $provider->styles()), 422, 'Estilo inválido para a engine selecionada.');
        abort_unless($provider->isConfigured($request->user()), 422, $engineLabel.' indisponível — verifique Configurações → Engines (chave de API para nuvem, servidor ativo para motores locais).');
        try {
            // Drama-3/Fish Speech clonam por referência in-context: garante a
            // transcrição do clipe ANTES de validar — sem ela a voz seria
            // barrada aqui mesmo tendo clipe (o job transcreveria, mas só
            // depois do despacho). A transcrição fica salva na voz: as
            // gerações seguintes passam direto.
            VoiceReferenceTranscriber::ensureForEngine($voice, $engineName);
            $provider->assertVoice($voice);
        } catch (VoiceNotBoundException|\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        // Geração assíncrona: cria o registro de status e despacha o job
        // (engines locais passam pelo estágio loading + Model Registry).
        // Estratégia (T5): setting do usuário — 'tts' ou 'tts_sts'.
        $generation = ClipGeneration::create([
            'user_id' => $request->user()->id,
            'clip_id' => $clip->id,
            'track_id' => $track->id,
            'kind' => 'generate',
            'engine' => $engineName,
            'voice_id' => $voice->id,
            'style' => $style ?? 'normal',
            'strategy' => app(SettingsRepository::class)->get($request->user(), SettingKeys::GENERATION_STRATEGY) ?? 'tts',
            'text' => $validated['text'],
            'model' => $validated['model'] ?? null,
            'speed' => $validated['speed'] ?? null,
            'pitch' => $validated['pitch'] ?? null,
            'target_track_id' => $validated['target_track_id'],
        ]);
        GenerateClipAudio::dispatch($generation);

        if ($request->wantsJson()) {
            return response()->json(['generation' => $generation->id, 'status' => $generation->status]);
        }

        return back()->with('status', 'Gerando áudio para a faixa "'.$targetTrack->name.'"...');
    }

    /**
     * Regera o áudio de um clip de áudio gerado por IA (content e
     * media_path preenchidos). O estado atual é arquivado no histórico
     * antes de atualizar o próprio registro com o novo áudio/locutor/texto.
     */
    public function regenerateAudio(Request $request, Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($track->type === 'audio', 422, 'Regeneração é exclusiva de faixas de áudio.');
        abort_unless($clip->content !== null && $clip->media_path !== null, 422, 'O clip não possui áudio gerado para regenerar.');

        $validated = $request->validate([
            'text' => ['required', 'string', 'max:5000'],
            'voice_id' => [
                'required',
                'integer',
                Rule::exists('voices', 'id')->where('user_id', auth()->id()),
            ],
            'engine' => ['nullable', 'string'],
            'model' => ['nullable', 'string', Rule::in(array_keys((array) config('fish.models')))],
            // Prosódia do modal (19/11/2026) — mesmo contrato do generateAudio
            'speed' => ['nullable', 'numeric', 'between:0.5,2'],
            'pitch' => ['nullable', 'numeric', 'between:-12,12'],
        ]);

        $voice = Voice::findOrFail($validated['voice_id']);

        // Engine de TTS: explícita no request → default do usuário → config.
        [$provider, $engineName, $engineLabel] = $this->resolveTtsEngine($request, $validated['engine'] ?? null);
        $style = $request->input('style');
        abort_unless($style === null || array_key_exists($style, $provider->styles()), 422, 'Estilo inválido para a engine selecionada.');
        abort_unless($provider->isConfigured($request->user()), 422, $engineLabel.' indisponível — verifique Configurações → Engines (chave de API para nuvem, servidor ativo para motores locais).');
        try {
            // Mesma garantia do generateAudio: transcreve o clipe da voz
            // antes de validar (Drama-3/Fish Speech exigem example_text)
            VoiceReferenceTranscriber::ensureForEngine($voice, $engineName);
            $provider->assertVoice($voice);
        } catch (VoiceNotBoundException|\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        // Geração assíncrona (job replica a lógica síncrona original)
        $generation = ClipGeneration::create([
            'user_id' => $request->user()->id,
            'clip_id' => $clip->id,
            'track_id' => $track->id,
            'kind' => 'regenerate',
            'engine' => $engineName,
            'voice_id' => $voice->id,
            'style' => $style ?? 'normal',
            'strategy' => app(SettingsRepository::class)->get($request->user(), SettingKeys::GENERATION_STRATEGY) ?? 'tts',
            'text' => $validated['text'],
            'model' => $validated['model'] ?? null,
            'speed' => $validated['speed'] ?? null,
            'pitch' => $validated['pitch'] ?? null,
        ]);
        GenerateClipAudio::dispatch($generation);

        if ($request->wantsJson()) {
            return response()->json(['generation' => $generation->id, 'status' => $generation->status]);
        }

        return back()->with('status', 'Regerando o áudio do clip...');
    }

    /**
     * Status de uma geração de áudio (polling do editor).
     */
    public function generationStatus(Request $request, ClipGeneration $generation)
    {
        abort_unless($generation->user_id === $request->user()->id, 404);

        return response()->json([
            'id' => $generation->id,
            'status' => $generation->status,
            'stage' => $generation->stage,
            'steps' => $generation->plannedSteps(),
            'strategy' => $generation->strategy,
            'error' => $generation->error,
            'warning' => $generation->warning,
            'engine' => $generation->engine,
            'media_url' => $generation->status === 'ready' && $generation->media_path
                ? asset('storage/'.$generation->media_path)
                : null,
        ]);
    }

    /**
     * Histórico de áudios gerados de um clip (para o modal de duplo clique).
     * Inclui também o registro atual no topo (marcado current).
     */
    public function clipHistory(Project $project, Chapter $chapter, Track $track, TrackClip $clip)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($track->type === 'audio', 422);

        $voice = $clip->voice_id ? Voice::find($clip->voice_id) : null;

        $current = [
            'id' => null,
            'content' => $clip->content,
            'content_clean' => trim(preg_replace('/\[[^\]]*\]/', '', (string) $clip->content) ?? ''),
            'media_path' => $clip->media_path,
            'voice_name' => $voice?->name,
            'voice_avatar_url' => $voice?->avatar_url,
            'generated_at' => optional($clip->created_at)->toISOString(),
            'is_current' => true,
        ];

        $history = $clip->histories()
            ->orderByDesc('generated_at')
            ->get()
            ->map(function (TrackClipHistory $h) {
                $voice = $h->voice_id ? Voice::find($h->voice_id) : null;

                return [
                    'id' => $h->id,
                    'content' => $h->content,
                    'content_clean' => trim(preg_replace('/\[[^\]]*\]/', '', (string) $h->content) ?? ''),
                    'media_path' => $h->media_path,
                    'voice_name' => $voice?->name,
                    'voice_avatar_url' => $voice?->avatar_url,
                    'generated_at' => optional($h->generated_at)->toISOString(),
                    'is_current' => false,
                ];
            })->all();

        return response()->json(['current' => $current, 'history' => $history]);
    }

    /**
     * Usa um áudio do histórico no clip: arquiva o áudio atual no histórico
     * (sem duplicar, se o mesmo arquivo já estiver lá) e aplica os dados do
     * item escolhido ao clip, mantendo o tempo inicial.
     */
    public function useHistory(Project $project, Chapter $chapter, Track $track, TrackClip $clip, TrackClipHistory $history)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($clip->track_id === $track->id, 404);
        abort_unless($history->track_clip_id === $clip->id, 404);
        abort_unless($history->media_path !== null, 422, 'Item do histórico sem áudio.');

        // Arquiva o estado atual no histórico, se ainda não existir lá
        if ($clip->content !== null || $clip->media_path !== null) {
            ClipHistory::archive($clip);
        }

        // Duração real do áudio escolhido
        $absolute = Storage::disk('public')->path($history->media_path);
        $duration = file_exists($absolute) ? $this->probeAudioDuration($absolute) : 0.0;
        $startTime = (float) $clip->start_time;

        $clip->update([
            'content' => $history->content,
            'media_path' => $history->media_path,
            'media_offset' => 0,
            'voice_id' => $history->voice_id,
            'is_generated' => true,
            'end_time' => $duration > 0 ? $startTime + $duration : $clip->end_time,
        ]);

        return back()->with('status', 'Áudio do histórico aplicado à faixa.');
    }
}
