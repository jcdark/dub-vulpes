<?php

namespace App\Http\Controllers;

use App\Models\ReferenceVoice;
use App\Models\Track;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\FishAudioApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
        ]);

        $referenceVoice->update([
            'name' => $validated['name'],
            'language' => $validated['language'] ?? null,
        ]);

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
}
