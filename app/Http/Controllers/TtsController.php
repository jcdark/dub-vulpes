<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateTtsAudio;
use App\Support\FfmpegFilterScript;
use App\Models\Emotion;
use App\Models\ReferenceVoice;
use App\Models\TtsBook;
use App\Models\TtsBookAudio;
use App\Models\TtsGeneration;
use App\Models\Voice;
use App\Services\Engines\EngineCredentials;
use App\Services\SettingsRepository;
use App\Services\Sts\StsManager;
use App\Support\MediaCodecs;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\Process\Process;

/**
 * Tela "TTS (Text to Speak)": geração de áudio com qualquer motor TTS do
 * sistema (locais e nuvem). O motor escolhido fala o texto com uma das
 * vozes compatíveis do usuário; o mp3 volta em base64 para ouvir/baixar.
 * No modo híbrido (TTS + STS) uma voz de referência opcional converte o
 * timbre do áudio gerado. Áudios só ficam guardados quando salvos em
 * "Livros" — fora deles nada é persistido no sistema.
 */
class TtsController extends Controller
{
    public function index()
    {
        // Emoções alimentam o autocomplete "[..." do campo de texto
        // (mesmo componente EmotionTextarea do modal Gerar Áudio)
        return Inertia::render('Tts/Index', [
            'emotions' => Emotion::orderBy('emotion_br')
                ->get(['id', 'emotion_br', 'emotion_en', 'emotion_es', 'emotion_fr', 'emotion_ch']),
        ]);
    }

    /**
     * Todos os motores TTS do sistema (locais e de nuvem) com as vozes do
     * usuário compatíveis com cada um — alimenta o select de motores.
     * Locais carregam/sobem na hora da geração; nuvens entram apenas com a
     * chave configurada. `hybrid` informa se o modo TTS + STS está ativo.
     */
    public function engines(Request $request)
    {
        $credentials = app(EngineCredentials::class);
        $status = app(ModelsController::class)->allStatus();

        $engines = [];
        foreach (config('engines.tts', []) as $id => $config) {
            $id = (string) $id;

            // Engine desabilitada (enabled=false, ex.: pendente de
            // desenvolvimento) não aparece no select — mesmo padrão de
            // TtsManager::available()
            if (($config['enabled'] ?? true) === false) {
                continue;
            }

            $kind = (string) ($config['kind'] ?? 'cloud');

            $engines[] = [
                'id' => $id,
                'label' => (string) ($config['label'] ?? $id),
                'kind' => $kind,
                'configured' => $kind === 'cloud'
                    ? $credentials->resolve($request->user(), $id) !== null
                    : true,
                'status' => $kind === 'local' ? ($status[$id]['status'] ?? null) : null,
                'voices' => $this->voicesForEngine($request->user(), $id),
            ];
        }

        return response()->json([
            'engines' => $engines,
            'hybrid' => $this->hybridStatus($request),
        ]);
    }

    /**
     * Gera o áudio com o motor escolhido FORA do request (job assíncrono,
     * mesma UX do editor): o job calcula o plano de etapas — ejeção do
     * motor residente, carga do novo, TTS e STS — e a UI acompanha pelo
     * polling do status em modal bloqueante.
     */
    public function generate(Request $request)
    {
        $enabledEngines = collect(config('engines.tts', []))
            ->filter(fn ($config) => ($config['enabled'] ?? true) !== false)
            ->keys()
            ->all();

        $validated = $request->validate([
            'engine' => ['required', 'string', Rule::in($enabledEngines)],
            'voice_id' => ['required', 'integer'],
            'text' => ['required', 'string', 'max:2000'],
            // Voz de referência opcional (modo híbrido): converte o timbre
            'reference_voice_id' => ['nullable', 'integer'],
        ]);

        $voice = Voice::where('user_id', $request->user()->id)
            ->findOrFail($validated['voice_id']);

        $referenceId = null;
        if (! empty($validated['reference_voice_id']) && $this->hybridStatus($request)['enabled']) {
            $referenceId = ReferenceVoice::where('user_id', $request->user()->id)
                ->find($validated['reference_voice_id'])?->id;
        }

        $generation = $request->user()->ttsGenerations()->create([
            'engine' => $validated['engine'],
            'voice_id' => $voice->id,
            'reference_voice_id' => $referenceId,
            'text' => $validated['text'],
            'status' => 'queued',
        ]);

        GenerateTtsAudio::dispatch($generation);

        return response()->json([
            'generation' => $generation->id,
            'status' => $generation->status,
        ]);
    }

    /**
     * Status da geração (polling da tela TTS): plano de etapas, etapa atual
     * e — quando pronto — o áudio em base64 (entregue UMA vez; o provisório
     * de storage/app/tmp é apagado na entrega).
     */
    public function generationStatus(Request $request, TtsGeneration $generation)
    {
        abort_unless($generation->user_id === $request->user()->id, 404);

        $payload = [
            'id' => $generation->id,
            'status' => $generation->status,
            'stage' => $generation->stage,
            'steps' => $generation->plannedSteps(),
            'error' => $generation->error,
        ];

        if ($generation->status === 'ready') {
            $path = $generation->absoluteAudioPath();
            $bytes = $path !== null && is_file($path) ? file_get_contents($path) : false;

            if ($bytes !== false && $bytes !== '') {
                $payload['audio_base64'] = base64_encode($bytes);
                $payload['mime'] = 'audio/mpeg';
                $payload['filename'] = $generation->filename ?? 'tts.mp3';
                $payload['reference_name'] = $generation->reference_name;

                @unlink($path);
                $generation->forceFill(['audio_path' => null])->saveQuietly();
            }
        }

        return response()->json($payload);
    }

    /** Livros do usuário com a contagem de áudios salvos. */
    public function books(Request $request)
    {
        $books = $request->user()->ttsBooks()
            ->withCount('audios')
            ->orderBy('name')
            ->get()
            ->map(fn (TtsBook $book) => [
                'id' => $book->id,
                'name' => $book->name,
                'audios_count' => $book->audios_count,
                'created_at' => $book->created_at?->toISOString(),
            ])
            ->values();

        return response()->json(['books' => $books]);
    }

    public function storeBook(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $book = $request->user()->ttsBooks()->firstOrCreate(
            ['name' => $validated['name']],
        );

        return response()->json([
            'ok' => true,
            'message' => 'Livro "'.$book->name.'" criado.',
            'book' => [
                'id' => $book->id,
                'name' => $book->name,
                'audios_count' => $book->audios()->count(),
                'created_at' => $book->created_at?->toISOString(),
            ],
        ]);
    }

    public function destroyBook(Request $request, TtsBook $book)
    {
        abort_unless($book->user_id === $request->user()->id, 403);

        foreach ($book->audios as $audio) {
            Storage::disk('public')->delete($audio->audio_path);
        }
        $book->delete();

        return response()->json(['ok' => true, 'message' => 'Livro excluído.']);
    }

    /** Áudios salvos em um livro (ordem definida pelo usuário). */
    public function bookAudios(Request $request, TtsBook $book)
    {
        abort_unless($book->user_id === $request->user()->id, 403);

        $audios = $book->audios()
            ->orderBy('position')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (TtsBookAudio $audio) => [
                'id' => $audio->id,
                'title' => $audio->title,
                'engine' => $audio->engine,
                'voice_name' => $audio->voice_name,
                'reference_name' => $audio->reference_name,
                'duration_seconds' => $audio->duration_seconds,
                'audio_url' => $audio->audio_url,
                'created_at' => $audio->created_at?->toISOString(),
            ])
            ->values();

        return response()->json(['audios' => $audios]);
    }

    /**
     * Salva um áudio gerado em um livro: o navegador envia o blob do áudio
     * (em memória desde a geração) + título de identificação e metadados.
     */
    public function storeBookAudio(Request $request, TtsBook $book)
    {
        abort_unless($book->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'audio' => ['required', 'file', 'mimes:mp3,wav,m4a,ogg,flac,opus,webm', 'max:51200'],
            'engine' => ['nullable', 'string', 'max:120'],
            'voice_name' => ['nullable', 'string', 'max:200'],
            'reference_name' => ['nullable', 'string', 'max:200'],
            'duration_seconds' => ['nullable', 'numeric', 'min:0', 'max:36000'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('audio');

        $path = $file->storeAs(
            "tts-books/{$book->id}",
            'audio-'.uniqid().'.'.strtolower($file->getClientOriginalExtension() ?: 'mp3'),
            'public',
        );

        $audio = $book->audios()->create([
            'title' => $validated['title'],
            'audio_path' => $path,
            'engine' => $validated['engine'] ?? null,
            'voice_name' => $validated['voice_name'] ?? null,
            'reference_name' => $validated['reference_name'] ?? null,
            'duration_seconds' => $validated['duration_seconds'] ?? null,
            // novos áudios entram no fim da ordem do livro
            'position' => (int) $book->audios()->max('position') + 1,
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Áudio salvo em "'.$book->name.'".',
            'audio' => [
                'id' => $audio->id,
                'title' => $audio->title,
                'engine' => $audio->engine,
                'voice_name' => $audio->voice_name,
                'reference_name' => $audio->reference_name,
                'duration_seconds' => $audio->duration_seconds,
                'audio_url' => $audio->audio_url,
                'created_at' => $audio->created_at?->toISOString(),
            ],
        ]);
    }

    public function destroyAudio(Request $request, TtsBookAudio $audio)
    {
        $book = $audio->book;
        abort_unless($book !== null && $book->user_id === $request->user()->id, 403);

        Storage::disk('public')->delete($audio->audio_path);
        $audio->delete();

        return response()->json(['ok' => true, 'message' => 'Áudio excluído.']);
    }

    /**
     * Salva a ordem dos áudios do livro (drag-drop): o array de ids na ordem
     * escolhida pelo usuário vira a sequência de posições.
     */
    public function reorderAudios(Request $request, TtsBook $book)
    {
        abort_unless($book->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $owned = $book->audios()->pluck('id');
        $unknown = array_diff($validated['ids'], $owned->all());
        abort_if(count($unknown) > 0, 422, 'Áudio não pertence a este livro.');

        foreach (array_values($validated['ids']) as $index => $id) {
            $book->audios()->whereKey($id)->update(['position' => $index + 1]);
        }

        return response()->json(['ok' => true, 'message' => 'Ordem salva.']);
    }

    /**
     * "Importar Audio Livro": junta todos os áudios do livro na ordem definida
     * — 1 s de silêncio entre um e outro — e codifica com as preferências de
     * áudio de Configurações → Multimídia. Devolve o arquivo para download.
     */
    public function exportBook(Request $request, TtsBook $book)
    {
        abort_unless($book->user_id === $request->user()->id, 403);

        $audios = $book->audios()
            ->orderBy('position')
            ->orderByDesc('created_at')
            ->get();
        abort_if($audios->isEmpty(), 422, 'O livro não tem áudios para importar.');

        $settings = MediaCodecs::forUser($request->user());
        $rate = (int) ($settings['audio_sample_rate'] ?: 48000);
        $extension = MediaCodecs::audioExtension($settings['audio_codec']);

        $tempDir = storage_path('app/tmp/tts-book-export-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        $output = null;
        try {
            // Binário da config: o Apache roda como serviço do Windows, com o
            // PATH do sistema (sem a pasta do ffmpeg) — o nome simples só
            // resolve no CLI, onde vale o PATH do usuário
            $command = [(string) config('fishdub.ffmpeg', 'ffmpeg'), '-y'];
            $filterParts = [];
            $concatLabels = [];
            $inputIndex = 0;

            foreach ($audios as $index => $audio) {
                $path = $audio->absoluteAudioPath();
                if (! is_file($path)) {
                    abort(422, "Arquivo do áudio \"{$audio->title}\" não encontrado.");
                }

                $command[] = '-i';
                $command[] = $path;
                $filterParts[] = "[{$inputIndex}:a]aresample={$rate},aformat=sample_fmts=fltp:channel_layouts=stereo[a{$inputIndex}]";
                $concatLabels[] = "[a{$inputIndex}]";
                $inputIndex++;

                // 1 s de silêncio entre um áudio e outro
                if ($index < $audios->count() - 1) {
                    $command[] = '-f';
                    $command[] = 'lavfi';
                    $command[] = '-t';
                    $command[] = '1';
                    $command[] = '-i';
                    $command[] = "anullsrc=r={$rate}:cl=stereo";
                    $filterParts[] = "[{$inputIndex}:a]aresample={$rate},aformat=sample_fmts=fltp:channel_layouts=stereo[a{$inputIndex}]";
                    $concatLabels[] = "[a{$inputIndex}]";
                    $inputIndex++;
                }
            }

            $filterParts[] = implode('', $concatLabels)."concat=n={$inputIndex}:v=0:a=1[out]";

            // Filtro em arquivo: evita o limite de linha de comando do Windows
            $filterFile = $tempDir.DIRECTORY_SEPARATOR.'filter.txt';
            file_put_contents($filterFile, implode(';', $filterParts));

            $output = $tempDir.DIRECTORY_SEPARATOR.'book.'.$extension;
            $command = array_merge($command, [
                ...FfmpegFilterScript::args($filterFile), // sintaxe nova/antiga conforme o binário
                '-map', '[out]',
            ]);
            $command = array_merge($command, MediaCodecs::audioEncoderArgs(
                $settings['audio_codec'],
                '',
                $settings['audio_bitrate'],
                $settings['audio_sample_rate'],
                $settings['audio_bit_depth'],
            ));
            $command[] = $output;

            $process = new Process($command);
            $process->setTimeout(600);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($output)) {
                abort(500, 'Falha ao montar o áudio do livro: '.mb_substr($process->getErrorOutput(), 0, 400));
            }

            $filename = Str::slug($book->name).'.'.$extension;

            return response()->download($output, $filename, [
                'Content-Type' => 'application/octet-stream',
            ])->deleteFileAfterSend(true);
        } finally {
            // download com deleteFileAfterSend cuida do próprio output
            /** @var array<string> $files */
            $files = is_dir($tempDir) ? array_diff(scandir($tempDir), ['.', '..']) : [];
            foreach ($files as $file) {
                if ($tempDir.DIRECTORY_SEPARATOR.$file !== $output) {
                    @unlink($tempDir.DIRECTORY_SEPARATOR.$file);
                }
            }
            // retry: Windows/antivírus pode segurar o diretório por um instante
            for ($attempt = 0; $attempt < 5; $attempt++) {
                if (@rmdir($tempDir) || ! is_dir($tempDir)) {
                    break;
                }
                usleep(150_000);
            }
        }
    }

    /**
     * Modo híbrido TTS + STS: ativo quando a estratégia de geração do
     * usuário é tts_sts e o motor STS padrão está instalado.
     *
     * @return array{enabled: bool, sts_label: ?string}
     */
    protected function hybridStatus(Request $request): array
    {
        $strategy = app(SettingsRepository::class)->get($request->user(), SettingKeys::GENERATION_STRATEGY);

        if ($strategy !== 'tts_sts') {
            return ['enabled' => false, 'sts_label' => null];
        }

        $manager = app(StsManager::class);
        $default = $manager->defaultEngine($request->user());
        if (! $manager->has($default)) {
            return ['enabled' => false, 'sts_label' => null];
        }

        return [
            'enabled' => $manager->engine($default)->installed(),
            'sts_label' => (string) (config("engines.sts.{$default}.label") ?? $default),
        ];
    }

    /**
     * Vozes canônicas do usuário que podem falar pelo motor informado:
     * nuvem exige o binding pronto; motores locais de clonagem exigem o
     * clipe de referência (Fish Speech também o texto de exemplo). O avatar
     * acompanha cada voz para o seletor da tela.
     *
     * @return array<int, array{id: int, name: string, avatar_url: ?string}>
     */
    protected function voicesForEngine($user, string $engine): array
    {
        return Voice::where('user_id', $user->id)
            ->with('bindings')
            ->orderBy('name')
            ->get()
            ->filter(function (Voice $voice) use ($engine) {
                return match ($engine) {
                    'fish' => $voice->fish_audio_voice_id !== null
                        || (string) ($voice->binding('fish')?->provider_voice_id ?? '') !== '',
                    'elevenlabs' => (string) ($voice->binding('elevenlabs')?->provider_voice_id ?? '') !== '',
                    // Fish Speech/Drama-3 ficam no default (clipe de
                    // referência): sem o texto do clipe, a GERAÇÃO transcreve
                    // o áudio sozinha antes (VoiceReferenceTranscriber)
                    default => $voice->reference_audio_path !== null,
                };
            })
            ->map(fn (Voice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'avatar_url' => $voice->avatar_url,
            ])
            ->values()
            ->all();
    }
}
