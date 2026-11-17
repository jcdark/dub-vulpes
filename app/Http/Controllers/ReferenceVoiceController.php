<?php

namespace App\Http\Controllers;

use App\Models\ReferenceVoice;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\FishAudioApi;
use App\Services\Sts\StsManager;
use App\Services\Sts\StsParams;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Biblioteca de vozes de referência do usuário (timbre-alvo do STS por track):
 * busca para o autocomplete do editor e cadastro com áudio + avatar — por
 * upload ou a partir de uma voz do catálogo Fish Audio (amostra baixada).
 */
class ReferenceVoiceController extends Controller
{
    /** Autocomplete: GET /reference-voices?q= → JSON (máx. 10, do usuário). */
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $voices = $request->user()->referenceVoices()
            // Busca tolerante: sem caixa alta e sem acento ("sombria" acha
            // "Referência Sombria"). PostgreSQL usa unaccent+ILIKE; o sqlite
            // dos testes não tem a função — LOWER LIKE cobre o caso dos dados
            ->when($q !== '', function ($query) use ($q) {
                $needle = '%'.mb_strtolower($q).'%';
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $query->whereRaw('unaccent(name) ILIKE unaccent(?)', [$needle]);
                } else {
                    $query->whereRaw('LOWER(name) LIKE ?', [$needle]);
                }
            })
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(fn (ReferenceVoice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'language' => $voice->language,
                'avatar_url' => $voice->avatar_url,
                'audio_url' => $voice->audio_url,
            ])
            ->values();

        return response()->json(['voices' => $voices]);
    }

    /** Lista completa da biblioteca (aba "Vozes de referência" da página Vozes). */
    public function all(Request $request)
    {
        $voices = $request->user()->referenceVoices()
            ->orderByDesc('created_at')
            ->get()
            ->map(function (ReferenceVoice $voice) {
                // Duração do clipe atual — o modal de acréscimo usa para
                // bloquear vozes que já completaram os 60 s
                $duration = null;
                if ($voice->audio_path && is_file($voice->absoluteAudioPath())) {
                    $duration = round((float) app(AudioProbe::class)->duration($voice->absoluteAudioPath()), 1);
                }

                return [
                    'id' => $voice->id,
                    'name' => $voice->name,
                    'language' => $voice->language,
                    'avatar_url' => $voice->avatar_url,
                    'audio_url' => $voice->audio_url,
                    'duration' => $duration,
                    // Faixas do material (o modal de edição remove/add)
                    'segments' => $duration !== null ? $this->segmentsOf($voice) : [],
                ];
            })
            ->values();

        return response()->json(['voices' => $voices]);
    }

    /**
     * Vozes de referência usadas recentemente: as vinculadas a faixas dos
     * projetos do usuário (a track mais recentemente tocada define a ordem),
     * sem repetição — alimenta a seção "Usadas recentemente" do modal.
     */
    public function recent(Request $request)
    {
        $voices = Track::query()
            ->whereNotNull('reference_voice_id')
            ->whereHas('chapter.project', fn ($query) => $query->where('user_id', $request->user()->id))
            ->with('referenceVoice')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Track $track) => $track->referenceVoice)
            ->filter()
            ->unique('id')
            ->take(6)
            ->map(fn (ReferenceVoice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'language' => $voice->language,
                'avatar_url' => $voice->avatar_url,
                'audio_url' => $voice->audio_url,
            ])
            ->values();

        return response()->json(['voices' => $voices]);
    }

    /** Cadastro (multipart): nome + áudio de referência + foto de avatar. */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:10'],
            'reference_audio' => ['required', 'file', 'mimes:mp3,wav,flac,ogg,m4a,webm', 'max:30720'],
            'avatar' => ['nullable', 'image', 'max:5120'],
        ]);

        $file = $request->file('reference_audio');

        $duration = app(AudioProbe::class)->duration($file->getRealPath());
        if ($duration < 3 || $duration > 60) {
            return response()->json([
                'ok' => false,
                'message' => 'Envie um clipe limpo de 5 a 30 segundos (mínimo 3, máximo 60).',
            ], 422);
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: 'wav');
        $audioPath = $file->storeAs('referencias', 'ref-'.uniqid().'.'.$extension, 'public');

        $voice = ReferenceVoice::create([
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'language' => $validated['language'] ?? null,
            'avatar_path' => $this->storeAvatar($request->file('avatar')),
            'audio_path' => $audioPath,
        ]);

        return $this->createdResponse($voice);
    }

    /**
     * Cadastro a partir de uma voz do catálogo Fish Audio: baixa a amostra
     * (vira o clipe de referência) e guarda a capa como avatar — sem upload
     * manual de áudio.
     */
    public function fromFish(Request $request)
    {
        $validated = $request->validate([
            'fish_voice_id' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:10'],
            'avatar' => ['nullable', 'image', 'max:5120'],
        ]);

        try {
            $model = app(FishAudioApi::class)->getModel($validated['fish_voice_id']);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => 'Erro ao consultar o Fish Audio: '.mb_substr($e->getMessage(), 0, 180),
            ], 502);
        }

        // A amostra vem do getModel como URL assinada do R2 (baixa no
        // servidor); fallback é a URL pública da task
        $sample = is_array($model['samples'][0] ?? null) ? $model['samples'][0] : [];
        $sampleUrl = $sample['audio'] ?? null;
        if (! is_string($sampleUrl) || $sampleUrl === '') {
            $taskId = $sample['task_id'] ?? null;
            $sampleUrl = is_string($taskId) && $taskId !== ''
                ? 'https://platform.r2.fish.audio/task/'.$taskId.'.mp3'
                : null;
        }
        if ($sampleUrl === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Esta voz não tem amostra disponível para baixar.',
            ], 422);
        }

        // CURLOPT_ENCODING '' = aceita/decodifica qualquer encoding suportado
        // pelo curl (o R2 do Fish responde com encoding que o Guzzle puro
        // rejeita com cURL error 61)
        $audio = Http::timeout(60)->withOptions(['curl' => [CURLOPT_ENCODING => '']])->get($sampleUrl);
        $audioBytes = $audio->body();
        if ($audio->failed() || strlen($audioBytes) < 1024) {
            return response()->json([
                'ok' => false,
                'message' => 'Não foi possível baixar a amostra do Fish Audio (HTTP '.$audio->status().').',
            ], 502);
        }

        // Mesma regra de duração do upload manual — grava em temp pro ffprobe
        $tmp = tempnam(sys_get_temp_dir(), 'fishdub-ref');
        file_put_contents($tmp, $audioBytes);
        $duration = app(AudioProbe::class)->duration($tmp);
        unlink($tmp);

        if ($duration < 3 || $duration > 60) {
            return response()->json([
                'ok' => false,
                'message' => 'A amostra desta voz tem '.round($duration, 1).'s — precisa ter entre 3 e 60 segundos.',
            ], 422);
        }

        $audioPath = 'referencias/ref-'.uniqid().'.mp3';
        Storage::disk('public')->put($audioPath, $audioBytes);

        $customName = $validated['name'] ?? null;
        $voice = ReferenceVoice::create([
            'user_id' => $request->user()->id,
            'name' => $customName !== null && $customName !== ''
                ? $customName
                : (string) ($model['title'] ?? 'Voz Fish Audio'),
            // Idioma: escolhido no modal; senão o informado pelo Fish Audio
            'language' => ($validated['language'] ?? '') !== ''
                ? $validated['language']
                : (is_string($model['languages'][0] ?? null) ? $model['languages'][0] : null),
            // Avatar recortado no cliente tem prioridade; senão usa a capa do
            // Fish (guardada como URL — o avatar_url repassa direto)
            'avatar_path' => $this->storeAvatar($request->file('avatar'))
                ?? $this->fishCoverUrl($model['cover_image'] ?? null),
            'audio_path' => $audioPath,
        ]);

        return $this->createdResponse($voice);
    }

    /**
     * Cadastro a partir de uma voz importada do ElevenLabs: baixa a prévia
     * (preview_url guardada no binding) e vira o clipe de referência.
     */
    public function fromElevenLabs(Request $request)
    {
        $validated = $request->validate([
            'voice_id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:10'],
            'avatar' => ['nullable', 'image', 'max:5120'],
        ]);

        $voice = Voice::where('user_id', $request->user()->id)
            ->whereHas('bindings', fn ($query) => $query->where('provider', 'elevenlabs'))
            ->find($validated['voice_id']);

        if ($voice === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Voz do ElevenLabs não encontrada — importe suas vozes em Configurações → Engines.',
            ], 404);
        }

        $binding = $voice->binding('elevenlabs');
        $metadata = is_array($binding?->metadata) ? $binding->metadata : [];
        $previewUrl = $metadata['preview_url'] ?? null;
        if (! is_string($previewUrl) || $previewUrl === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Esta voz não tem prévia disponível para baixar.',
            ], 422);
        }

        $audio = Http::timeout(60)->withOptions(['curl' => [CURLOPT_ENCODING => '']])->get($previewUrl);
        $audioBytes = $audio->body();
        if ($audio->failed() || strlen($audioBytes) < 1024) {
            return response()->json([
                'ok' => false,
                'message' => 'Não foi possível baixar a prévia do ElevenLabs (HTTP '.$audio->status().').',
            ], 502);
        }

        // Mesma regra de duração do upload manual — grava em temp pro ffprobe
        $tmp = tempnam(sys_get_temp_dir(), 'fishdub-ref');
        file_put_contents($tmp, $audioBytes);
        $duration = app(AudioProbe::class)->duration($tmp);
        unlink($tmp);

        if ($duration < 3 || $duration > 60) {
            return response()->json([
                'ok' => false,
                'message' => 'A prévia desta voz tem '.round($duration, 1).'s — precisa ter entre 3 e 60 segundos.',
            ], 422);
        }

        $extension = str_contains((string) $audio->header('Content-Type'), 'wav') ? 'wav' : 'mp3';
        $audioPath = 'referencias/ref-'.uniqid().'.'.$extension;
        Storage::disk('public')->put($audioPath, $audioBytes);

        $customName = $validated['name'] ?? null;
        $reference = ReferenceVoice::create([
            'user_id' => $request->user()->id,
            'name' => $customName !== null && $customName !== ''
                ? $customName
                : $voice->name,
            'language' => ($validated['language'] ?? '') !== '' ? $validated['language'] : $voice->language,
            'avatar_path' => $this->storeAvatar($request->file('avatar')) ?? $voice->avatar,
            'audio_path' => $audioPath,
        ]);

        return $this->createdResponse($reference);
    }

    /**
     * Cadastro a partir de uma voz canônica local (tabela voices): copia o
     * clipe de referência local e reutiliza nome, idioma e avatar — a voz
     * local continua existindo, a referência vira timbre-alvo do STS.
     */
    public function fromLocal(Request $request)
    {
        $validated = $request->validate([
            'voice_id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:10'],
            'avatar' => ['nullable', 'image', 'max:5120'],
        ]);

        $voice = Voice::where('user_id', $request->user()->id)->find($validated['voice_id']);

        if ($voice === null || ! $voice->reference_audio_path) {
            return response()->json([
                'ok' => false,
                'message' => 'Voz local não encontrada ou sem clipe de referência.',
            ], 404);
        }

        if (! Storage::disk('public')->exists($voice->reference_audio_path)) {
            return response()->json([
                'ok' => false,
                'message' => 'Arquivo de referência não encontrado.',
            ], 422);
        }

        $extension = strtolower(pathinfo($voice->reference_audio_path, PATHINFO_EXTENSION)) ?: 'wav';
        $audioPath = 'referencias/ref-'.uniqid().'.'.$extension;
        Storage::disk('public')->copy($voice->reference_audio_path, $audioPath);

        $customName = $validated['name'] ?? null;
        $reference = ReferenceVoice::create([
            'user_id' => $request->user()->id,
            'name' => $customName !== null && $customName !== '' ? $customName : $voice->name,
            'language' => ($validated['language'] ?? '') !== '' ? $validated['language'] : $voice->language,
            'avatar_path' => $this->storeAvatar($request->file('avatar')) ?? $voice->avatar,
            'audio_path' => $audioPath,
        ]);

        return $this->createdResponse($reference);
    }

    /** Edita uma voz de referência: nome e idioma (bandeira). */
    public function update(Request $request, ReferenceVoice $referenceVoice)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:10'],
            // Edição de imagem (modal de edição da voz de referência)
            'avatar' => ['nullable', 'image', 'max:5120'],
        ]);

        $referenceVoice->update([
            'name' => $validated['name'],
            'language' => $validated['language'] ?? null,
        ]);

        if ($avatar = $request->file('avatar')) {
            // Remove o avatar local antigo (URLs do Fish CDN ficam)
            $previous = $referenceVoice->getOriginal('avatar_path');
            if ($previous && ! str_starts_with($previous, 'http')) {
                Storage::disk('public')->delete($previous);
            }
            $referenceVoice->update(['avatar_path' => $this->storeAvatar($avatar)]);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Voz de referência atualizada.',
            'voice' => [
                'id' => $referenceVoice->id,
                'name' => $referenceVoice->name,
                'language' => $referenceVoice->language,
                'avatar_url' => $referenceVoice->avatar_url,
                'audio_url' => $referenceVoice->audio_url,
            ],
        ]);
    }

    /**
     * Calibração STS ATRELADA À VOZ (regra do dono, 16/11/2026): metadados
     * das engines (schema/padrões da config) + os overrides salvos NESTA voz.
     * A voz pode ter configuração para cada motor do catálogo (engines.php
     * → sts) — engines futuras já são atendidas sem mudança aqui.
     */
    public function stsParams(Request $request, ReferenceVoice $referenceVoice)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        return response()->json([
            'engines' => app(StsParams::class)->forReference($referenceVoice),
            'default' => app(StsManager::class)->defaultEngine($request->user()),
        ]);
    }

    /** Salva a configuração de UMA engine nesta voz (upsert, com clamp). */
    public function saveStsParams(Request $request, ReferenceVoice $referenceVoice, string $engine)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        if (config("engines.sts.{$engine}") === null) {
            return response()->json([
                'ok' => false,
                'message' => "Engine STS desconhecida: {$engine}",
            ], 404);
        }

        $params = app(StsParams::class);
        $overrides = $params->save(
            $referenceVoice,
            $engine,
            (array) $request->input('params', []),
        );

        return response()->json([
            'ok' => true,
            'message' => 'Configuração salva.',
            'engine' => $engine,
            'overrides' => $overrides,
            'params' => $params->effective($referenceVoice, $engine),
        ]);
    }

    /** Apaga a configuração da engine nesta voz (voltar ao padrão da config). */
    public function resetStsParams(Request $request, ReferenceVoice $referenceVoice, string $engine)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        if (config("engines.sts.{$engine}") === null) {
            return response()->json([
                'ok' => false,
                'message' => "Engine STS desconhecida: {$engine}",
            ], 404);
        }

        $params = app(StsParams::class);
        $params->reset($referenceVoice, $engine);

        return response()->json([
            'ok' => true,
            'message' => 'Padrões restaurados.',
            'engine' => $engine,
            'overrides' => [],
            'params' => $params->effective($referenceVoice, $engine),
        ]);
    }

    /**
     * Exclui uma voz de referência: remove o áudio (e o avatar quando é
     * arquivo local — capas Fish são URLs externas). Tracks vinculadas
     * ficam sem referência (FK nullOnDelete).
     */
    public function destroy(Request $request, ReferenceVoice $referenceVoice)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        Storage::disk('public')->delete($referenceVoice->audio_path);
        if ($referenceVoice->avatar_path && ! str_starts_with($referenceVoice->avatar_path, 'http')) {
            Storage::disk('public')->delete($referenceVoice->avatar_path);
        }
        $referenceVoice->delete();

        return response()->json([
            'ok' => true,
            'message' => 'Voz de referência excluída.',
        ]);
    }

    /** Resposta padrão de criação (mesma forma do store). */
    private function createdResponse(ReferenceVoice $voice)
    {
        return response()->json([
            'ok' => true,
            'message' => 'Voz de referência "'.$voice->name.'" criada.',
            'voice' => [
                'id' => $voice->id,
                'name' => $voice->name,
                'language' => $voice->language,
                'avatar_url' => $voice->avatar_url,
                'audio_url' => $voice->audio_url,
            ],
        ]);
    }

    /** Salva o avatar enviado (upload) — extensão original preservada. */
    private function storeAvatar($avatar): ?string
    {
        if (! $avatar) {
            return null;
        }

        return $avatar->storeAs(
            'referencias/avatars',
            'av-'.uniqid().'.'.strtolower($avatar->getClientOriginalExtension() ?: 'png'),
            'public',
        );
    }

    /** URL da capa da voz Fish (relativa → absoluta do CDN do catálogo). */
    private function fishCoverUrl(mixed $coverImage): ?string
    {
        if (! is_string($coverImage) || $coverImage === '') {
            return null;
        }

        return preg_match('#^https?://#i', $coverImage)
            ? $coverImage
            : 'https://public-platform.r2.fish.audio/'.$coverImage;
    }

    /**
     * Acréscimo de material a uma voz de referência EXISTENTE (pedido do
     * dono, 16/11/2026): o áudio do clip é CONCATENADO ao clipe atual da
     * voz até a referência completar 60 s — mais material de fala para a
     * conversão ter bom resultado. Estourou os 60 s? O trecho novo é
     * cortado para a referência ficar com no máximo 60 s. O material entra
     * como SEGMENTO no JSON da voz (o modal de edição remove um a um).
     */
    public function appendClip(Request $request, ReferenceVoice $referenceVoice)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'clip_id' => ['required', 'integer', 'min:1'],
        ]);

        $clip = TrackClip::find($validated['clip_id']);
        if ($clip === null || $clip->media_path === null) {
            abort(404, 'Clip não encontrado ou sem áudio.');
        }
        // Propriedade do clip: track → chapter → project → user
        if ($clip->track?->chapter?->project?->user_id !== $request->user()->id) {
            abort(403);
        }

        $clipPath = Storage::disk('public')->path($clip->media_path);
        if (! is_file($clipPath)) {
            abort(422, 'O arquivo de áudio do clip não foi encontrado no disco.');
        }

        try {
            $result = $this->appendMaterial($referenceVoice, $clipPath, basename($clip->media_path));
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json($result + ['success' => true]);
    }

    /**
     * Adiciona um áudio ENVIADO (modal de edição): mesmo fluxo do
     * appendClip — concatena até os 60 s e registra como segmento.
     */
    public function addAudio(Request $request, ReferenceVoice $referenceVoice)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'audio' => ['required', 'file', 'mimes:mp3,wav,flac,ogg,m4a,webm', 'max:30720'],
        ]);

        @mkdir(storage_path('app/tmp'), 0777, true);
        $stored = storage_path('app/tmp/add-ref-'.uniqid('', true).'.'.strtolower($validated['audio']->getClientOriginalExtension() ?: 'mp3'));
        $validated['audio']->move(dirname($stored), basename($stored));

        try {
            $result = $this->appendMaterial($referenceVoice, $stored, $validated['audio']->getClientOriginalName());
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        } finally {
            @unlink($stored);
        }

        return response()->json($result + ['success' => true]);
    }

    /**
     * Remove um segmento da referência (modal de edição): re-monta o
     * arquivo a partir das faixas restantes. Sem segmentos restantes, a
     * voz fica sem clipe.
     */
    public function removeSegment(Request $request, ReferenceVoice $referenceVoice, int $index)
    {
        abort_unless($referenceVoice->user_id === $request->user()->id, 403);

        $segments = $this->segmentsOf($referenceVoice);
        if (! isset($segments[$index])) {
            abort(404, 'Segmento não encontrado.');
        }

        array_splice($segments, $index, 1);
        $this->renderReference($referenceVoice, $segments);
        $referenceVoice->update(['segments' => $segments]);

        return response()->json([
            'success' => true,
            'message' => 'Áudio removido da referência.',
            'segments' => $segments,
            'audio_url' => $referenceVoice->audio_url,
            'duration' => $referenceVoice->audio_path ? round((float) app(AudioProbe::class)->duration($referenceVoice->absoluteAudioPath()), 1) : 0,
        ]);
    }

    /**
     * Núcleo do acréscimo: recorta o material ao restante dos 60 s,
     * concatena ao arquivo atual e registra a faixa como segmento.
     *
     * @return array{message: string, duration: float, segments: array}
     */
    private function appendMaterial(ReferenceVoice $referenceVoice, string $materialPath, string $label): array
    {
        $target = 60.0;
        $materialDuration = (float) app(AudioProbe::class)->duration($materialPath);
        if ($materialDuration <= 0) {
            throw new \RuntimeException('Não consegui ler a duração do áudio.');
        }

        $currentDuration = ($referenceVoice->audio_path && is_file($referenceVoice->absoluteAudioPath()))
            ? (float) app(AudioProbe::class)->duration($referenceVoice->absoluteAudioPath())
            : 0.0;
        $remaining = $target - min($currentDuration, $target);

        if ($remaining < 1.0) {
            throw new \RuntimeException('A voz de referência já está completa (60 s) — nada a acrescentar.');
        }

        $takeClip = min($materialDuration, $remaining);
        $tmpFile = $this->concatReference(
            $currentDuration > 0 ? $referenceVoice->absoluteAudioPath() : null,
            $materialPath,
            $currentDuration > 0 ? min($currentDuration, $target) : 0.0,
            $takeClip,
        );

        // Move para o disco público substituindo a referência anterior
        $extension = strtolower(pathinfo($tmpFile, PATHINFO_EXTENSION));
        $relative = 'referencias/ref-'.uniqid().'.'.$extension;
        if (! Storage::disk('public')->put($relative, (string) file_get_contents($tmpFile))) {
            abort(500, 'Não consegui salvar a nova referência.');
        }
        @unlink($tmpFile);

        $old = $referenceVoice->getOriginal('audio_path');
        // Segmentos: null = legado — o arquivo inteiro era o segmento 0
        $segments = $referenceVoice->segments;
        if ($segments === null) {
            $segments = $currentDuration > 0
                ? [['name' => 'Clipe atual', 'start' => 0.0, 'end' => round(min($currentDuration, $target), 2)]]
                : [];
        }
        $start = $segments !== [] ? (float) end($segments)['end'] : 0.0;
        $segments[] = ['name' => $label, 'start' => $start, 'end' => round($start + $takeClip, 2)];

        $referenceVoice->update(['audio_path' => $relative, 'segments' => $segments]);
        if ($old && $old !== $relative && Storage::disk('public')->exists($old)) {
            Storage::disk('public')->delete($old);
        }

        $total = (float) app(AudioProbe::class)->duration($referenceVoice->absoluteAudioPath());

        return [
            'message' => 'Referência atualizada: agora com '.round($total, 1).'s de áudio.',
            'duration' => round($total, 2),
            'segments' => $segments,
        ];
    }

    /**
     * Segmentos efetivos da voz: o JSON ou o legado (arquivo inteiro como
     * um único segmento implícito).
     *
     * @return array<int, array{name: string, start: float, end: float}>
     */
    private function segmentsOf(ReferenceVoice $referenceVoice): array
    {
        if ($referenceVoice->segments !== null && is_array($referenceVoice->segments)) {
            return $referenceVoice->segments;
        }

        $duration = ($referenceVoice->audio_path && is_file($referenceVoice->absoluteAudioPath()))
            ? (float) app(AudioProbe::class)->duration($referenceVoice->absoluteAudioPath())
            : 0.0;

        return $duration > 0
            ? [['name' => 'Clipe atual', 'start' => 0.0, 'end' => round($duration, 2)]]
            : [];
    }

    /**
     * Re-monta o arquivo da referência concatenando as faixas restantes
     * (um único input do arquivo atual, N cadeias atrim + concat).
     * Sem segmentos restantes: apaga o arquivo e a voz fica sem clipe.
     *
     * @param  array<int, array{name: string, start: float, end: float}>  $segments
     */
    private function renderReference(ReferenceVoice $referenceVoice, array $segments): void
    {
        $old = $referenceVoice->audio_path;

        if ($segments === []) {
            if ($old && Storage::disk('public')->exists($old)) {
                Storage::disk('public')->delete($old);
            }
            $referenceVoice->update(['audio_path' => null]);

            return;
        }

        $source = $referenceVoice->absoluteAudioPath();
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION) ?: 'mp3');
        $isWav = $extension === 'wav';
        $output = storage_path('app/tmp/render-ref-'.uniqid('', true).'.'.($isWav ? 'wav' : 'mp3'));
        @mkdir(storage_path('app/tmp'), 0777, true);

        $filters = [];
        foreach ($segments as $index => $segment) {
            $start = max(0.0, (float) $segment['start']);
            $end = (float) $segment['end'];
            $filters[] = "[0:a]atrim=start={$start}:end={$end},asetpts=PTS-STARTPTS,aresample=44100,aformat=sample_fmts=s16:channel_layouts=mono[s{$index}]";
        }
        // Rótulos dinâmicos: com UM segmento não há concat (o fix do
        // "More input link labels specified for filter 'concat'")
        if (count($segments) === 1) {
            $filters[] = '[s0]anull[out]';
        } else {
            $labels = implode('', array_map(fn ($index) => "[s{$index}]", array_keys($segments)));
            $filters[] = $labels.'concat=n='.count($segments).':v=0:a=1[out]';
        }

        $command = array_merge(
            [(string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $source],
            ['-filter_complex', implode(';', $filters), '-map', '[out]'],
            $isWav ? ['-c:a', 'pcm_s16le', $output] : ['-c:a', 'libmp3lame', '-b:a', '128k', $output],
        );

        $process = new Process($command);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($output)) {
            throw new \RuntimeException('Falha ao re-montar a referência: '
                .mb_substr($process->getErrorOutput(), -400));
        }

        $relative = 'referencias/ref-'.uniqid().'.'.$extension;
        Storage::disk('public')->put($relative, (string) file_get_contents($output));
        @unlink($output);
        $referenceVoice->update(['audio_path' => $relative]);
        if ($old && $old !== $relative && Storage::disk('public')->exists($old)) {
            Storage::disk('public')->delete($old);
        }
    }

    /**
     * Concatena o clipe atual da voz (limitado a $currentTake s) com o
     * áudio do clip (limitado a $clipTake s) via ffmpeg — sem clipe atual,
     * só o trecho do clip. AMBAS as cadeias normalizam 44,1 kHz mono s16
     * antes do concat (taxas diferentes entre os arquivos travariam o
     * filtro) e a saída mantém o formato do material (wav → pcm s16;
     * demais → mp3 128k). Vai para storage/app/tmp.
     *
     * @return string caminho do arquivo gerado
     */
    private function concatReference(?string $currentFile, string $clipFile, float $currentTake, float $clipTake): string
    {
        $extension = $currentFile !== null
            ? strtolower(pathinfo($currentFile, PATHINFO_EXTENSION) ?: 'mp3')
            : strtolower(pathinfo($clipFile, PATHINFO_EXTENSION) ?: 'mp3');
        $isWav = $extension === 'wav';
        $output = storage_path('app/tmp/append-reference-'.uniqid('', true).'.'.($isWav ? 'wav' : 'mp3'));
        @mkdir(storage_path('app/tmp'), 0777, true);

        $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
        $inputs = [];
        $filters = [];

        // Índices REAIS dos inputs: o clipe atual só entra se tiver trecho
        // a aproveitar (sem isso, o clip virava input 0 e o filtro pedia
        // [1:a] — ffmpeg fatal "matches no streams")
        if ($currentFile !== null && $currentTake > 0) {
            $inputs[] = $currentFile;
            $filters[] = "[0:a]atrim=0:{$currentTake},asetpts=PTS-STARTPTS,aresample=44100,aformat=sample_fmts=s16:channel_layouts=mono[a0]";
        }

        $inputs[] = $clipFile;
        $filters[] = ($currentFile !== null && $currentTake > 0 ? '[1:a]' : '[0:a]')
            .'atrim=0:'.max(0.1, $clipTake).',asetpts=PTS-STARTPTS,aresample=44100,aformat=sample_fmts=s16:channel_layouts=mono[a1]';

        $filters[] = ($currentFile !== null && $currentTake > 0)
            ? '[a0][a1]concat=n=2:v=0:a=1[out]'
            : '[a1]anull[out]';

        $command = array_merge(
            [$ffmpeg, '-y'],
            array_reduce($inputs, fn (array $carry, string $file) => array_merge($carry, ['-i', $file]), []),
            ['-filter_complex', implode(';', $filters), '-map', '[out]'],
            $isWav
                ? ['-c:a', 'pcm_s16le', $output]
                : ['-c:a', 'libmp3lame', '-b:a', '128k', $output],
        );

        $process = new Process($command);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($output)) {
            // Cauda do stderr: o erro real do ffmpeg (o banner do topo só
            // ocupa a mensagem do usuário)
            throw new \RuntimeException('Falha ao montar a referência estendida: '
                .mb_substr($process->getErrorOutput(), -400));
        }

        return $output;
    }
}
