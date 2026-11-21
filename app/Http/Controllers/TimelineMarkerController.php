<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\TimelineMarker;
use Illuminate\Http\Request;

/**
 * Marcadores da timeline do editor (linha azul nomeada no tempo):
 * listar (via show do capítulo), criar e excluir.
 */
class TimelineMarkerController extends Controller
{
    public function store(Request $request, Project $project, Chapter $chapter)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($chapter->project_id === $project->id, 404);

        $validated = $request->validate([
            'time' => ['required', 'numeric', 'min:0'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        $marker = TimelineMarker::create([
            'chapter_id' => $chapter->id,
            'user_id' => auth()->id(),
            'time' => round((float) $validated['time'], 3),
            'name' => $validated['name'],
        ]);

        return response()->json(['marker' => $this->payload($marker)]);
    }

    public function destroy(Project $project, Chapter $chapter, TimelineMarker $marker)
    {
        abort_unless($project->user_id === auth()->id(), 403);
        abort_unless($chapter->project_id === $project->id, 404);
        abort_unless($marker->chapter_id === $chapter->id, 404);

        $marker->delete();

        return response()->json(['ok' => true]);
    }

    /** Formato do marcador para o front (igual ao injetado no show). */
    private function payload(TimelineMarker $marker): array
    {
        return [
            'id' => $marker->id,
            'time' => (float) $marker->time,
            'name' => $marker->name,
        ];
    }
}
