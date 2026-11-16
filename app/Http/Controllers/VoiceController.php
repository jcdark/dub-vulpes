<?php

namespace App\Http\Controllers;

use App\Jobs\TranscribeVoiceReference;
use App\Models\TrackClip;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\ElevenLabs\ElevenLabsClient;
use App\Services\EngineResidency;
use App\Services\Engines\EngineCredentials;
use App\Services\FishAudioApi;
use App\Services\LocalModelManager;
use App\Services\Tts\TtsManager;
use App\Services\VoiceLocalClipResolver;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\Process\Process;

class VoiceController extends Controller
{
    public function index(Request $request)
    {
        // Sem credencial Fish vinculada, o catálogo do Fish Audio não é
        // consultado nem exibido — a página mostra só as vozes locais.
        $fishAudioConfigured = app(EngineCredentials::class)
            ->resolve($request->user(), 'fish') !== null;

        if (! $fishAudioConfigured) {
            return Inertia::render('Voices/Index', [
                'result' => ['items' => [], 'total' => 0, 'has_more' => false],
                'filters' => $request->only(['search', 'sort_by', 'language', 'page_number']),
                'error' => null,
                'localVoices' => $this->localVoices($request),
                'localEngines' => $this->localEngines(),
                'fishAudioConfigured' => false,
            ]);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'sort_by' => ['nullable', 'string', 'in:score,created_at,like_count,task_count'],
            'language' => ['nullable', 'string', 'max:50'],
            'page_number' => ['nullable', 'integer', 'min:1'],
            'self' => ['nullable', 'boolean'],
        ]);

        $params = [
            'page_size' => 50,
            'page_number' => (int) ($validated['page_number'] ?? 1),
            'sort_by' => $validated['sort_by'] ?? 'score',
        ];
        if (! empty($validated['search'])) {
            $params['title'] = $validated['search'];
        }
        if (! empty($validated['language'])) {
            $params['language'] = $validated['language'];
        }
        if (! empty($validated['self'])) {
            $params['self'] = true;
        }

        try {
            // O catálogo é a chamada mais lenta da página (API do Fish ~3s):
            // cache curto por combinação de filtros para a navegação ser ágil
            $result = Cache::remember(
                'fishdub.voices.catalog.'.md5((string) json_encode($params)),
                now()->addMinutes(5),
                fn () => FishAudioApi::make()->listModels($params),
            );
            $error = null;
        } catch (\Throwable $e) {
            $result = ['items' => [], 'total' => 0, 'has_more' => false];
            $error = $e->getMessage();
        }

        return Inertia::render('Voices/Index', [
            'result' => $result,
            'filters' => $request->only(['search', 'sort_by', 'language', 'page_number']),
            'error' => $error,
            'localVoices' => $this->localVoices($request),
            'localEngines' => $this->localEngines(),
            'fishAudioConfigured' => true,
        ]);
    }

    /** Engines TTS locais ATIVAS (config/engines.php) para o select da voz local. */
    protected function localEngines(): array
    {
        return collect(config('engines.tts', []))
            ->filter(fn ($config) => ($config['kind'] ?? null) === 'local')
            ->filter(fn ($config) => ($config['enabled'] ?? true) !== false)
            ->map(fn ($config, $id) => ['id' => $id, 'label' => $config['label']])
            ->values()
            ->all();
    }

    /**
     * Motores disponíveis para o "Criar Voz" (voice design). As nuvens só
     * entram no seletor com a chave configurada (própria ou global); Qwen3 e
     * OmniVoice são locais e entram sempre.
     */
    public function designEngines(Request $request)
    {
        $credentials = app(EngineCredentials::class);

        // Engines locais de design exigem o ambiente do ai-runner preparado
        // (mesma condição do gate de boot do sidecar): no pacote, sem o
        // env-profile o runner morre no import (fastapi ausente) e o "Criar
        // Voz" virava "Server Error" (espera de 30 s sobre runner morto).
        // OmniVoice não tem design no runner (404) — é engine de geração.
        $localDesignReady = config('app.debug') === true
            || is_file(storage_path('app/env-profile.json'));

        return response()->json([
            'fish' => $credentials->resolve($request->user(), 'fish') !== null,
            'elevenlabs' => $credentials->resolve($request->user(), 'elevenlabs') !== null,
            'qwen3' => $localDesignReady,
            'omnivoice' => false,
        ]);
    }

    /** Vozes já importadas do ElevenLabs (para a aba do modal de referência). */
    public function elevenlabsVoices(Request $request)
    {
        $voices = Voice::where('user_id', $request->user()->id)
            ->whereHas('bindings', fn ($query) => $query->where('provider', 'elevenlabs'))
            ->with('bindings')
            ->orderBy('name')
            ->get()
            ->map(function (Voice $voice) {
                $binding = $voice->binding('elevenlabs');
                $metadata = is_array($binding?->metadata) ? $binding->metadata : [];

                return [
                    'id' => $voice->id,
                    'name' => $voice->name,
                    'category' => $metadata['category'] ?? null,
                    'preview_url' => $metadata['preview_url'] ?? null,
                ];
            })
            ->values();

        return response()->json(['voices' => $voices]);
    }

    /**
     * Vozes canônicas do usuário (tabela voices) com capabilities.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function localVoices(Request $request): array
    {
        return Voice::where('user_id', $request->user()->id)
            ->with('bindings')
            ->orderBy('name')
            ->get()
            ->map(fn (Voice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'description' => $voice->description,
                'avatar_url' => $voice->avatar_url,
                'reference_audio_path' => $voice->reference_audio_path,
                'fish_audio_voice_id' => $voice->fish_audio_voice_id,
                'example_text' => $voice->example_text,
                'local_engine' => $voice->local_engine,
                'language' => $voice->language,
                'tags' => $voice->tags ?? [],
                'created_at' => $voice->created_at?->toISOString(),
                'updated_at' => $voice->updated_at?->toISOString(),
                // Prévia do ElevenLabs (binding) funciona como amostra do card
                'preview_url' => $this->elevenlabsPreviewUrl($voice),
                'capabilities' => $voice->capabilities,
                // Motores em que a voz pode gerar áudio (badges e filtro da
                // página Vozes): nuvem pelo binding, locais pelo clipe
                'engines' => $this->enginesOfVoice($voice),
            ])
            ->all();
    }

    /** URL de prévia do binding ElevenLabs da voz (se houver). */
    protected function elevenlabsPreviewUrl(Voice $voice): ?string
    {
        $metadata = $voice->binding('elevenlabs')?->metadata;

        return is_array($metadata) && is_string($metadata['preview_url'] ?? null)
            ? $metadata['preview_url']
            : null;
    }

    /**
     * Ids de engines em que a voz consegue gerar áudio: fish/elevenlabs pelo
     * binding pronto; chatterbox/qwen3 exigem o clipe de referência; Fish
     * Speech v1/v2 exigem clipe + texto de exemplo.
     *
     * @return array<int, string>
     */
    protected function enginesOfVoice(Voice $voice): array
    {
        $engines = [];

        if ($voice->fish_audio_voice_id !== null
            || (string) ($voice->binding('fish')?->provider_voice_id ?? '') !== ''
        ) {
            $engines[] = 'fish';
        }

        if ((string) ($voice->binding('elevenlabs')?->provider_voice_id ?? '') !== '') {
            $engines[] = 'elevenlabs';
        }

        if ($voice->reference_audio_path !== null) {
            $engines[] = 'chatterbox';
            $engines[] = 'qwen3';
            $engines[] = 'omnivoice';

            if ($voice->example_text !== null) {
                $engines[] = 'fish_speech_v1';
                $engines[] = 'fish_speech_v2';
            }
        }

        // Só expõe engines ativas (enabled=false, ex.: Fish Speech V2 em
        // desenvolvimento, não vira badge/opção) — genérico para reabilitar
        // bastando flipar o flag na config
        return collect($engines)
            ->filter(fn ($id) => config("engines.tts.{$id}.enabled", true) !== false)
            ->values()
            ->all();
    }

    public function myVoices(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'page_number' => ['nullable', 'integer', 'min:1'],
        ]);

        $params = [
            'page_size' => 50,
            'page_number' => (int) ($validated['page_number'] ?? 1),
            'self' => true,
        ];
        if (! empty($validated['search'])) {
            $params['title'] = $validated['search'];
        }

        try {
            $result = FishAudioApi::make()->listModels($params);
            $error = null;
        } catch (\Throwable $e) {
            $result = ['items' => [], 'total' => 0, 'has_more' => false];
            $error = $e->getMessage();
        }

        // O seletor "Escolher Locutor" carrega o catálogo self por scroll
        // infinito (fetch JSON página a página)
        if ($request->wantsJson()) {
            return response()->json([
                'items' => $result['items'] ?? [],
                'total' => $result['total'] ?? 0,
                'has_more' => $result['has_more'] ?? false,
                'error' => $error,
            ]);
        }

        return Inertia::render('Voices/Index', [
            'result' => $result,
            'filters' => $request->only(['search', 'page_number']),
            'onlyMine' => true,
            'error' => $error,
            'localVoices' => $this->localVoices($request),
            'localEngines' => $this->localEngines(),
        ]);
    }

    /**
     * Cria uma voz local canônica: upload do clipe de referência (5–60 s)
     * + texto de exemplo. Funciona com engines locais (T4/T5) e pode ser
     * habilitada no Fish Audio com 1 clique (enableFish).
     */
    public function storeLocal(Request $request)
    {
        $localEngines = collect(config('engines.tts', []))
            ->filter(fn ($config) => ($config['kind'] ?? null) === 'local')
            ->filter(fn ($config) => ($config['enabled'] ?? true) !== false)
            ->keys()
            ->all();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'reference_audio' => ['required', 'file', 'mimes:mp3,wav,flac,ogg,m4a', 'max:30720'],
            'example_text' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'local_engine' => ['nullable', 'string', Rule::in($localEngines)],
            // Mesmos campos do modelo Fish Audio: idioma (bandeira PT-BR/PT-PT
            // etc.), tags e capa/avatar
            'language' => ['nullable', 'string', 'max:10'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:50'],
            'avatar' => ['nullable', 'image', 'max:5120'],
            // Replicação opcional no Fish Audio (pedido do dono, 16/11/2026)
            'replicate_fish' => ['nullable', 'boolean'],
        ]);

        $file = $request->file('reference_audio');

        $duration = app(AudioProbe::class)->duration($file->getRealPath());
        if ($duration < 5 || $duration > 60) {
            return back()->withErrors(['reference_audio' => 'Envie um clipe limpo de 10 a 30 segundos (mínimo 5, máximo 60).']);
        }

        $voice = Voice::create([
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'example_text' => $validated['example_text'] ?? null,
            'local_engine' => $validated['local_engine'] ?? null,
            'language' => $validated['language'] ?? null,
            'tags' => $validated['tags'] ?? null,
        ]);

        $extension = strtolower($file->getClientOriginalExtension() ?: 'wav');
        $filename = 'reference-'.uniqid().'.'.$extension;
        $path = $file->storeAs("voices/{$voice->id}", $filename, 'public');

        $voice->update(['reference_audio_path' => $path]);

        if ($avatar = $request->file('avatar')) {
            $voice->update([
                'avatar' => $avatar->storeAs(
                    "voices/{$voice->id}",
                    'avatar-'.uniqid().'.'.strtolower($avatar->getClientOriginalExtension() ?: 'png'),
                    'public',
                ),
            ]);
        }

        // Replicação opcional no Fish Audio: modelo PRIVADO na conta do
        // usuário. Erro da nuvem NÃO derruba a criação da voz — o resultado
        // vai no flash para o modal exibir
        $fishStatus = '';
        if (! empty($validated['replicate_fish'])) {
            $fishResult = $this->enableFishForVoice($voice);
            $fishStatus = $fishResult['ok']
                ? ' — Replicada no Fish Audio como privada.'
                : ' — A replicação no Fish Audio falhou: '.$fishResult['message'];
        }

        return back()->with('status', 'Voz local "'.$voice->name.'" criada.'.$fishStatus);
    }

    /**
     * Edita uma voz canônica local (tabela voices): nome, descrição, idioma
     * (bandeira), texto de exemplo e avatar — sem tocar nas APIs de nuvem.
     */
    public function updateLocal(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'example_text' => ['nullable', 'string', 'max:1000'],
            'language' => ['nullable', 'string', 'max:10'],
            'avatar' => ['nullable', 'image', 'max:5120'],
        ]);

        $voice->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'example_text' => $validated['example_text'] ?? null,
            'language' => $validated['language'] ?? null,
        ]);

        if ($avatar = $request->file('avatar')) {
            if ($voice->avatar && ! str_starts_with($voice->avatar, 'http')) {
                Storage::disk('public')->delete($voice->avatar);
            }
            $voice->update([
                'avatar' => $avatar->storeAs(
                    "voices/{$voice->id}",
                    'avatar-'.uniqid().'.'.strtolower($avatar->getClientOriginalExtension() ?: 'png'),
                    'public',
                ),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voz atualizada com sucesso!',
            'voice' => [
                'id' => $voice->id,
                'name' => $voice->name,
                'language' => $voice->language,
            ],
        ]);
    }

    /**
     * Transcreve o clipe de referência da voz (WhisperX via fila) e grava o
     * texto em example_text — botão "Transcrever áudio" do modal de edição.
     * É o mesmo texto que Drama-3/Fish Speech exigem para clonar por
     * referência in-context (sem ele a geração transcreve sozinha antes).
     */
    public function transcribeReference(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        // Sem clipe local (voz clonada no Fish online, importada do
        // ElevenLabs…): baixa a amostra disponível e grava como clipe
        // canônico — a transcrição precisa do áudio em disco
        $clip = VoiceLocalClipResolver::ensure($voice);
        abort_if($clip === null, 422, 'A voz não tem áudio para transcrever — nenhuma amostra disponível (Fish/ElevenLabs).');

        // Uma transcrição por voz: duplo clique não empilha job
        $key = TranscribeVoiceReference::statusKey($voice->id);
        $status = Cache::store('database')->get($key);
        if (is_array($status) && in_array($status['status'] ?? null, ['queued', 'running'], true)) {
            return response()->json(['ok' => true, 'status' => 'running']);
        }

        Cache::store('database')->put($key, ['status' => 'queued'], now()->addMinutes(15));
        TranscribeVoiceReference::dispatch($voice);

        return response()->json(['ok' => true, 'status' => 'queued']);
    }

    /** Status da transcrição do clipe (polling do modal de edição). */
    public function transcribeReferenceStatus(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        $status = Cache::store('database')->get(TranscribeVoiceReference::statusKey($voice->id));

        if (! is_array($status)) {
            // Sem chave (nunca rodou ou expirou): o texto atual decide
            return response()->json([
                'status' => $voice->example_text !== null ? 'done' : 'idle',
                'example_text' => $voice->example_text,
            ]);
        }

        if (($status['status'] ?? null) === 'done') {
            $voice->refresh();

            return response()->json([
                'status' => 'done',
                'example_text' => $voice->example_text,
            ]);
        }

        return response()->json($status);
    }

    /**
     * Áudio de referência da voz para o player do modal de edição: serve o
     * clipe local e, quando ele não existe, baixa a amostra disponível (Fish
     * online / ElevenLabs) e grava como clipe canônico antes de servir — o
     * modal TEM sempre o áudio que o card toca.
     */
    public function referenceAudio(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        $clip = VoiceLocalClipResolver::ensure($voice);
        abort_if($clip === null, 404, 'A voz não tem áudio de referência.');

        return response()->file(Storage::disk('public')->path($clip));
    }

    /**
     * Exclui uma voz canônica local: remove bindings, arquivos (referência e
     * avatar) e a própria voz. Clips vinculados ficam com voice_id nulo (FK).
     * Se a voz também existe no Fish Audio, o espelho na nuvem é mantido.
     */
    public function destroyLocal(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        $voice->bindings()->delete();

        if ($voice->reference_audio_path) {
            Storage::disk('public')->delete($voice->reference_audio_path);
        }
        if ($voice->avatar && ! str_starts_with($voice->avatar, 'http')) {
            Storage::disk('public')->delete($voice->avatar);
        }
        Storage::disk('public')->deleteDirectory("voices/{$voice->id}");

        $voice->delete();

        return response()->json([
            'success' => true,
            'message' => 'Voz excluída com sucesso!',
        ]);
    }

    /**
     * Habilita uma voz canônica no Fish Audio: envia o clipe de referência
     * local para a nuvem (mesmo multipart do clonar) e guarda o id no
     * binding fish + coluna legada (compatível com o fluxo atual).
     */
    public function enableFish(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        $result = $this->enableFishForVoice($voice);
        if ($result['ok']) {
            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'fish_voice_id' => $result['fish_voice_id'],
                'capabilities' => $voice->fresh()->capabilities,
            ]);
        }

        abort(422, $result['message']);
    }

    /**
     * Envia o clipe de referência da voz para o Fish Audio (modelo PRIVADO
     * na conta do usuário) e vincula o id de volta — a ponte que habilita a
     * voz na nuvem Fish. Compartilhado pelo endpoint enableFish e pela
     * replicação opcional do storeLocal (checkbox "Replicar no Fish Audio").
     * Retorna o resultado estruturado para que a criação da voz NUNCA
     * falhe por erro da nuvem.
     *
     * @return array{ok: bool, message: string, fish_voice_id?: string}
     */
    private function enableFishForVoice(Voice $voice): array
    {
        if (! $voice->reference_audio_path) {
            return ['ok' => false, 'message' => 'A voz precisa de um clipe de referência local.'];
        }

        $reference = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($reference)) {
            return ['ok' => false, 'message' => 'Arquivo de referência não encontrado.'];
        }

        $fields = [
            'title' => $voice->name,
            'description' => $voice->description,
            'visibility' => 'private',
            'texts' => array_values(array_filter([$voice->example_text])),
            'enhance_audio_quality' => true,
            'generate_sample' => false,
        ];

        try {
            $model = app(FishAudioApi::class)->createModel($fields, [
                [
                    'name' => basename($reference),
                    'path' => $reference,
                    'mime' => (mime_content_type($reference) ?: 'audio/mpeg'),
                ],
            ]);
        } catch (\Throwable $e) {
            $voice->bindings()->updateOrCreate(
                ['provider' => 'fish'],
                ['status' => 'error', 'metadata' => ['message' => mb_substr($e->getMessage(), 0, 500)]],
            );

            return ['ok' => false, 'message' => 'Erro ao habilitar a voz no Fish Audio: '.$e->getMessage()];
        }

        $fishId = (string) ($model['_id'] ?? $model['id'] ?? '');
        if ($fishId === '') {
            return ['ok' => false, 'message' => 'O Fish Audio não retornou o id da voz criada.'];
        }

        $voice->bindings()->updateOrCreate(
            ['provider' => 'fish'],
            ['provider_voice_id' => $fishId, 'status' => 'ready', 'metadata' => null],
        );
        // Retroalimenta a coluna legada até a T4 consolidar a leitura por binding
        $voice->update(['fish_audio_voice_id' => $fishId]);

        return ['ok' => true, 'message' => 'Voz habilitada no Fish Audio!', 'fish_voice_id' => $fishId];
    }

    /**
     * Acréscimo de material a uma voz de referência EXISTENTE (pedido do
     * dono, 16/11/2026): o áudio do clip é CONCATENADO ao clipe atual da
     * voz até a referência completar 60 s — mais material de fala para a
     * clonagem ter bom resultado. Estourou os 60 s? O trecho novo é cortado
     * para a referência ficar com no máximo 60 s. Ao final dispara a
     * retranscrição async (Drama-3/Fish Speech exigem o texto do clipe
     * completo, e o texto antigo ficou obsoleto com o novo material).
     */
    public function appendReference(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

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

        $clipDuration = (float) app(AudioProbe::class)->duration($clipPath);
        if ($clipDuration <= 0) {
            abort(422, 'Não consegui ler a duração do áudio do clip.');
        }

        $target = 60.0;
        $currentPath = $voice->reference_audio_path;
        $currentFile = $currentPath ? Storage::disk('public')->path($currentPath) : null;
        $hasCurrent = $currentFile !== null && is_file($currentFile);

        try {
            if ($hasCurrent) {
                $currentDuration = (float) app(AudioProbe::class)->duration($currentFile);
                $effective = min($currentDuration, $target);
                $remaining = $target - $effective;

                if ($remaining < 1.0) {
                    return response()->json([
                        'complete' => true,
                        'message' => 'A voz de referência já está completa (60 s) — nada a acrescentar.',
                    ]);
                }

                $tmpFile = $this->concatReference($currentFile, $clipPath, $effective, min($clipDuration, $remaining));
            } else {
                // Voz sem clipe: o áudio do clip vira a referência (até 60 s)
                $tmpFile = $this->concatReference(null, $clipPath, 0.0, min($clipDuration, $target));
            }

            // Move para o disco público substituindo a referência anterior
            $extension = strtolower(pathinfo($tmpFile, PATHINFO_EXTENSION));
            $relative = "voices/{$voice->id}/reference-".uniqid().'.'.$extension;
            if (! Storage::disk('public')->put($relative, (string) file_get_contents($tmpFile))) {
                abort(500, 'Não consegui salvar a nova referência.');
            }
            @unlink($tmpFile);

            $old = $voice->getOriginal('reference_audio_path');
            $voice->update(['reference_audio_path' => $relative]);
            if ($old && $old !== $relative && Storage::disk('public')->exists($old)) {
                Storage::disk('public')->delete($old);
            }
        } finally {
            if (isset($tmpFile) && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }

        // Re-transcrição async: o example_text precisa cobrir o material novo
        TranscribeVoiceReference::dispatch($voice);

        $total = (float) app(AudioProbe::class)->duration(Storage::disk('public')->path($relative));

        return response()->json([
            'success' => true,
            'message' => 'Referência atualizada: agora com '.round($total, 1).'s de áudio.',
            'duration' => round($total, 2),
            'reference_audio_path' => $relative,
        ]);
    }

    /**
     * Concatena o clipe atual da voz (limitado a $currentTake s) com o
     * áudio do clip (limitado a $clipTake s) via ffmpeg — sem clipe atual,
     * só o trecho do clip. A saída mantém o formato do material (wav → pcm
     * s16; demais → mp3 128k) e vai para storage/app/tmp.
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
        $command = [$ffmpeg, '-y'];
        $filters = [];

        if ($currentFile !== null && $currentTake > 0) {
            $command[] = '-i';
            $command[] = $currentFile;
            $filters[] = "[0:a]atrim=0:{$currentTake},asetpts=PTS-STARTPTS[a0]";
        }

        $command[] = '-i';
        $command[] = $clipFile;
        $filters[] = '[1:a]atrim=0:'.max(0.1, $clipTake).',asetpts=PTS-STARTPTS[a1]';

        $filters[] = ($currentFile !== null && $currentTake > 0)
            ? '[a0][a1]concat=n=2:v=0:a=1[out]'
            : '[a1]anull[out]';

        $command[] = '-filter_complex';
        $command[] = implode(';', $filters);
        $command[] = '-map';
        $command[] = '[out]';
        if ($isWav) {
            $command[] = '-c:a';
            $command[] = 'pcm_s16le';
        } else {
            $command[] = '-c:a';
            $command[] = 'libmp3lame';
            $command[] = '-b:a';
            $command[] = '128k';
        }
        $command[] = $output;

        $process = new Process($command);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($output)) {
            throw new \RuntimeException('Falha ao montar a referência estendida: '
                .mb_substr($process->getErrorOutput(), 0, 500));
        }

        return $output;
    }

    /**
     * "Tornar voz local" (regra do dono, 05/11/2026): voz criada na nuvem
     * (Fish/ElevenLabs) ganha o clipe de referência baixado da amostra e
     * gravado localmente — é o que a habilita nos motores locais
     * (Chatterbox, Drama-3, Fish Speech, Qwen3...).
     */
    public function makeLocal(Request $request, Voice $voice)
    {
        abort_unless($voice->user_id === $request->user()->id, 403);

        if ($voice->reference_audio_path && Storage::disk('public')->exists($voice->reference_audio_path)) {
            return response()->json([
                'success' => true,
                'message' => 'A voz já possui clipe de referência local.',
                'reference_audio_path' => $voice->reference_audio_path,
                'capabilities' => $voice->capabilities,
            ]);
        }

        $path = VoiceLocalClipResolver::ensure($voice);

        if ($path === null) {
            return response()->json([
                'message' => 'Nenhuma amostra disponível para baixar desta voz online.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voz tornada local! O clipe de referência foi baixado e salvo.',
            'reference_audio_path' => $path,
            'capabilities' => $voice->fresh()->capabilities,
        ]);
    }

    /**
     * Backup das vozes locais do usuário (regra do dono, 05/11/2026): ZIP
     * com vozes.json (dados de cada voz) + audios/ (referência e avatar) —
     * restaurável em qualquer máquina pelo restoreLocal.
     */
    public function backupLocal(Request $request)
    {
        $voices = Voice::where('user_id', $request->user()->id)
            ->whereNotNull('reference_audio_path')
            ->orderBy('id')
            ->get();

        $tmp = tempnam(sys_get_temp_dir(), 'fishdub-voices-');
        $zip = new \ZipArchive;
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Não foi possível montar o arquivo de backup.');
        }

        $disk = Storage::disk('public');
        $entries = [];
        foreach ($voices as $voice) {
            if (! $disk->exists($voice->reference_audio_path)) {
                continue;
            }

            $slug = Str::slug($voice->name) ?: 'voz-'.$voice->id;
            $extension = strtolower(pathinfo($voice->reference_audio_path, PATHINFO_EXTENSION) ?: 'mp3');
            $audioName = 'audios/'.$voice->id.'-'.$slug.'.'.$extension;
            $zip->addFromString($audioName, $disk->get($voice->reference_audio_path));

            $avatarName = null;
            if ($voice->avatar && ! str_starts_with($voice->avatar, 'http') && $disk->exists($voice->avatar)) {
                $avatarExtension = strtolower(pathinfo($voice->avatar, PATHINFO_EXTENSION) ?: 'png');
                $avatarName = 'audios/'.$voice->id.'-avatar.'.$avatarExtension;
                $zip->addFromString($avatarName, $disk->get($voice->avatar));
            }

            $entries[] = [
                'name' => $voice->name,
                'description' => $voice->description,
                'language' => $voice->language,
                'tags' => $voice->tags,
                'example_text' => $voice->example_text,
                'audio' => $audioName,
                'avatar' => $avatarName,
            ];
        }

        $zip->addFromString('vozes.json', (string) json_encode(
            ['version' => 1, 'exported_at' => now()->toISOString(), 'voices' => $entries],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
        $zip->close();

        return response()->download(
            $tmp,
            'vozes-locais-'.now()->format('Ymd-His').'.zip',
            ['Content-Type' => 'application/zip'],
        )->deleteFileAfterSend(true);
    }

    /**
     * Restaura um backup gerado pelo backupLocal: cada voz do ZIP volta
     * como uma voz local nova (id novo, mesmo conteúdo).
     */
    public function restoreLocal(Request $request)
    {
        $validated = $request->validate([
            'backup' => ['required', 'file', 'mimes:zip', 'max:512000'],
        ]);

        $zip = new \ZipArchive;
        if ($zip->open($validated['backup']->getRealPath()) !== true) {
            return response()->json(['message' => 'Arquivo ZIP inválido.'], 422);
        }

        $payload = json_decode((string) $zip->getFromName('vozes.json'), true);
        if (! is_array($payload) || ! is_array($payload['voices'] ?? null) || $payload['voices'] === []) {
            $zip->close();

            return response()->json(['message' => 'O arquivo não contém vozes locais do VulpesDub.'], 422);
        }

        $disk = Storage::disk('public');
        $imported = 0;
        foreach ($payload['voices'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['audio'] ?? null)) {
                continue;
            }

            $audioBytes = $zip->getFromName($entry['audio']);
            if ($audioBytes === false || $audioBytes === '') {
                continue;
            }

            $voice = Voice::create([
                'user_id' => $request->user()->id,
                'name' => mb_substr((string) ($entry['name'] ?? 'Voz'), 0, 100),
                'description' => isset($entry['description']) ? mb_substr((string) $entry['description'], 0, 2000) : null,
                'example_text' => isset($entry['example_text']) ? (string) $entry['example_text'] : null,
                'language' => isset($entry['language']) ? mb_substr((string) $entry['language'], 0, 10) : null,
                'tags' => is_array($entry['tags'] ?? null) ? array_slice($entry['tags'], 0, 20) : null,
            ]);

            $extension = strtolower(pathinfo($entry['audio'], PATHINFO_EXTENSION) ?: 'mp3');
            $path = "voices/{$voice->id}/reference-".uniqid().'.'.$extension;
            $disk->put($path, $audioBytes);
            $voice->update(['reference_audio_path' => $path]);

            if (is_string($entry['avatar'] ?? null)) {
                $avatarBytes = $zip->getFromName($entry['avatar']);
                if ($avatarBytes !== false && $avatarBytes !== '') {
                    $avatarExtension = strtolower(pathinfo($entry['avatar'], PATHINFO_EXTENSION) ?: 'png');
                    $avatarPath = "voices/{$voice->id}/avatar-".uniqid().'.'.$avatarExtension;
                    $disk->put($avatarPath, $avatarBytes);
                    $voice->update(['avatar' => $avatarPath]);
                }
            }

            $imported++;
        }

        $zip->close();

        return response()->json([
            'success' => true,
            'imported' => $imported,
            'message' => $imported.' voz(es) restaurada(s) com sucesso.',
        ]);
    }

    /**
     * "Tornar voz local" para um card do CATÁLOGO Fish (voz online, sem
     * registro local): adota a voz para o usuário (criando-a se necessário)
     * e baixa a amostra do catálogo como clipe de referência — é o que a
     * habilita nos motores locais (Chatterbox, Drama-3, Fish Speech...).
     */
    public function makeLocalFromCatalog(Request $request)
    {
        $validated = $request->validate([
            'fish_voice_id' => ['required', 'string', 'max:64'],
        ]);
        $fishId = $validated['fish_voice_id'];

        // Já adotada com clipe E capa? Nada a fazer (sem chamada à API).
        // Sem capa, o fluxo segue para buscar a imagem do catálogo
        $existing = Voice::where('user_id', $request->user()->id)
            ->where('fish_audio_voice_id', $fishId)
            ->first();
        if ($existing
            && $existing->reference_audio_path
            && Storage::disk('public')->exists($existing->reference_audio_path)
            && $existing->avatar !== null) {
            return response()->json([
                'success' => true,
                'message' => 'A voz já possui clipe de referência local.',
                'voice_id' => $existing->id,
            ]);
        }

        // Título, descrição, capa e amostra do catálogo em uma única chamada
        $title = 'Voz '.$fishId;
        $description = null;
        $avatar = null;
        $sample = null;
        try {
            $model = FishAudioApi::make()->getModel($fishId);
            $title = is_string($model['title'] ?? null) ? $model['title'] : $title;
            $description = is_string($model['description'] ?? null) ? $model['description'] : null;
            // Mesma regra do adopt: capa relativa vive no bucket público R2
            $cover = is_string($model['cover_image'] ?? null) ? $model['cover_image'] : '';
            if ($cover !== '') {
                $avatar = preg_match('#^https?://#i', $cover)
                    ? $cover
                    : 'https://public-platform.r2.fish.audio/'.$cover;
            }
            $sample = is_array($model['samples'][0] ?? null) ? $model['samples'][0] : null;
        } catch (\Throwable) {
            // sem API: voz recém-adotada ganha nome fallback; amostra null
        }

        if (! is_array($sample) && ! $existing) {
            return response()->json([
                'message' => 'Não foi possível obter a amostra desta voz no Fish Audio.',
            ], 502);
        }

        $voice = $existing ?? Voice::create([
            'user_id' => $request->user()->id,
            'fish_audio_voice_id' => $fishId,
            'name' => $title,
            'description' => $description,
            'avatar' => $avatar,
        ]);

        // Voz adotada antes da capa entrar no fluxo: retroalimenta
        if ($avatar !== null && $voice->avatar === null) {
            $voice->update(['avatar' => $avatar]);
        }

        $path = VoiceLocalClipResolver::ensureFromSample($voice, $sample);
        if ($path === null) {
            // Voz recém-criada sem clipe não fica órfã
            if ($voice->wasRecentlyCreated) {
                $voice->delete();
            }

            return response()->json([
                'message' => 'Nenhuma amostra disponível para baixar desta voz online.',
            ], 422);
        }

        $voice->bindings()->updateOrCreate(
            ['provider' => 'fish'],
            ['provider_voice_id' => $fishId, 'status' => 'ready'],
        );

        return response()->json([
            'success' => true,
            'message' => 'Voz tornada local! O clipe de referência foi baixado e salvo.',
            'voice_id' => $voice->id,
        ]);
    }

    public function downloadSample(Request $request)
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'url'],
        ]);

        $url = $validated['url'];
        if (! VoiceLocalClipResolver::allowedHost($url)) {
            abort(422, 'URL não permitida.');
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => (bool) config('fish.verify_ssl', true),
        ] + (config('fish.ca_bundle') && is_file((string) config('fish.ca_bundle'))
            ? [CURLOPT_CAINFO => config('fish.ca_bundle')] : []));
        $audio = curl_exec($curl);
        $err = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($audio === false || $status >= 400) {
            abort(502, 'Não foi possível baixar o áudio.'.($err !== '' ? " ({$err})" : " (HTTP {$status})"));
        }

        $name = (string) $request->query('name', 'sample');
        $name = preg_replace('/[^\w\s-]/u', '', $name) ?: 'sample';
        $filename = trim($name).'.mp3';

        return response($audio, 200, [
            'Content-Type' => 'audio/mpeg',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'visibility' => ['required', 'string', 'in:public,unlist,private'],
            // Motor em que a voz será gerada (engines TTS ativas do sistema)
            'engine' => ['nullable', 'string', Rule::in(collect(app(TtsManager::class)->available())->pluck('id')->all())],
            // Idioma da voz (select do modal, mesmo do "Nova Voz Local") —
            // persiste no registro local; a Fish API não recebe idioma
            'language' => ['nullable', 'string', 'max:10'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:50'],
            'texts' => ['nullable', 'array', 'max:20'],
            'texts.*' => ['string', 'max:5000'],
            'enhance_audio_quality' => ['nullable', 'boolean'],
            'generate_sample' => ['nullable', 'boolean'],
            'voices' => ['required', 'array', 'min:1', 'max:20'],
            'voices.*' => ['file', 'mimes:mp3,wav,m4a,ogg,flac,opus,webm', 'max:51200'],
            'cover_image' => ['nullable', 'image', 'max:10240'],
        ]);

        $tmp = [];
        $voices = [];
        foreach ($request->file('voices', []) as $file) {
            $path = $file->getRealPath();
            $tmp[] = $path;
            $voices[] = ['name' => $file->getClientOriginalName(), 'path' => $path, 'mime' => $file->getMimeType() ?: 'application/octet-stream'];
        }

        $cover = null;
        if ($coverFile = $request->file('cover_image')) {
            $tmp[] = $coverFile->getRealPath();
            $cover = ['name' => $coverFile->getClientOriginalName(), 'path' => $coverFile->getRealPath(), 'mime' => $coverFile->getMimeType() ?: 'image/jpeg'];
        }

        if (($validated['visibility'] ?? '') === 'public' && ! $cover) {
            return back()->withErrors(['cover_image' => 'A imagem de capa é obrigatória para vozes públicas.']);
        }

        // Motor LOCAL: a clonagem acontece no próprio app (o S1-mini usa o
        // clipe de referência enviado) — NADA de Fish Audio na nuvem. Chamar
        // a API aqui levava 401 "No permission" sem credencial (bug do teste
        // do dono no desktop).
        $engine = (string) ($validated['engine'] ?? '');
        if ($engine !== '' && config("engines.tts.{$engine}.kind") === 'local') {
            $voice = $this->registerLocalClonedVoice(
                $request->user(),
                $validated,
                $request->file('voices', []),
                $coverFile,
            );

            return response()->json([
                'success' => true,
                'message' => 'Voz "'.$validated['title'].'" criada com sucesso!',
                'voice_id' => $voice->id,
            ]);
        }

        try {
            $model = FishAudioApi::make()->createModel(
                [
                    'title' => $validated['title'],
                    'description' => $validated['description'] ?? null,
                    'visibility' => $validated['visibility'],
                    'tags' => $validated['tags'] ?? [],
                    'texts' => $validated['texts'] ?? [],
                    'enhance_audio_quality' => (bool) ($validated['enhance_audio_quality'] ?? true),
                    'generate_sample' => (bool) ($validated['generate_sample'] ?? false),
                ],
                $voices,
                $cover,
            );
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Erro ao clonar voz: '.$e->getMessage(),
                'errors' => ['api' => 'Erro ao clonar voz: '.$e->getMessage()],
            ], 502);
        }

        $voice = $this->registerClonedVoice($request->user(), $validated, $model, $voices);

        return response()->json([
            'success' => true,
            'message' => 'Voz "'.$validated['title'].'" criada com sucesso!',
            'model' => $model,
            'voice_id' => $voice?->id,
        ]);
    }

    /**
     * Clonagem com motor LOCAL: a voz nasce apenas no banco local — nada de
     * Fish Audio na nuvem (o S1-mini clona pelo clipe de referência). O
     * primeiro áudio vira o clipe de referência local; a capa segue o mesmo
     * caminho do avatar da Nova Voz Local.
     */
    protected function registerLocalClonedVoice($user, array $validated, array $files, ?UploadedFile $coverFile): Voice
    {
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'local_engine' => $validated['engine'],
            'language' => $validated['language'] ?? null,
            'tags' => $validated['tags'] ?? null,
        ]);

        if ($file = $files[0] ?? null) {
            $extension = strtolower($file->getClientOriginalExtension() ?: 'wav');
            $filename = 'reference-'.uniqid().'.'.$extension;
            $path = $file->storeAs("voices/{$voice->id}", $filename, 'public');
            $voice->update(['reference_audio_path' => $path]);
        }

        if ($coverFile) {
            $voice->update([
                'avatar' => $coverFile->storeAs(
                    "voices/{$voice->id}",
                    'avatar-'.uniqid().'.'.strtolower($coverFile->getClientOriginalExtension() ?: 'png'),
                    'public',
                ),
            ]);
        }

        return $voice;
    }

    /**
     * Registra a voz clonada nas vozes canônicas do usuário: binding fish
     * pronto + clipe de referência local (primeiro áudio enviado) + motor
     * escolhido no modal como engine de geração da voz (local_engine).
     */
    protected function registerClonedVoice($user, array $validated, array $model, array $uploadedVoices): ?Voice
    {
        $fishId = (string) ($model['_id'] ?? $model['id'] ?? '');
        if ($fishId === '') {
            return null;
        }

        $voice = Voice::updateOrCreate(
            ['user_id' => $user->id, 'fish_audio_voice_id' => $fishId],
            [
                'name' => $validated['title'],
                'description' => $validated['description'] ?? null,
                // Mesmos campos do modelo Fish: idioma e tags. O idioma
                // escolhido no modal tem precedência sobre o que a API
                // devolve no modelo criado
                'language' => $validated['language']
                    ?? (is_string($model['languages'][0] ?? null) ? $model['languages'][0] : null),
                'tags' => $validated['tags'] ?? null,
            ],
        );

        $voice->bindings()->updateOrCreate(
            ['provider' => 'fish'],
            ['provider_voice_id' => $fishId, 'status' => 'ready', 'metadata' => null],
        );

        // Primeiro áudio enviado vira o clipe de referência local da voz
        // (é o que os motores locais usam para clonar o timbre)
        if (! $voice->reference_audio_path && ($uploadedVoices[0]['path'] ?? null) !== null && is_file($uploadedVoices[0]['path'])) {
            $extension = strtolower(pathinfo((string) $uploadedVoices[0]['name'], PATHINFO_EXTENSION)) ?: 'wav';
            $filename = 'reference-'.uniqid().'.'.$extension;
            $path = "voices/{$voice->id}/{$filename}";
            if (Storage::disk('public')->put($path, file_get_contents($uploadedVoices[0]['path']))) {
                $voice->update(['reference_audio_path' => $path]);
            }
        }

        // Motor escolhido no modal: motores locais ficam como engine padrão
        // de geração da voz (coluna local_engine)
        $engine = (string) ($validated['engine'] ?? '');
        if ($engine !== '' && (config("engines.tts.{$engine}.kind") === 'local')) {
            $voice->update(['local_engine' => $engine]);
        }

        return $voice;
    }

    public function design(Request $request)
    {
        // Teto do texto da prévia por engine: o Fish (Dub Vulpes) aceita
        // menos texto que os locais (pedido do dono, 16/11/2026)
        $previewMax = $request->input('engine', 'fish') === 'fish' ? 150 : 600;

        $validated = $request->validate([
            // Motor do voice design: fish (padrão histórico), elevenlabs ou
            // um local (qwen3 no ai-runner, omnivoice no sidecar próprio).
            // Todos normalizam a resposta para candidates[].
            'engine' => ['nullable', 'string', Rule::in(['fish', 'elevenlabs', 'qwen3', 'omnivoice'])],
            'instruction' => ['required', 'string', 'min:1', 'max:2000'],
            // Texto da prévia: ~600 chars ≈ 30s+ de fala (pedido do dono,
            // 09/11/2026) — a duração da candidata deriva do texto
            'reference_text' => ['nullable', 'string', 'max:'.$previewMax],
            'language' => ['nullable', 'string', 'max:10'], // aceita tags BCP-47 como pt-BR
            'n' => ['nullable', 'integer', 'min:1', 'max:4'],
            'speed' => ['nullable', 'numeric', 'gt:0', 'max:3'],
        ]);

        $engine = $validated['engine'] ?? 'fish';

        // Chave ausente é erro de configuração do usuário (422 limpo), não
        // falha da API — checa fora do try/catch que envelopa as chamadas
        if ($engine === 'elevenlabs'
            && app(EngineCredentials::class)->resolve(auth()->user(), 'elevenlabs') === null
        ) {
            return response()->json([
                'ok' => false,
                'message' => 'Conecte o ElevenLabs nas Configurações antes de criar vozes por ele.',
            ], 422);
        }

        try {
            $candidates = match ($engine) {
                'fish' => $this->designWithFish($validated),
                'elevenlabs' => $this->designWithElevenLabs($validated),
                'qwen3', 'omnivoice' => $this->designWithLocalTts($validated, $engine),
            };
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Erro ao criar voz: '.$e->getMessage(),
                'errors' => ['api' => 'Erro ao criar voz: '.$e->getMessage()],
            ], 502);
        }

        return response()->json([
            'success' => true,
            'engine' => $engine,
            'candidates' => $candidates,
        ]);
    }

    /**
     * Análise LOCAL de uma voz real (DSP no venv, sem IA de nuvem): o áudio
     * enviado (5–60 s de fala) vira uma descrição em português para o campo
     * "Descreva como você quer a voz" do Criar Voz. Pedido do dono,
     * 16/11/2026 — mesmíssimo padrão do transcriber: processo Python
     * próprio, código novo carregado a cada chamada.
     */
    public function analyzeVoice(Request $request)
    {
        $validated = $request->validate([
            'audio' => [
                'required',
                'file',
                'mimetypes:audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/flac,audio/x-flac,audio/ogg,audio/mp4,audio/x-m4a,audio/webm',
                'max:30720',
            ],
        ]);

        $tempDir = storage_path('app/tmp/voice-analyze-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        try {
            $input = $tempDir.DIRECTORY_SEPARATOR.'input.'.$validated['audio']->getClientOriginalExtension();
            $validated['audio']->move($tempDir, basename($input));

            $process = new Process(
                [
                    (string) config('fishdub.python', 'python'),
                    realpath(resource_path('python')).DIRECTORY_SEPARATOR.'voice_analyzer.py',
                    '--input', basename($input),
                    '--out', 'analysis.json',
                ],
                $tempDir,
                [
                    // Sem HOME visível o matplotlib reclama (se alguma lib o
                    // importar) e o console Windows usa cp1252 — o script
                    // força UTF-8 nele mesmo
                    'PYTHONIOENCODING' => 'utf-8',
                    'MPLCONFIGDIR' => storage_path('app/tmp/matplotlib'),
                ],
            );
            $process->setTimeout(180);
            $process->run();

            $analysisFile = $tempDir.DIRECTORY_SEPARATOR.'analysis.json';
            if (! $process->isSuccessful() || ! is_file($analysisFile)) {
                throw new \RuntimeException('Falha na análise da voz: '
                    .mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 1000));
            }

            $payload = json_decode((string) file_get_contents($analysisFile), true) ?: [];
            if (empty($payload['description'])) {
                throw new \RuntimeException('A análise não retornou descrição.');
            }

            return response()->json([
                'description' => $payload['description'],
                'features' => $payload['features'] ?? [],
            ]);
        } finally {
            $this->deleteDirectory($tempDir);
        }
    }

    /** Fish Audio (voice-design-1 em nuvem): formato já é o canônico. */
    private function designWithFish(array $validated): array
    {
        $result = FishAudioApi::make()->voiceDesign([
            'instruction' => $validated['instruction'],
            'reference_text' => $validated['reference_text'] ?? null,
            'language' => $validated['language'] ?? null,
            'n' => (int) ($validated['n'] ?? 2),
            'speed' => (float) ($validated['speed'] ?? 1),
            'num_step' => 32,
            'guidance_scale' => 2,
            'instruct_guidance_scale' => 0,
        ]);

        return array_values($result['candidates'] ?? []);
    }

    /** ElevenLabs (text-to-voice/design em nuvem): normaliza previews. */
    private function designWithElevenLabs(array $validated): array
    {
        $key = app(EngineCredentials::class)->resolve(auth()->user(), 'elevenlabs');
        if ($key === null) {
            return [];
        }

        $previews = (new ElevenLabsClient($key))->designVoice(
            $validated['instruction'],
            ($validated['reference_text'] ?? null) !== null && $validated['reference_text'] !== ''
                ? $validated['reference_text']
                : 'Olá! Esta é uma prévia da voz que acabamos de criar para você.',
        );

        // A API devolve um conjunto fixo de previews — respeita a
        // quantidade escolhida no modal cortando o excedente
        return collect($previews)
            ->take((int) ($validated['n'] ?? 4))
            ->values()
            ->map(fn (array $preview, int $index) => [
                'id' => $preview['generated_voice_id'] !== '' ? $preview['generated_voice_id'] : 'preview-'.$index,
                'index' => $index,
                'audio_base64' => $preview['audio_base64'],
                'sample_rate' => 44100,
                'duration_ms' => (int) round(($preview['duration_secs'] ?? 0) * 1000),
            ])->all();
    }

    /**
     * Voice design local (descrição + texto da prévia → wav): Qwen3-TTS no
     * ai-runner (8765, modelo dedicado com carga sob demanda e release de
     * VRAM ao terminar) ou OmniVoice no sidecar próprio (8767, mesmo modelo
     * residente do /tts). n candidatas = n gerações (variação de semente
     * entre elas); no runner elas compartilham UMA carga do modelo (o lote
     * veio do dono, 16/11/2026 — carregar por candidata dominava o tempo).
     */
    private function designWithLocalTts(array $validated, string $engine): array
    {
        // Regra de residência (1 TTS + 1 STS): o design carrega um TTS
        // grande (Qwen3 VoiceDesign 1.7B, ~7 GB) — ejeta os demais TTS
        // residentes (Drama-3/Fish Speech dedicados o runner não alcança);
        // o STS da outra GPU permanece
        app(EngineResidency::class)->enforceSingle('tts', $engine);

        $manager = $engine === 'omnivoice'
            ? app(LocalModelManager::class, [
                'baseUrl' => rtrim((string) config('fishdub.omnivoice_url'), '/'),
            ])
            : app(LocalModelManager::class);

        $tempDir = storage_path("app/tmp/{$engine}-design-".uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        try {
            $count = (int) ($validated['n'] ?? 2);
            $text = ($validated['reference_text'] ?? null) !== null && $validated['reference_text'] !== ''
                ? $validated['reference_text']
                : 'Olá! Esta é uma prévia da voz criada a partir da sua descrição.';

            $paths = [];
            for ($index = 0; $index < $count; $index++) {
                $paths[] = $tempDir.DIRECTORY_SEPARATOR."candidate-{$index}.wav";
            }

            if ($engine === 'omnivoice') {
                // Sidecar OmniVoice não tem lote: uma chamada por candidata
                $results = [];
                foreach ($paths as $wavPath) {
                    $results[] = $manager->voiceDesign([
                        'text' => $text,
                        'instruct' => $validated['instruction'],
                        'language' => $validated['language'] ?? 'Auto',
                        'out_path' => $wavPath,
                    ]);
                }
            } else {
                // Runner (qwen3): UMA carga do modelo para todas as
                // candidatas — carregar o 1.7B por candidata dominava o
                // tempo do "Criar Voz". O out_path segue no payload para
                // o runner ANTIGO sem lote (ele ignora n/out_paths e gera
                // só a primeira — degrada para 1 candidata em vez de 422)
                $result = $manager->voiceDesign([
                    'text' => $text,
                    'instruct' => $validated['instruction'],
                    'language' => $validated['language'] ?? 'Auto',
                    'n' => $count,
                    'out_paths' => $paths,
                    'out_path' => $paths[0],
                ]);
                // Runner antigo sem lote: resposta de candidata única
                $results = $result['candidates'] ?? [$result];
            }

            $candidates = [];
            foreach ($results as $index => $entry) {
                $wavPath = $entry['out_path'] ?? $paths[$index];
                if (! is_file($wavPath)) {
                    throw new \RuntimeException('O runner não gerou o arquivo de áudio.');
                }

                $candidates[] = [
                    'id' => $engine.'-'.uniqid(),
                    'index' => $index,
                    'audio_base64' => base64_encode((string) file_get_contents($wavPath)),
                    'sample_rate' => (int) ($entry['sample_rate'] ?? 24000),
                    'duration_ms' => (int) round(($entry['duration'] ?? 0) * 1000),
                ];
            }

            return $candidates;
        } finally {
            $this->deleteDirectory($tempDir);
        }
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    public function search(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'language' => ['nullable', 'string', 'max:50'],
            'tag' => ['nullable', 'string', 'max:50'],
            'sort_by' => ['nullable', 'string', 'in:score,created_at,like_count,task_count'],
            'page_number' => ['nullable', 'integer', 'min:1'],
            'self' => ['nullable', 'boolean'],
        ]);

        $params = [
            'page_size' => 50,
            'page_number' => (int) ($validated['page_number'] ?? 1),
            'sort_by' => $validated['sort_by'] ?? 'score',
        ];
        if (! empty($validated['search'])) {
            $params['title'] = $validated['search'];
        }
        if (! empty($validated['language'])) {
            $params['language'] = $validated['language'];
        }
        if (! empty($validated['tag'])) {
            $params['tag'] = $validated['tag'];
        }
        if (! empty($validated['self'])) {
            $params['self'] = true;
        }

        try {
            $result = FishAudioApi::make()->listModels($params);
        } catch (\Throwable $e) {
            return response()->json(['items' => [], 'total' => 0, 'has_more' => false, 'error' => $e->getMessage()], 200);
        }

        $items = array_values(array_filter($result['items'] ?? [], fn ($item) => ! empty($item['samples'][0]['audio']) || ! empty($item['samples'][0]['task_id'])));

        return response()->json([
            'items' => $items,
            'total' => $result['total'] ?? count($items),
            'has_more' => $result['has_more'] ?? false,
        ]);
    }

    public function adopt(Request $request)
    {
        $validated = $request->validate([
            'fish_voice_id' => ['required', 'string', 'max:64'],
        ]);

        $title = 'Voz '.$validated['fish_voice_id'];
        $description = null;
        $avatar = null;
        $model = null;

        try {
            $model = FishAudioApi::make()->getModel($validated['fish_voice_id']);
            $title = $model['title'] ?? $title;
            $description = $model['description'] ?? null;
            $cover = $model['cover_image'] ?? '';
            if ($cover !== '') {
                $avatar = preg_match('#^https?://#i', $cover) ? $cover : 'https://public-platform.r2.fish.audio/'.$cover;
            }
        } catch (\Throwable) {
            // mantém fallback; a adoção não deve falhar por indisponibilidade da API
        }

        $voice = Voice::updateOrCreate(
            [
                'user_id' => auth()->id(),
                'fish_audio_voice_id' => $validated['fish_voice_id'],
            ],
            [
                'name' => $title,
                'description' => $description,
                'avatar' => $avatar,
            ],
        );

        // Voz adotada vira portável: quando não há referência local, baixa a
        // amostra do catálogo como clipe canônico (STS/engines locais na T4/T5).
        if (! $voice->reference_audio_path) {
            $this->downloadCatalogReference($voice, is_array($model) ? $model : []);
        }

        $voice->bindings()->updateOrCreate(
            ['provider' => 'fish'],
            ['provider_voice_id' => $validated['fish_voice_id'], 'status' => 'ready'],
        );

        return response()->json([
            'id' => $voice->id,
            'avatar' => $voice->avatar_url,
            'name' => $voice->name,
        ]);
    }

    /**
     * Baixa a amostra de uma voz do catálogo Fish (mesma restrição de host do
     * downloadSample) para voices/{id}/reference-from-catalog.mp3. Falha é
     * silenciosa: a voz segue como "exclusiva Fish".
     */
    protected function downloadCatalogReference(Voice $voice, array $model): void
    {
        try {
            $sample = $model['samples'][0] ?? null;
            $url = $sample['audio'] ?? null;
            if (! $url && ! empty($sample['task_id'])) {
                $url = 'https://platform.r2.fish.audio/task/'.$sample['task_id'].'.mp3';
            }
            if (! $url || ! VoiceLocalClipResolver::allowedHost($url)) {
                return;
            }

            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => (bool) config('fish.verify_ssl', true),
            ] + (config('fish.ca_bundle') && is_file((string) config('fish.ca_bundle'))
            ? [CURLOPT_CAINFO => config('fish.ca_bundle')] : []));
            $audio = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            if ($audio === false || $status >= 400 || strlen((string) $audio) < 1024) {
                return;
            }

            $path = "voices/{$voice->id}/reference-from-catalog.mp3";
            Storage::disk('public')->put($path, $audio);
            $voice->update(['reference_audio_path' => $path]);
        } catch (\Throwable) {
            // segue sem referência
        }
    }

    /**
     * URL da amostra de áudio de uma voz do Fish Audio.
     */
    public function sample(string $voice)
    {
        $url = VoiceLocalClipResolver::fishSampleUrl($voice);

        return response()->json(['url' => $url]);
    }

    public function update(Request $request, string $voice)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'visibility' => ['required', 'string', 'in:public,unlist,private'],
        ]);

        try {
            FishAudioApi::make()->updateModel($voice, [
                'title' => $validated['title'],
                'description' => $validated['description'] ?? '',
                'visibility' => $validated['visibility'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Erro ao atualizar voz: '.$e->getMessage(),
                'errors' => ['api' => 'Erro ao atualizar voz: '.$e->getMessage()],
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voz atualizada com sucesso!',
        ]);
    }

    public function destroy(string $voice)
    {
        try {
            FishAudioApi::make()->deleteModel($voice);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Erro ao excluir voz: '.$e->getMessage()], 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voz excluída com sucesso!',
        ]);
    }
}
