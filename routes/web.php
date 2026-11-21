<?php

use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\ChapterController;
use App\Http\Controllers\ClientErrorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmotionController;
use App\Http\Controllers\HardwareStatusController;
use App\Http\Controllers\ModelsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectDriveController;
use App\Http\Controllers\ReferenceVoiceController;
use App\Http\Controllers\Settings\EngineSettingsController;
use App\Http\Controllers\TrackController;
use App\Http\Controllers\TimelineMarkerController;
use App\Http\Controllers\TtsController;
use App\Http\Controllers\VoiceController;
use App\Http\Controllers\VoiceLabController;
use App\Http\Controllers\SongController;
use App\Http\Controllers\SongGenerationController;
use App\Http\Controllers\VoiceDescriptorController;
use Illuminate\Support\Facades\Route;

// Logo estático (public/images — FORA de public/build: o npm run build
// limpa o outDir do Vite e apagaria o arquivo)
Route::get('/logo-white', function () {
    return response()->file(public_path('images/logo-white.png'));
})->name('logo-white');

// A tela inicial do produto É o dashboard, direto em '/' (a janela do
// desktop abre nessa URL); '/dashboard' fica como apelito permanente.
Route::get('/', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])->name('dashboard');

Route::get('/dashboard', function () {
    return redirect()->route('dashboard');
});

// Erros não tratados do navegador (React/JS) → log do Laravel (Log Viewer)
Route::post('/client-errors', [ClientErrorController::class, 'store'])
    ->name('clientErrors.store');

// Fecha o aplicativo desktop (botão X do canto superior direito)
Route::post('/app/quit', [AppController::class, 'quit'])
    ->name('app.quit');
// Sessão administrativa: gerenciar usuários (listar/cadastrar/editar)
Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
    Route::get('/users', [UserManagementController::class, 'index'])
        ->name('admin.users.index');
    Route::post('/users', [UserManagementController::class, 'store'])
        ->name('admin.users.store');
    Route::match(['put', 'patch'], '/users/{user}', [UserManagementController::class, 'update'])
        ->name('admin.users.update');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/settings/engines', [EngineSettingsController::class, 'index'])->name('settings.engines');
    Route::post('/settings/engines/{engine}/credentials', [EngineSettingsController::class, 'storeCredential'])->name('settings.engines.credentials.store');
    Route::delete('/settings/engines/{engine}/credentials', [EngineSettingsController::class, 'destroyCredential'])->name('settings.engines.credentials.destroy');
    Route::post('/settings/engines/{engine}/test', [EngineSettingsController::class, 'testCredential'])->name('settings.engines.test');
    Route::post('/settings/engines/fish/model', [EngineSettingsController::class, 'storeFishModel'])->name('settings.engines.fish-model.store');
    Route::patch('/settings/engines/defaults', [EngineSettingsController::class, 'updateDefaults'])->name('settings.engines.defaults');
    Route::patch('/settings/engines/hardware', [EngineSettingsController::class, 'updateHardware'])->name('settings.engines.hardware');

    // Google Drive: vínculo do projeto (OAuth — ProjectDriveController)
    Route::get('/cloud/google/callback', [ProjectDriveController::class, 'callback'])
        ->name('cloud.google.callback');
    Route::get('/projects/{project}/drive/connect', [ProjectDriveController::class, 'connect'])
        ->name('projects.drive.connect');
    Route::post('/projects/{project}/drive/disconnect', [ProjectDriveController::class, 'disconnect'])
        ->name('projects.drive.disconnect');
    Route::post('/settings/engines/elevenlabs/import-voices', [EngineSettingsController::class, 'importElevenLabsVoices'])->name('settings.engines.elevenlabs.import');
    Route::post('/settings/engines/install-pending', [EngineSettingsController::class, 'startEnginesInstall'])->name('settings.engines.install.start');
    Route::get('/settings/engines/install-status', [EngineSettingsController::class, 'enginesInstallStatus'])->name('settings.engines.install.status');
    Route::post('/settings/engines/manual-install', [EngineSettingsController::class, 'startManualInstall'])->name('settings.engines.manual-install.start');
    Route::get('/settings/engines/manual-install/status', [EngineSettingsController::class, 'manualInstallStatus'])->name('settings.engines.manual-install.status');
    Route::get('/settings/engines/comfyui-status', [EngineSettingsController::class, 'comfyuiStatus'])->name('settings.engines.comfyui.status');
    Route::post('/settings/hf-token', [EngineSettingsController::class, 'storeHfToken'])->name('settings.hf-token.store');
    Route::delete('/settings/hf-token', [EngineSettingsController::class, 'destroyHfToken'])->name('settings.hf-token.destroy');

    Route::get('/voices/sample/download', [VoiceController::class, 'downloadSample'])->name('voices.sample.download');
    Route::get('/voices/sample/{voice}', [VoiceController::class, 'sample'])->name('voices.sample');
    Route::get('/voices/mine', [VoiceController::class, 'myVoices'])->name('voices.mine');
    Route::get('/voices/search', [VoiceController::class, 'search'])->name('voices.search');
    Route::post('/voices/adopt', [VoiceController::class, 'adopt'])->name('voices.adopt');
    Route::post('/voices/clone', [VoiceController::class, 'store'])->name('voices.clone');
    Route::post('/voices/design', [VoiceController::class, 'design'])->name('voices.design');
    Route::post('/voices/analyze', [VoiceController::class, 'analyzeVoice'])->name('voices.analyzeVoice');
    Route::post('/voices/local', [VoiceController::class, 'storeLocal'])->name('voices.storeLocal');
    Route::get('/voices/local/backup', [VoiceController::class, 'backupLocal'])->name('voices.backupLocal');
    Route::post('/voices/local/restore', [VoiceController::class, 'restoreLocal'])->name('voices.restoreLocal');
    Route::match(['put', 'patch'], '/voices/local/{voice}/update', [VoiceController::class, 'updateLocal'])->name('voices.updateLocal');
    Route::delete('/voices/local/{voice}', [VoiceController::class, 'destroyLocal'])->name('voices.destroyLocal');
    Route::post('/voices/{voice}/transcribe-reference', [VoiceController::class, 'transcribeReference'])->name('voices.transcribeReference');
    Route::get('/voices/{voice}/transcribe-reference/status', [VoiceController::class, 'transcribeReferenceStatus'])->name('voices.transcribeReference.status');
    Route::get('/voices/{voice}/reference-audio', [VoiceController::class, 'referenceAudio'])->name('voices.reference-audio');
    Route::post('/voices/{voice}/enable-fish', [VoiceController::class, 'enableFish'])->name('voices.enableFish');
    Route::post('/voices/{voice}/make-local', [VoiceController::class, 'makeLocal'])->name('voices.makeLocal');
    Route::post('/voices/make-local-from-catalog', [VoiceController::class, 'makeLocalFromCatalog'])->name('voices.makeLocalFromCatalog');
    Route::get('/reference-voices', [ReferenceVoiceController::class, 'index'])->name('referenceVoices.index');
    Route::get('/reference-voices/all', [ReferenceVoiceController::class, 'all'])->name('referenceVoices.all');
    Route::get('/reference-voices/recent', [ReferenceVoiceController::class, 'recent'])->name('referenceVoices.recent');
    Route::post('/reference-voices/{reference_voice}/append-reference', [ReferenceVoiceController::class, 'appendClip'])->name('referenceVoices.appendReference');
    Route::post('/reference-voices/{reference_voice}/add-audio', [ReferenceVoiceController::class, 'addAudio'])->name('referenceVoices.addAudio');
    Route::delete('/reference-voices/{reference_voice}/segments/{index}', [ReferenceVoiceController::class, 'removeSegment'])->name('referenceVoices.removeSegment');
    // Calibração STS atrelada à voz de referência: leitura/salva/reset POR
    // engine — cada voz pode ter uma configuração para cada motor
    Route::get('/reference-voices/{reference_voice}/sts-params', [ReferenceVoiceController::class, 'stsParams'])->name('referenceVoices.stsParams');
    Route::patch('/reference-voices/{reference_voice}/sts-params/{engine}', [ReferenceVoiceController::class, 'saveStsParams'])->name('referenceVoices.stsParams.save');
    Route::delete('/reference-voices/{reference_voice}/sts-params/{engine}', [ReferenceVoiceController::class, 'resetStsParams'])->name('referenceVoices.stsParams.reset');
    Route::post('/reference-voices', [ReferenceVoiceController::class, 'store'])->name('referenceVoices.store');
    Route::post('/reference-voices/from-fish', [ReferenceVoiceController::class, 'fromFish'])->name('referenceVoices.fromFish');
    Route::post('/reference-voices/from-elevenlabs', [ReferenceVoiceController::class, 'fromElevenLabs'])->name('referenceVoices.fromElevenLabs');
    Route::post('/reference-voices/from-local', [ReferenceVoiceController::class, 'fromLocal'])->name('referenceVoices.fromLocal');
    Route::match(['put', 'patch'], '/reference-voices/{referenceVoice}', [ReferenceVoiceController::class, 'update'])->name('referenceVoices.update');
    Route::delete('/reference-voices/{referenceVoice}', [ReferenceVoiceController::class, 'destroy'])->name('referenceVoices.destroy');
    Route::get('/voices/design-engines', [VoiceController::class, 'designEngines'])->name('voices.designEngines');
    Route::get('/voices/elevenlabs-imported', [VoiceController::class, 'elevenlabsVoices'])->name('voices.elevenlabsImported');
    Route::resource('projects', ProjectController::class);
    Route::resource('voices', VoiceController::class);
    Route::resource('emotions', EmotionController::class)->only(['index', 'store', 'destroy']);
    Route::get('/voice-descriptors/options', [VoiceDescriptorController::class, 'options'])->name('voiceDescriptors.options');
    Route::resource('voice-descriptors', VoiceDescriptorController::class)
        ->only(['index', 'store', 'destroy'])
        ->names([
            'index' => 'voiceDescriptors.index',
            'store' => 'voiceDescriptors.store',
            'destroy' => 'voiceDescriptors.destroy',
        ]);

    Route::get('/tts', [TtsController::class, 'index'])->name('tts.index');
    Route::get('/tts/engines', [TtsController::class, 'engines'])->name('tts.engines');
    Route::post('/tts/generate', [TtsController::class, 'generate'])->name('tts.generate');
    Route::get('/tts/generations/{generation}/status', [TtsController::class, 'generationStatus'])
        ->name('tts.generations.status');

    // Voice Lab — "Modificação de Voz": tela EFÊMERA de conversão de timbre
    // (Seed-VC V2 × Chatterbox VC). Nada é salvo em banco — só se transforma
    // em voz local pelo fluxo canônico voices.storeLocal
    Route::get('/voice-lab', [VoiceLabController::class, 'index'])->name('voiceLab.index');
    Route::post('/voice-lab/prepare', [VoiceLabController::class, 'prepare'])->name('voiceLab.prepare');
    Route::post('/voice-lab/generate', [VoiceLabController::class, 'generate'])->name('voiceLab.generate');
    Route::get('/voice-lab/generations/{jobId}/status', [VoiceLabController::class, 'status'])
        ->name('voiceLab.generations.status');
    // "Livros": grupos do usuário para guardar os áudios gerados na tela TTS
    Route::get('/tts/books', [TtsController::class, 'books'])->name('tts.books');
    Route::post('/tts/books', [TtsController::class, 'storeBook'])->name('tts.books.store');
    Route::delete('/tts/books/{book}', [TtsController::class, 'destroyBook'])->name('tts.books.destroy');
    Route::get('/tts/books/{book}/audios', [TtsController::class, 'bookAudios'])->name('tts.books.audios');
    Route::post('/tts/books/{book}/audios', [TtsController::class, 'storeBookAudio'])->name('tts.books.audios.store');
    Route::post('/tts/books/{book}/audios/reorder', [TtsController::class, 'reorderAudios'])->name('tts.books.audios.reorder');
    Route::get('/tts/books/{book}/export', [TtsController::class, 'exportBook'])->name('tts.books.export');
    Route::delete('/tts/audios/{audio}', [TtsController::class, 'destroyAudio'])->name('tts.audios.destroy');

    Route::get('/projects/{project}/chapters/{chapter}/editor', [ChapterController::class, 'show'])
        ->name('editor.show');

    // Módulo de Dublagem de Músicas (covers) — docs/MODULO_MUSICAS. S0:
    // fundação (CRUD de canções + ciclo das gerações); S1/S2/S3/S4/S7:
    // áudio+extração, grade de letra, geração YuE2, partitura e a rota
    // "voz do sistema canta"
    Route::get('/songs', [SongController::class, 'index'])->name('songs.index');
    Route::post('/projects/{project}/songs', [SongController::class, 'store'])
        ->name('projects.songs.store');
    Route::get('/songs/{song}', [SongController::class, 'show'])->name('songs.show');
    Route::match(['put', 'patch'], '/songs/{song}', [SongController::class, 'update'])
        ->name('songs.update');
    Route::delete('/songs/{song}', [SongController::class, 'destroy'])->name('songs.destroy');
    // S1 — áudio original + extração de vocal (Demucs two-stems)
    Route::post('/songs/{song}/audio', [SongController::class, 'storeAudio'])
        ->name('songs.audio.store');
    Route::post('/songs/{song}/extract-vocals', [SongController::class, 'extractVocals'])
        ->name('songs.extract');
    Route::get('/songs/{song}/status', [SongController::class, 'extractionStatus'])
        ->name('songs.status');
    Route::patch('/songs/{song}/active-audio', [SongController::class, 'updateActiveAudio'])
        ->name('songs.active-audio');
    // S2 — grade de letra
    Route::put('/songs/{song}/lines', [SongController::class, 'updateLines'])
        ->name('songs.lines.update');
    Route::get('/songs/{song}/lyrics-preview', [SongController::class, 'lyricsPreview'])
        ->name('songs.lyrics-preview');
    // S4 — partitura ABC
    Route::post('/songs/{song}/score', [SongController::class, 'storeScore'])
        ->name('songs.score.store');
    Route::get('/songs/{song}/score', [SongController::class, 'showScore'])
        ->name('songs.score.show');
    Route::put('/songs/{song}/score/lyrics', [SongController::class, 'updateScoreLyrics'])
        ->name('songs.score.lyrics');
    Route::get('/songs/{song}/score/download', [SongController::class, 'downloadScore'])
        ->name('songs.score.download');
    // S7 — voz do sistema canta (STS sobre o stem vocal + mix)
    Route::post('/songs/{song}/sing', [SongController::class, 'sing'])
        ->name('songs.sing');
    // S6 — presets de style do estúdio
    Route::post('/songs/style-presets', [SongController::class, 'storeStylePreset'])
        ->name('songs.style-presets.store');
    Route::delete('/songs/style-presets/{index}', [SongController::class, 'destroyStylePreset'])
        ->name('songs.style-presets.destroy');
    Route::get('/songs/{song}/generations', [SongGenerationController::class, 'index'])
        ->name('songs.generations.index');
    Route::post('/songs/{song}/generations', [SongGenerationController::class, 'store'])
        ->name('songs.generations.store');
    Route::get('/song-generations/{generation}/status', [SongGenerationController::class, 'status'])
        ->name('song-generations.status');
    Route::match(['put', 'patch'], '/song-generations/{generation}', [SongGenerationController::class, 'update'])
        ->name('song-generations.update');
    Route::delete('/song-generations/{generation}', [SongGenerationController::class, 'destroy'])
        ->name('song-generations.destroy');
    Route::get('/song-generations/{generation}/download', [SongGenerationController::class, 'download'])
        ->name('song-generations.download');
    Route::post('/projects/{project}/chapters/{chapter}/video', [ChapterController::class, 'uploadVideo'])
        ->name('chapters.video');
    Route::delete('/projects/{project}/chapters/{chapter}/video', [ChapterController::class, 'destroyVideo'])
        ->name('chapters.video.destroy');
    Route::post('/projects/{project}/chapters', [ChapterController::class, 'store'])
        ->name('chapters.store');
    Route::post('/projects/{project}/chapters/reorder', [ChapterController::class, 'reorder'])
        ->name('chapters.reorder');
    Route::patch('/projects/{project}/chapters/{chapter}', [ChapterController::class, 'update'])
        ->name('chapters.update');
    Route::delete('/projects/{project}/chapters/{chapter}', [ChapterController::class, 'destroy'])
        ->name('chapters.destroy');
    Route::post('/projects/{project}/chapters/{chapter}/tracks', [TrackController::class, 'store'])
        ->name('tracks.store');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/reorder', [TrackController::class, 'reorder'])
        ->name('tracks.reorder');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/autosave', [TrackController::class, 'autosave'])
        ->name('tracks.autosave');
    Route::patch('/projects/{project}/chapters/{chapter}/tracks/{track}', [TrackController::class, 'update'])
        ->name('tracks.update');
    Route::patch('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/move', [TrackController::class, 'moveClip'])
        ->name('clips.move');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/move-to-track/{targetTrack}', [TrackController::class, 'moveClipToTrack'])
        ->name('clips.moveToTrack');
    Route::patch('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}', [TrackController::class, 'updateClip'])
        ->name('clips.update');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/generate-audio', [TrackController::class, 'generateAudio'])
        ->name('clips.generateAudio');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/regenerate-audio', [TrackController::class, 'regenerateAudio'])
        ->name('clips.regenerateAudio');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/convert-voice', [TrackController::class, 'convertVoice'])
        ->name('clips.convertVoice');
    Route::get('/generations/{generation}/status', [TrackController::class, 'generationStatus'])
        ->name('clips.generateAudio.status');
    Route::get('/models/status', [ModelsController::class, 'status'])->name('models.status');
    Route::get('/hardware/status', [HardwareStatusController::class, 'index'])->name('hardware.status');
    Route::post('/models/preload-sts', [ModelsController::class, 'preloadSts'])->name('models.preloadSts');
    Route::post('/models/eject', [ModelsController::class, 'eject'])->name('models.eject');
    Route::post('/models/switch', [ModelsController::class, 'switch'])->name('models.switch');
    Route::get('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/history', [TrackController::class, 'clipHistory'])
        ->name('clips.history');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/history/{history}/use', [TrackController::class, 'useHistory'])
        ->name('clips.history.use');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/split', [TrackController::class, 'splitClip'])
        ->name('clips.split');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/sync-clips', [TrackController::class, 'syncClips'])
        ->name('tracks.syncClips');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips', [TrackController::class, 'storeClip'])
        ->name('clips.store');
    Route::delete('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}', [TrackController::class, 'destroyClip'])
        ->name('clips.destroy');
    Route::delete('/projects/{project}/chapters/{chapter}/tracks/{track}', [TrackController::class, 'destroy'])
        ->name('tracks.destroy');
    Route::get('/projects/{project}/chapters/{chapter}/tracks/{track}/export-srt', [TrackController::class, 'exportSrt'])
        ->name('tracks.exportSrt');
    Route::get('/projects/{project}/chapters/{chapter}/tracks/{track}/export-audio', [TrackController::class, 'exportAudio'])
        ->name('tracks.exportAudio');
    Route::get('/projects/{project}/chapters/{chapter}/tracks/{track}/export-audio/{export}/status', [TrackController::class, 'exportAudioStatus'])
        ->name('tracks.exportAudio.status');
    Route::get('/projects/{project}/chapters/{chapter}/tracks/{track}/export-audio/{export}/download', [TrackController::class, 'exportAudioDownload'])
        ->name('tracks.exportAudio.download');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/import-subtitle', [TrackController::class, 'importSubtitle'])
        ->name('tracks.importSubtitle');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/import-audio', [TrackController::class, 'importAudio'])
        ->name('tracks.importAudio');
    Route::post('/projects/{project}/chapters/{chapter}/split-stems', [TrackController::class, 'splitStems'])
        ->name('chapters.splitStems');
    Route::post('/projects/{project}/chapters/{chapter}/tracks/{track}/clips/{clip}/split-stems', [TrackController::class, 'splitClipStems'])
        ->name('clips.splitStems');
    Route::get('/projects/{project}/chapters/{chapter}/split-stems/{split}/status', [TrackController::class, 'splitClipStemsStatus'])
        ->name('clips.splitStems.status');
    Route::post('/projects/{project}/chapters/{chapter}/transcribe', [ChapterController::class, 'transcribe'])
        ->name('chapters.transcribe');
    Route::get('/projects/{project}/chapters/{chapter}/transcriptions/{transcription}/status', [ChapterController::class, 'transcriptionStatus'])
        ->name('chapters.transcription.status');
    Route::get('/projects/{project}/chapters/{chapter}/transcriptions/{transcription}/srt', [ChapterController::class, 'transcriptionSrt'])
        ->name('chapters.transcription.srt');
    Route::post('/projects/{project}/chapters/{chapter}/transcriptions/{transcription}/apply', [ChapterController::class, 'transcriptionApply'])
        ->name('chapters.transcription.apply');
    Route::post('/projects/{project}/chapters/{chapter}/mixdown', [ChapterController::class, 'mixdownAudio'])
        ->name('chapters.mixdown');
    Route::get('/projects/{project}/chapters/{chapter}/mixdown/{export}/status', [ChapterController::class, 'mixdownStatus'])
        ->name('chapters.mixdown.status');
    Route::get('/projects/{project}/chapters/{chapter}/mixdown/{export}/download', [ChapterController::class, 'mixdownDownload'])
        ->name('chapters.mixdown.download');
    Route::post('/projects/{project}/chapters/{chapter}/export-video', [ChapterController::class, 'exportVideo'])
        ->name('chapters.videoExport');
    Route::get('/projects/{project}/chapters/{chapter}/export-video/{export}/status', [ChapterController::class, 'exportVideoStatus'])
        ->name('chapters.videoExport.status');
    Route::get('/projects/{project}/chapters/{chapter}/export-video/{export}/download', [ChapterController::class, 'exportVideoDownload'])
        ->name('chapters.videoExport.download');
    Route::post('/projects/{project}/chapters/{chapter}/reference-frame', [ChapterController::class, 'referenceFrame'])
        ->name('chapters.referenceFrame');
    Route::post('/projects/{project}/chapters/{chapter}/reference-audio', [ChapterController::class, 'referenceAudio'])
        ->name('chapters.referenceAudio');
    Route::post('/projects/{project}/chapters/{chapter}/markers', [TimelineMarkerController::class, 'store'])
        ->name('chapters.markers.store');
    Route::delete('/projects/{project}/chapters/{chapter}/markers/{marker}', [TimelineMarkerController::class, 'destroy'])
        ->name('chapters.markers.destroy');
});

require __DIR__.'/auth.php';
