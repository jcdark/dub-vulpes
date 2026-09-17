<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Cloud\GoogleDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Vínculo do projeto com o Google Drive do autor: botão na tela do projeto →
 * consentimento OAuth (scope configurável, default = drive completo) →
 * callback troca o código pelos tokens (cifrados na tabela settings, por
 * usuário) e cria a pasta fishDub/<projeto> no Drive. O backup dos arquivos
 * em si é a T11 (docs/tasks/T11-backup-projetos.md).
 */
class ProjectDriveController extends Controller
{
    public function __construct(protected GoogleDriveService $drive) {}

    /** Inicia o OAuth: guarda state+projeto na sessão e vai ao consentimento. */
    public function connect(Request $request, Project $project)
    {
        abort_unless($project->user_id === $request->user()->id, 403);

        if (! GoogleDriveService::configured()) {
            return redirect()->route('projects.show', $project)
                ->with('status', 'cloud.not_configured');
        }

        $request->session()->put('google_drive.oauth_state', Str::random(40));
        $request->session()->put('google_drive.project_id', $project->id);

        return redirect()->away(
            $this->drive->authUrl((string) $request->session()->get('google_drive.oauth_state')),
        );
    }

    /**
     * Volta do Google: valida o state, troca o código pelos tokens, cria a
     * pasta da série e grava o vínculo no projeto. O token fica por USUÁRIO
     * (reaproveitado pelos demais projetos e pela T11/T12).
     */
    public function callback(Request $request)
    {
        $state = (string) $request->query('state', '');
        $expected = (string) $request->session()->pull('google_drive.oauth_state', '');
        $projectId = $request->session()->pull('google_drive.project_id');

        if ($expected === '' || $projectId === null || ! hash_equals($expected, $state)) {
            abort(422, 'Estado OAuth inválido.');
        }

        $project = Project::find((int) $projectId);
        if (! $project || $project->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($request->filled('error')) {
            // usuário negou o consentimento no Google
            return redirect()->route('projects.show', $project)
                ->with('status', 'cloud.link_denied');
        }

        try {
            $this->drive->exchangeCode($request->user(), (string) $request->query('code', ''));
            $rootId = $this->drive->ensureFolder($request->user(), 'fishDub');
            $folderId = $this->drive->ensureFolder($request->user(), $project->name, $rootId);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('projects.show', $project)
                ->with('status', 'cloud.link_error');
        }

        $project->update([
            'drive_folder_id' => $folderId,
            'drive_linked_at' => now(),
        ]);

        return redirect()->route('projects.show', $project)
            ->with('status', 'cloud.linked');
    }

    /** Remove o vínculo do projeto (a pasta e os arquivos continuam no Drive). */
    public function disconnect(Request $request, Project $project)
    {
        abort_unless($project->user_id === $request->user()->id, 403);

        $project->update(['drive_folder_id' => null, 'drive_linked_at' => null]);

        return redirect()->route('projects.show', $project)
            ->with('status', 'cloud.unlinked');
    }
}
