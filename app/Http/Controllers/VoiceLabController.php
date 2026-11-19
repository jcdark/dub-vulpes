<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateVoiceLabAudio;
use App\Models\ReferenceVoice;
use App\Services\AudioProbe;
use App\Services\Sts\StsManager;
use App\Services\Sts\StsParams;
use App\Support\EnginePaths;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Process\Process;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Voice Lab — tela "Modificação de Voz" (item próprio do menu): transforma
 * um áudio de origem com o timbre de uma voz de referência (Seed-VC V2 ×
 * Chatterbox VC) para criar vozes DERIVADAS para dublagem — o usuário calibra
 * quanto o resultado deve se afastar do timbre original (vozes sem direitos
 * autorais) usando os knobs do motor e o medidor de semelhança.
 *
 * TUDO AQUI É EFÊMERO (pedido do dono, 18/11/2026): as configurações da tela
 * e os áudios gerados nunca são salvos em banco. O upload e o status dos
 * jobs vivem no cache (database store) com TTL; os áudios ficam em
 * storage/app/tmp/voice-lab-* e são entregues UMA vez no polling (base64) —
 * o arquivo é apagado na entrega e o lixo abandonado é varrido no próximo
 * prepare. Só vai para a base do fishDub se o usuário promover a versão a
 * voz local — aí entra no fluxo canônico voices.storeLocal com o blob que o
 * próprio navegador guarda (nada novo no backend).
 */
class VoiceLabController extends Controller
{
    /** TTL do cache (handle do upload + status do job) e da varredura de lixo. */
    private const TTL_SECONDS = 7200;

    /** Duração aceita para o áudio de origem (segundos). */
    private const MIN_SOURCE_SECONDS = 5.0;

    private const MAX_SOURCE_SECONDS = 300.0;

    public function index(Request $request): Response
    {
        $params = app(StsParams::class);

        $engines = [];
        foreach (config('engines.sts', []) as $id => $config) {
            $engines[] = [
                'id' => (string) $id,
                'label' => (string) ($config['label'] ?? $id),
                'runtime' => (string) ($config['runtime'] ?? ''),
                // Schema declarativo dos knobs (mesma fonte do modal Voz de
                // referência) — a tela só NÃO persiste o que o usuário mexe
                'schema' => $params->schema((string) $id),
                'defaults' => $params->visibleDefaults((string) $id),
                'configured' => app(StsManager::class)->engine((string) $id)->installed(),
            ];
        }

        $references = $request->user()->referenceVoices()
            ->orderBy('name')
            ->get()
            ->map(fn (ReferenceVoice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'language' => $voice->language,
                'avatar_url' => $voice->avatar_url,
                'audio_url' => $voice->audio_url,
            ])
            ->values();

        return Inertia::render('VoiceLab/Index', [
            'stsEngines' => $engines,
            'defaultStsEngine' => app(StsManager::class)->defaultEngine($request->user()),
            'referenceVoices' => $references,
            'localEngines' => collect(config('engines.tts', []))
                ->filter(fn ($config) => ($config['kind'] ?? null) === 'local')
                ->filter(fn ($config) => ($config['enabled'] ?? true) !== false)
                ->map(fn ($config, $id) => ['id' => $id, 'label' => $config['label']])
                ->values()
                ->all(),
            // A métrica de semelhança roda com o python da venv do seed-vc
            'similarityAvailable' => EnginePaths::seedVcInstalled(),
        ]);
    }

    /**
     * Upload do áudio de ORIGEM: grava em storage/app/tmp/voice-lab-... e
     * devolve apenas um handle (o caminho vive no cache com TTL). Aproveita
     * a chamada para varrer o lixo de sessões abandonadas.
     */
    public function prepare(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'audio' => ['required', 'file', 'mimes:mp3,wav,flac,ogg,m4a', 'max:51200'],
        ]);

        $this->sweepStale();

        $duration = app(AudioProbe::class)->duration($validated['audio']->getRealPath());
        if ($duration < self::MIN_SOURCE_SECONDS || $duration > self::MAX_SOURCE_SECONDS) {
            abort(422, 'O áudio de origem deve ter entre 5 e 300 segundos.');
        }

        $dir = storage_path('app/tmp/voice-lab-'.uniqid('', true));
        if (! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            abort(500, 'Falha ao criar diretório temporário.');
        }

        $extension = strtolower($validated['audio']->getClientOriginalExtension() ?: 'mp3');
        $validated['audio']->move($dir, 'source.'.$extension);

        $handleId = bin2hex(random_bytes(12));
        Cache::store('database')->put(
            $this->handleKey($handleId),
            [
                'user_id' => $request->user()->id,
                'path' => $dir.DIRECTORY_SEPARATOR.'source.'.$extension,
                'dir' => $dir,
                'duration' => round($duration, 1),
            ],
            now()->addSeconds(self::TTL_SECONDS),
        );

        return response()->json([
            'id' => $handleId,
            'duration' => round($duration, 1),
        ]);
    }

    /**
     * Dispara a conversão: motor + voz de referência (ou MISTURA experimental
     * de duas vozes) + knobs da tela (sanitizados contra o schema — nada é
     * persistido). O job comunica o progresso pelo cache e o áudio sai no
     * polling de status.
     */
    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_id' => ['required', 'string'],
            'engine' => ['required', 'string', Rule::in(array_keys((array) config('engines.sts', [])))],
            'reference_voice_id' => ['required_without:mix', 'nullable', 'integer'],
            'mix' => ['required_without:reference_voice_id', 'nullable', 'array'],
            'mix.voice_a_id' => ['required_with:mix', 'integer', 'different:mix.voice_b_id'],
            'mix.voice_b_id' => ['required_with:mix', 'integer'],
            'mix.ratio' => ['required_with:mix', 'integer', 'min:5', 'max:95'],
            'params' => ['nullable', 'array'],
        ]);

        $handle = Cache::store('database')->get($this->handleKey($validated['source_id']));
        if (! is_array($handle) || ($handle['user_id'] ?? null) !== $request->user()->id || ! is_file($handle['path'])) {
            abort(422, 'O áudio de origem expirou — carregue novamente.');
        }

        $engine = $validated['engine'];

        if (! empty($validated['mix'])) {
            $referencePath = $this->buildMixReference($request, $handle['dir'], $validated['mix']);
            $referenceLabel = $this->mixLabel($validated['mix']);
        } else {
            $reference = ReferenceVoice::where('user_id', $request->user()->id)
                ->find($validated['reference_voice_id']);
            if (! $reference || ! $reference->audio_path || ! is_file($reference->absoluteAudioPath())) {
                abort(422, 'A voz de referência escolhida não tem clipe de áudio.');
            }
            $referencePath = $reference->absoluteAudioPath();
            $referenceLabel = $reference->name;
        }

        // Knobs EFETIVOS: padrão da config + overrides da TELA. Não consulta
        // a tabela reference_voice_sts_params — a calibração da tela é da
        // sessão e morre com ela (efêmera por design)
        $params = [
            ...app(StsParams::class)->effective(null, $engine),
            ...app(StsParams::class)->sanitizeFor($engine, (array) ($validated['params'] ?? [])),
        ];

        // Plano de etapas para o modal de progresso (mesmo contrato da tela
        // TTS: load só existe no Seed-VC, que tem sidecar próprio)
        $steps = [];
        if ((string) config("engines.sts.{$engine}.runtime", '') === 'seedvc') {
            $steps[] = ['key' => 'load', 'engine' => $engine];
        }
        $steps[] = ['key' => 'sts', 'engine' => $engine];

        $jobId = bin2hex(random_bytes(12));
        $cacheKey = $this->jobKey($jobId);

        Cache::store('database')->put($cacheKey, [
            'user_id' => $request->user()->id,
            'status' => 'queued',
            'stage' => null,
            'steps' => $steps,
            'error' => null,
            'engine' => $engine,
            'engine_label' => (string) config("engines.sts.{$engine}.label", $engine),
            'reference_label' => $referenceLabel,
            'params' => $params,
            'similarity' => null,
            'audio_path' => null,
            'filename' => 'modificacao-voz-'.date('His').'.mp3',
        ], now()->addSeconds(self::TTL_SECONDS));

        GenerateVoiceLabAudio::dispatch($jobId, $cacheKey, $engine, $handle['path'], $referencePath, $params);

        return response()->json(['job' => $jobId]);
    }

    /**
     * Status do job (polling): plano de etapas, etapa corrente e — quando
     * pronto — o áudio em base64 entregue UMA VEZ (o provisório é apagado
     * na entrega; padrão da tela TTS). Resposta curtinha após a entrega.
     */
    public function status(Request $request, string $jobId): JsonResponse
    {
        $cacheKey = $this->jobKey($jobId);
        $state = Cache::store('database')->get($cacheKey);
        if (! is_array($state) || ($state['user_id'] ?? null) !== $request->user()->id) {
            abort(404);
        }

        $payload = [
            'id' => $jobId,
            'status' => $state['status'],
            'stage' => $state['stage'],
            'steps' => $state['steps'],
            'error' => $state['error'],
            'similarity' => $state['similarity'],
            'engine_label' => $state['engine_label'],
            'reference_label' => $state['reference_label'],
            'params' => $state['params'],
            'filename' => $state['filename'],
        ];

        if (($state['status'] ?? '') === 'ready' && ! empty($state['audio_path']) && is_file($state['audio_path'])) {
            $bytes = file_get_contents($state['audio_path']);
            if ($bytes !== false && $bytes !== '') {
                $payload['audio_base64'] = base64_encode($bytes);
                $payload['mime'] = 'audio/mpeg';
            }

            @unlink($state['audio_path']);
            // Entregou: sobra só o recibo — TTL curto para o cache sumir logo
            Cache::store('database')->put(
                $cacheKey,
                [...$state, 'audio_path' => null],
                now()->addMinutes(5),
            );
        }

        return response()->json($payload);
    }

    /**
     * Referência da MISTURA EXPERIMENTAL (voz A + voz B → timbre C): corta A
     * e B em partes proporcionais à porcentagem e concatena via ffmpeg
     * (espelha o renderReference do ReferenceVoiceController — atrim/concat
     * 44,1 kHz mono s16). Os encoders de timbre derivam um embedding médio
     * e o resultado soa como uma terceira voz. Fica no tmp do lab e NUNCA
     * vai para a biblioteca de vozes de referência.
     */
    private function buildMixReference(Request $request, string $dir, array $mix): string
    {
        $a = ReferenceVoice::where('user_id', $request->user()->id)->find($mix['voice_a_id'] ?? null);
        $b = ReferenceVoice::where('user_id', $request->user()->id)->find($mix['voice_b_id'] ?? null);
        if (! $a || ! $b || ! $a->audio_path || ! $b->audio_path
            || ! is_file($a->absoluteAudioPath()) || ! is_file($b->absoluteAudioPath())) {
            abort(422, 'As duas vozes da mistura precisam ter clipe de áudio.');
        }

        // Misturas anteriores da mesma sessão: cada generate só precisa da
        // última (o lixo é varrido no prepare e no TTL)
        foreach (glob($dir.DIRECTORY_SEPARATOR.'mix-ref-*') ?: [] as $old) {
            @unlink($old);
        }

        $ratio = max(5, min(95, (int) ($mix['ratio'] ?? 50)));
        $probe = app(AudioProbe::class);
        $durationA = max(1.0, (float) $probe->duration($a->absoluteAudioPath()));
        $durationB = max(1.0, (float) $probe->duration($b->absoluteAudioPath()));

        // Teto de 45 s na referência composta (a biblioteca limita as vozes
        // a 60 s — referência longa degrada o embedding de timbre)
        $total = min(45.0, $durationA + $durationB);
        $takeA = round($total * ($ratio / 100), 2);
        $takeB = round($total - $takeA, 2);

        @mkdir($dir, 0777, true);
        $output = $dir.DIRECTORY_SEPARATOR.'mix-ref-'.uniqid('', true).'.wav';

        $filters = [
            "[0:a]atrim=0:{$takeA},asetpts=PTS-STARTPTS,aresample=44100,aformat=sample_fmts=s16:channel_layouts=mono[a0]",
            "[1:a]atrim=0:{$takeB},asetpts=PTS-STARTPTS,aresample=44100,aformat=sample_fmts=s16:channel_layouts=mono[a1]",
            '[a0][a1]concat=n=2:v=0:a=1[out]',
        ];

        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y',
            '-i', $a->absoluteAudioPath(),
            '-i', $b->absoluteAudioPath(),
            '-filter_complex', implode(';', $filters),
            '-map', '[out]', '-c:a', 'pcm_s16le',
            $output,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($output)) {
            abort(422, 'Falha ao montar a referência misturada: '.mb_substr($process->getErrorOutput(), -300));
        }

        return $output;
    }

    /** Rótulo da mistura exibido no card (nomes reais das duas vozes). */
    private function mixLabel(array $mix): string
    {
        $a = ReferenceVoice::find($mix['voice_a_id'] ?? null)?->name ?? 'A';
        $b = ReferenceVoice::find($mix['voice_b_id'] ?? null)?->name ?? 'B';
        $ratio = (int) ($mix['ratio'] ?? 50);

        return "{$a} {$ratio}% + {$b} ".(100 - $ratio).'%';
    }

    /** Apaga dirs do lab com mais de 2 h (uploads/jobs abandonados). */
    private function sweepStale(): void
    {
        foreach (glob(storage_path('app/tmp'.DIRECTORY_SEPARATOR.'voice-lab-*')) ?: [] as $dir) {
            if (is_dir($dir) && (time() - (int) filemtime($dir)) > self::TTL_SECONDS) {
                $this->deleteDirectory($dir);
            }
        }
    }

    private function deleteDirectory(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function handleKey(string $id): string
    {
        return "voice-lab-handle.{$id}";
    }

    private function jobKey(string $id): string
    {
        return "voice-lab-job.{$id}";
    }
}
