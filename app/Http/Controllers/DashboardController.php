<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\HardwareStatus;
use App\Services\SettingsRepository;
use App\Services\Sts\StsManager;
use App\Services\Tts\TtsManager;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Dashboard', [
            'lastProject' => $this->lastProject((int) $user->id),
            'referenceVoices' => $user->referenceVoices()
                ->latest()
                ->limit(4)
                ->get()
                ->map->only(['id', 'name', 'avatar_url', 'audio_url']),
            'engines' => $this->engines($user),
            // Status/hardware não bloqueiam mais o render: com caches frias
            // allStatus (~4s em health checks) + snapshot (~2,7s de CIM)
            // deixavam a página ~8s em branco. Vem da cache quando existir;
            // o dashboard busca /models/status e /hardware/status logo na
            // montagem e o polling mantém tudo atualizado.
            'status' => [],
            'hardware' => app(HardwareStatus::class)->lastKnown() ?? [
                'gpus' => [],
                'ram' => ['total_mb' => null, 'used_mb' => null],
                'cpu_percent' => null,
                'captured_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Projeto tocado por último (card "continuar edição"): ordena por
     * updated_at, aponta o capítulo mais recente e as vozes usadas — o link
     * abre direto a tela de edição desse capítulo.
     */
    private function lastProject(int $userId): ?array
    {
        $project = Project::where('user_id', $userId)
            ->with(['chapters.tracks.voice'])
            ->latest('updated_at')
            ->first();

        if ($project === null) {
            return null;
        }

        $chapter = $project->chapters->sortByDesc('updated_at')->first();

        return [
            'id' => $project->id,
            'name' => $project->name,
            'description' => $project->description,
            'cover_url' => $project->cover_url,
            'duration' => (int) $project->chapters->sum('duration_seconds'),
            'chapter' => $chapter !== null
                ? ['id' => $chapter->id, 'name' => $chapter->name]
                : null,
            'voices' => $project->chapters
                ->flatMap->tracks
                ->map->voice
                ->filter()
                ->unique('id')
                ->values()
                ->map->only(['id', 'name', 'avatar_url']),
        ];
    }

    /**
     * Engines com o papel e o runtime declarado — o card de motores usa
     * `runtime !== null` para saber quem tem carga/ejeção pelo registry
     * (servidores dedicados ficam só com o badge de saúde). Motores STS só
     * entram quando a estratégia de geração é TTS+STS.
     */
    private function engines($user): array
    {
        $strategy = app(SettingsRepository::class)->get($user, SettingKeys::GENERATION_STRATEGY)
            ?? (string) config('fishdub.generation_strategy', 'tts');

        $roles = $strategy === 'tts_sts'
            ? ['tts' => app(TtsManager::class), 'sts' => app(StsManager::class)]
            : ['tts' => app(TtsManager::class)];

        $engines = [];

        foreach ($roles as $role => $manager) {
            foreach ($manager->available($user) as $engine) {
                $engines[] = $engine + [
                    'role' => $role,
                    'runtime' => config("engines.{$role}.{$engine['id']}.runtime"),
                ];
            }
        }

        return $engines;
    }
}
