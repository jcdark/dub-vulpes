<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\LocalServerSupervisor;
use App\Services\RunnerUnavailableException;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Support\EnginePaths;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Motor TTS local Fish Drama-3 (audio.cpp): o modelo drama3-small roda como
 * servidor dedicado (audiocpp_server.exe, instalado MANUALMENTE pelo botão
 * de Configurações → Engines) com API OpenAI-style — o provider só fala
 * HTTP. A clonagem usa o clipe canônico da voz + o texto dele (example_text)
 * como referência — por isso a voz precisa dos dois; o clipe é sempre
 * transcodificado para WAV mono 16 kHz (o servidor só decodifica WAV).
 */
class Drama3Provider implements TtsProvider
{
    /** id do modelo no drama3-server.json escrito pela instalação. */
    public const MODEL_ID = 'fish-drama3-small';

    protected ?User $contextUser = null;

    public function name(): string
    {
        return 'drama3';
    }

    /**
     * Drama-3 é expressivo por design: a entonação vem do texto e da voz de
     * referência (o server local não expõe parâmetros de amostragem). Os 5
     * presets universais existem para manter a UX padrão do app.
     *
     * @return array<string, string>
     */
    public function styles(): array
    {
        return [
            'normal' => 'Normal',
            'calmo' => 'Calmo',
            'feliz' => 'Feliz',
            'dramatico' => 'Dramático',
            'zangado' => 'Zangado',
        ];
    }

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    /** Servidor Drama-3 acessível (GET /health). O modelo vive no processo. */
    public function isConfigured(?User $user): bool
    {
        return $this->healthy();
    }

    public function installed(): bool
    {
        return EnginePaths::drama3Installed();
    }

    protected function healthy(): bool
    {
        try {
            return $this->client()->timeout(2)->connectTimeout(1)->get('/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function assertVoice(Voice $voice): void
    {
        if (! $voice->reference_audio_path || ! $voice->example_text) {
            // Mensagem específica: "vinculada" aqui significa clipe de
            // referência + transcrição dele (referência in-context)
            throw new VoiceNotBoundException(
                $this->name(),
                'A voz "'.$voice->name.'" não está vinculada ao '
                .config('engines.tts.drama3.label', 'Fish Drama-3')
                .' — este motor clona por referência e exige o clipe de referência com a transcrição dele.'
                .(! $voice->reference_audio_path ? ' Falta o clipe de referência.' : ' Falta a transcrição do clipe de referência.'),
            );
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        $this->assertVoice($voice);

        $reference = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($reference)) {
            throw new VoiceNotBoundException($this->name());
        }

        $payload = [
            'model' => self::MODEL_ID,
            'input' => $text,
            'voice_ref' => [
                'type' => 'base64',
                'data' => 'data:audio/wav;base64,'.base64_encode($this->referenceBytes($reference)),
            ],
            'reference_text' => (string) $voice->example_text,
            'response_format' => 'wav',
        ];

        try {
            $response = $this->post($payload);
        } catch (ConnectionException $e) {
            // Servidor fora do ar: tenta subir automaticamente (EXE não tem
            // terminal) e repete uma única vez quando ficar saudável.
            $supervisor = app(LocalServerSupervisor::class);
            $supervisor->ensureDrama3();

            if (! $supervisor->waitDrama3()) {
                throw $this->serverDown($e);
            }

            try {
                $response = $this->post($payload);
            } catch (ConnectionException $e) {
                throw $this->serverDown($e);
            }
        }

        $this->guard($response);

        $wav = (string) $response->body();
        if ($wav === '') {
            throw new RuntimeException('O servidor Drama-3 não devolveu áudio.');
        }

        return $this->wavToMp3($wav);
    }

    /** Motores locais não têm catálogo: as vozes são as canônicas do usuário. */
    public function listVoices(?User $user): array
    {
        return [];
    }

    /**
     * Bytes do clipe de referência para o voice_ref: o servidor só decodifica
     * WAV (um clipe MP3, mesmo pequeno, volta HTTP 500) — então SEMPRE
     * transcodifica para WAV mono 16 kHz 16-bit. O teto de 120 s mantém a
     * saída (~3,8 MB) sob o limite de 5 MiB do voice_ref.
     */
    protected function referenceBytes(string $path): string
    {
        if (! is_file($path)) {
            throw new RuntimeException('Não consegui ler o clipe de referência da voz.');
        }

        $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
        $tmp = storage_path('app/tmp/drama3-ref-'.uniqid('', true).'.wav');
        @mkdir(dirname($tmp), 0777, true);

        $process = new Process([
            $ffmpeg, '-y', '-i', $path,
            '-ac', '1', '-ar', '16000', '-sample_fmt', 's16', '-t', '120',
            $tmp,
        ]);
        $process->setTimeout(120);
        $process->run();

        try {
            if (! $process->isSuccessful() || ! is_file($tmp)) {
                throw new RuntimeException('Falha ao transcodificar o clipe de referência para o Drama-3: '
                    .mb_substr($process->getErrorOutput(), 0, 500));
            }

            $bytes = file_get_contents($tmp);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('A transcodificação do clipe de referência não gerou áudio.');
            }

            return $bytes;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * O servidor Drama-3 devolve WAV e o contrato dos providers é mp3 —
     * converte com o mesmo padrão de áudio do projeto (libmp3lame 128k).
     */
    protected function wavToMp3(string $wav): string
    {
        $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
        @mkdir(storage_path('app/tmp'), 0777, true);
        $id = uniqid('', true);
        $wavPath = storage_path('app/tmp/drama3-out-'.$id.'.wav');
        $mp3Path = storage_path('app/tmp/drama3-out-'.$id.'.mp3');
        file_put_contents($wavPath, $wav);

        $process = new Process([
            $ffmpeg, '-y', '-i', $wavPath,
            '-codec:a', 'libmp3lame', '-b:a', '128k',
            $mp3Path,
        ]);
        $process->setTimeout(120);
        $process->run();

        try {
            if (! $process->isSuccessful() || ! is_file($mp3Path)) {
                throw new RuntimeException('Falha ao converter o áudio do Drama-3 para mp3: '
                    .mb_substr($process->getErrorOutput(), 0, 500));
            }

            $bytes = file_get_contents($mp3Path);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('A conversão para mp3 não gerou áudio.');
            }

            return $bytes;
        } finally {
            @unlink($wavPath);
            @unlink($mp3Path);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function post(array $payload): Response
    {
        return $this->client()->timeout(900)->post('/v1/audio/speech', $payload);
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())->accept('audio/wav');
    }

    protected function baseUrl(): string
    {
        return rtrim((string) config('fishdub.drama3.url', 'http://127.0.0.1:8768'), '/');
    }

    protected function guard(Response $response): void
    {
        if ($response->failed()) {
            throw new RuntimeException(
                'O servidor Drama-3 respondeu HTTP '.$response->status().': '
                .mb_substr($response->body(), 0, 500),
            );
        }
    }

    protected function serverDown(ConnectionException $e): RunnerUnavailableException
    {
        return new RunnerUnavailableException(
            'Servidor Drama-3 não ficou disponível — o início automático falhou. '
            .'Consulte storage/logs/drama3.log. ('.$e->getMessage().')',
        );
    }
}
