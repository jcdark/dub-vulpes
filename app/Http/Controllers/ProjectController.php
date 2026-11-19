<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\TrackClip;
use App\Models\TrackExport;
use App\Models\Voice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ProjectController extends Controller
{
    public function index()
    {
        $projects = Project::where('user_id', auth()->id())
            ->with(['tags', 'chapters.tracks.voice'])
            ->latest()
            ->get();

        $projects->each(function (Project $project) {
            $project->duration = (int) $project->chapters->sum('duration_seconds');
            $project->setRelation(
                'voices',
                $project->chapters
                    ->flatMap->tracks
                    ->map->voice
                    ->filter()
                    ->unique('id')
                    ->values()
                    ->map->only(['id', 'avatar_url']),
            );

            // Total de dublagens (capítulos) do projeto — badge do card (06/11/2026)
            $project->dubbings = $project->chapters->count();

            $project->unsetRelation('chapters');
        });

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'cover' => ['nullable', 'image', 'max:2048'],
        ]);

        $coverPath = null;
        if ($request->hasFile('cover')) {
            $coverPath = $request->file('cover')->store('covers', 'public');
        }

        $project = $request->user()->projects()->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'cover_path' => $coverPath,
        ]);

        return redirect()->route('projects.index');
    }

    public function update(Request $request, Project $project)
    {
        abort_unless($project->user_id === auth()->id(), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'cover' => ['nullable', 'image', 'max:2048'],
        ]);

        $data = [
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ];

        if ($request->hasFile('cover')) {
            // Remove a capa antiga
            if ($project->cover_path) {
                Storage::disk('public')->delete($project->cover_path);
            }
            $data['cover_path'] = $request->file('cover')->store('covers', 'public');
        }

        $project->update($data);

        return redirect()->route('projects.index');
    }

    public function destroy(Project $project)
    {
        abort_unless($project->user_id === auth()->id(), 403);

        $disk = Storage::disk('public');

        $projectId = $project->id;

        $project->chapters->each(function ($chapter) use ($disk, $projectId) {
            // Arquivos do capítulo (áudios importados, stems, exportações, legendas)
            $disk->deleteDirectory("projects/{$projectId}/chapters/{$chapter->id}");

            // Vídeo original e áudio extraído
            if ($chapter->original_video_path) {
                $disk->delete($chapter->original_video_path);
            }
            if ($chapter->original_audio_path) {
                $disk->delete($chapter->original_audio_path);
            }

            // Exportações de faixas (o cascade apaga os registros)
            $chapter->tracks()->pluck('id')->each(function (int $trackId) use ($disk) {
                TrackExport::where('track_id', $trackId)
                    ->whereNotNull('file_path')
                    ->pluck('file_path')
                    ->each(fn (string $path) => $disk->delete($path));
            });
        });

        // Capa do projeto
        if ($project->cover_path) {
            $disk->delete($project->cover_path);
        }

        // Registros: cascade apaga chapters -> tracks -> clips/exports,
        // project_tags, chapter_exports e chapter_splits
        $project->delete();

        return redirect()->route('projects.index');
    }

    public function show(Project $project)
    {
        abort_unless($project->user_id === auth()->id(), 403);

        $project->load('tags');

        $chapters = $project->chapters()
            ->with(['tracks:id,chapter_id,type'])
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'name', 'duration_seconds', 'created_at']);

        // Badges do card de capítulo (06/11/2026): itens da legenda e blocos
        // de áudio gerados (clips de faixas de áudio com arquivo pronto)
        $chapters->each(function (Chapter $chapter) {
            $subtitleTrackIds = $chapter->tracks
                ->where('type', 'subtitle')
                ->pluck('id');
            $chapter->subtitle_lines = $subtitleTrackIds->isNotEmpty()
                ? TrackClip::whereIn('track_id', $subtitleTrackIds)->count()
                : 0;

            $audioTrackIds = $chapter->tracks
                ->where('type', 'audio')
                ->pluck('id');
            $chapter->audio_clips = $audioTrackIds->isNotEmpty()
                ? TrackClip::whereIn('track_id', $audioTrackIds)
                    ->whereNotNull('media_path')->count()
                : 0;
            $chapter->unsetRelation('tracks');
        });

        $voices = Voice::whereHas('tracks', function ($query) use ($project) {
            $query->whereHas('chapter', fn ($q) => $q->where('project_id', $project->id));
        })
            ->where('user_id', auth()->id())
            ->orderBy('name')
            ->get(['id', 'name', 'avatar'])
            ->map(fn (Voice $voice) => [
                'id' => $voice->id,
                'name' => $voice->name,
                'avatar_url' => $voice->avatar_url,
            ]);

        return Inertia::render('Projects/Show', [
            'project' => $project->only(['id', 'name', 'description', 'cover_path', 'cover_url'])
                + ['drive_linked' => $project->drive_folder_id !== null],
            'chapters' => $chapters,
            'voices' => $voices,
            // Módulo de músicas (docs/MODULO_MUSICAS): canções irmãs dos
            // capítulos — "Adicionar canção" cria pela mesma tela (S5)
            'songs' => $project->songs()
                ->with('latestGeneration:id,song_id,engine,status,created_at')
                ->orderBy('position')
                ->orderBy('id')
                ->get(['id', 'name', 'original_duration_seconds', 'extract_status', 'created_at'])
                ->map(fn (Song $song) => [
                    'id' => $song->id,
                    'name' => $song->name,
                    'duration_seconds' => $song->original_duration_seconds,
                    'extract_status' => $song->extract_status,
                    'latest_generation' => $song->latestGeneration?->only(['engine', 'status']),
                    'created_at' => $song->created_at?->toISOString(),
                ]),
        ]);
    }
}
