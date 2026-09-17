<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HardwareStatus;
use App\Support\GpuPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class HardwareGpuSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        @unlink(GpuPolicy::path());
        parent::tearDown();
    }

    /** Máquina com N GPUs — substitui o nvidia-smi real do HardwareStatus. */
    private function fakeGpus(int $count): void
    {
        $gpus = [];
        for ($i = 0; $i < $count; $i++) {
            $gpus[] = ['index' => $i, 'name' => "GPU Fake {$i}", 'vram_total_mb' => 8192, 'vram_used_mb' => 512];
        }

        $fake = Mockery::mock(HardwareStatus::class);
        $fake->shouldReceive('snapshot')->andReturn([
            'gpus' => $gpus,
            'ram' => ['total_mb' => 16384, 'used_mb' => 4096],
            'cpu_percent' => 10.0,
            'captured_at' => now()->toIso8601String(),
        ]);
        $this->app->instance(HardwareStatus::class, $fake);
    }

    public function test_salva_gpu_automatica_como_arquivo_de_maquina(): void
    {
        $this->fakeGpus(2);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('settings.engines.hardware'), ['primary_gpu' => 'auto'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message_key', 'settings.hardware.saved');

        $this->assertFileExists(GpuPolicy::path());
        $this->assertNull(GpuPolicy::primaryIndex());

        $data = json_decode((string) file_get_contents(GpuPolicy::path()), true);
        $this->assertArrayHasKey('updated_at', $data);
    }

    public function test_salva_indice_explicito_da_gpu_principal(): void
    {
        $this->fakeGpus(2);
        $user = User::factory()->create();

        // o select do front envia STRING ("0"/"1"), não inteiro
        $this->actingAs($user)
            ->patchJson(route('settings.engines.hardware'), ['primary_gpu' => '1'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(1, GpuPolicy::primaryIndex());

        // grava também o NOME da placa: o Python casa pelo nome porque a
        // ordem do nvidia-smi pode divergir do índice do torch
        $data = json_decode((string) file_get_contents(GpuPolicy::path()), true);
        $this->assertSame('GPU Fake 1', $data['primary_gpu_name']);
    }

    public function test_recusa_indice_fora_da_lista_de_gpus(): void
    {
        $this->fakeGpus(2);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('settings.engines.hardware'), ['primary_gpu' => '5'])
            ->assertStatus(422)
            ->assertJsonPath('message_key', 'settings.hardware.invalid');

        $this->assertFileDoesNotExist(GpuPolicy::path());
    }

    public function test_sem_gpu_so_aceita_auto(): void
    {
        $this->fakeGpus(0);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('settings.engines.hardware'), ['primary_gpu' => '0'])
            ->assertStatus(422)
            ->assertJsonPath('message_key', 'settings.hardware.invalid');

        $this->actingAs($user)
            ->patchJson(route('settings.engines.hardware'), ['primary_gpu' => 'auto'])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_exige_autenticacao(): void
    {
        $this->patchJson(route('settings.engines.hardware'), ['primary_gpu' => 'auto'])
            ->assertStatus(401);
    }
}
