<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * "Tornar voz local" (voz cloud → clipe de referência local) e backup/
 * restauração das vozes locais (ZIP com vozes.json + audios/) — regras do
 * dono (05/11/2026).
 */
class VoiceLocalBackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_make_local_baixa_a_amostra_da_voz_online(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Nuvem',
            'reference_audio_path' => null,
        ]);
        // Fonte ElevenLabs (preview_url no binding): o download é feito pela
        // facade Http — o getModel do Fish usa curl nativo (não fake-ável)
        $voice->bindings()->create([
            'provider' => 'elevenlabs',
            'status' => 'ready',
            'metadata' => ['preview_url' => 'https://storage.googleapis.com/eleven-public-prod/sample.mp3'],
        ]);

        Http::fake([
            '*eleven-public-prod*' => Http::response('FAKE-MP3-BYTES'),
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.makeLocal', $voice))
            ->assertOk()
            ->assertJson(['success' => true]);

        $voice->refresh();
        $this->assertNotNull($voice->reference_audio_path);
        $this->assertTrue(Storage::disk('public')->exists($voice->reference_audio_path));
        $this->assertSame('FAKE-MP3-BYTES', Storage::disk('public')->get($voice->reference_audio_path));
    }

    public function test_make_local_sem_amostra_disponivel_falha(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        // Sem binding Fish/ElevenLabs: nenhuma fonte de áudio (sem rede)
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Sem Amostra',
            'reference_audio_path' => null,
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.makeLocal', $voice))
            ->assertStatus(422);

        $this->assertNull($voice->fresh()->reference_audio_path);
    }

    public function test_make_local_do_catalogo_para_voz_ja_local(): void
    {
        // Card do catálogo Fish cuja voz já foi adotada e tem clipe local:
        // sucesso sem nenhuma chamada à API (o getModel usa curl nativo,
        // não fake-ável — os demais caminhos cobrem pelo ensure/Http)
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'BAN CRIANÇA',
            'fish_audio_voice_id' => 'fish-abc',
            'reference_audio_path' => null,
        ]);
        Storage::disk('public')->put('voices/'.$voice->id.'/ref.mp3', 'MP3');
        $voice->update(['reference_audio_path' => 'voices/'.$voice->id.'/ref.mp3']);

        $this->actingAs($user)
            ->postJson(route('voices.makeLocalFromCatalog'), ['fish_voice_id' => 'fish-abc'])
            ->assertOk()
            ->assertJson(['success' => true, 'voice_id' => $voice->id]);

        $this->assertSame(1, Voice::where('user_id', $user->id)->count());
    }

    public function test_backup_gera_zip_com_dados_e_audios(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $comArquivo = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Um',
            'language' => 'pt-BR',
            'tags' => ['dublado'],
            'example_text' => 'Texto de exemplo',
            'reference_audio_path' => null,
        ]);
        Storage::disk('public')->put('voices/'.$comArquivo->id.'/ref.mp3', 'MP3-UM');
        $comArquivo->update(['reference_audio_path' => 'voices/'.$comArquivo->id.'/ref.mp3']);

        $semArquivo = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz Órfã',
            'reference_audio_path' => 'voices/inexistente.mp3',
        ]);

        $response = $this->actingAs($user)->get(route('voices.backupLocal'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/zip');

        // Voz sem arquivo no disco NÃO entra no backup. A resposta é
        // BinaryFileResponse: o conteúdo vem do arquivo temporário dela
        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($zipPath));
        $payload = json_decode((string) $zip->getFromName('vozes.json'), true);
        $this->assertSame(1, count($payload['voices']));
        $this->assertSame('Voz Um', $payload['voices'][0]['name']);
        $this->assertSame('MP3-UM', $zip->getFromName($payload['voices'][0]['audio']));
        $zip->close();
    }

    public function test_restore_importa_todas_as_vozes_do_zip(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        // Monta um backup com 2 vozes (uma com avatar)
        $tmp = tempnam(sys_get_temp_dir(), 'restore-test-').'.zip';
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('audios/1-voz-um.mp3', 'MP3-UM');
        $zip->addFromString('audios/2-voz-dois.wav', 'MP3-DOIS');
        $zip->addFromString('audios/2-avatar.png', 'PNG-DOIS');
        $zip->addFromString('vozes.json', (string) json_encode([
            'version' => 1,
            'voices' => [
                [
                    'name' => 'Voz Um',
                    'description' => 'Primeira',
                    'language' => 'pt-BR',
                    'tags' => ['tag1'],
                    'example_text' => 'Exemplo um',
                    'audio' => 'audios/1-voz-um.mp3',
                    'avatar' => null,
                ],
                [
                    'name' => 'Voz Dois',
                    'audio' => 'audios/2-voz-dois.wav',
                    'avatar' => 'audios/2-avatar.png',
                ],
            ],
        ], JSON_UNESCAPED_UNICODE));
        $zip->close();

        $this->actingAs($user)
            ->postJson(route('voices.restoreLocal'), [
                'backup' => new UploadedFile($tmp, 'vozes-locais.zip', null, null, true),
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'imported' => 2]);
        unlink($tmp);

        $voices = Voice::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertSame(2, $voices->count());

        $um = $voices[0];
        $this->assertSame('Voz Um', $um->name);
        $this->assertSame('Primeira', $um->description);
        $this->assertSame('pt-BR', $um->language);
        $this->assertSame(['tag1'], $um->tags);
        $this->assertSame('Exemplo um', $um->example_text);
        $this->assertTrue(Storage::disk('public')->exists($um->reference_audio_path));
        $this->assertSame('MP3-UM', Storage::disk('public')->get($um->reference_audio_path));

        $dois = $voices[1];
        $this->assertSame('Voz Dois', $dois->name);
        $this->assertTrue(Storage::disk('public')->exists($dois->reference_audio_path));
        $this->assertSame('MP3-DOIS', Storage::disk('public')->get($dois->reference_audio_path));
        $this->assertNotNull($dois->avatar);
        $this->assertTrue(Storage::disk('public')->exists($dois->avatar));
    }

    public function test_restore_rejeita_zip_sem_vozes(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $tmp = tempnam(sys_get_temp_dir(), 'empty-').'.zip';
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('qualquer.txt', 'nada');
        $zip->close();

        $this->actingAs($user)
            ->postJson(route('voices.restoreLocal'), [
                'backup' => new UploadedFile($tmp, 'vozes.zip', null, null, true),
            ])
            ->assertStatus(422);
        unlink($tmp);

        $this->assertSame(0, Voice::where('user_id', $user->id)->count());
    }
}
