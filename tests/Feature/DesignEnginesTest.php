<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Engines de DESIGN do "Criar Voz"/VoiceDesignPanel: as locais (qwen3)
 * exigem o ambiente do ai-runner preparado (env-profile.json — mesma
 * condição do gate de boot do sidecar). No pacote sem o marker, o runner
 * morre no import (fastapi ausente) e o design virava "Server Error" /
 * "Engine local desconhecida no runner". OmniVoice NÃO é engine de design
 * (o runner responde 404) — é só engine de geração.
 */
class DesignEnginesTest extends TestCase
{
    use RefreshDatabase;

    private string $marker;
    private ?string $markerBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = storage_path('app/env-profile.json');

        if (is_file($this->marker)) {
            $this->markerBackup = (string) file_get_contents($this->marker);
            unlink($this->marker);
        }
    }

    protected function tearDown(): void
    {
        // Restaura o marker real da máquina byte a byte (o dev tem o dele;
        // o teste não pode deixá-lo apagado nem truncado)
        if ($this->markerBackup !== null) {
            file_put_contents($this->marker, $this->markerBackup);
        } elseif (is_file($this->marker)) {
            unlink($this->marker);
        }

        parent::tearDown();
    }

    public function test_sem_ambiente_local_apenas_nuvem_aparece(): void
    {
        config(['app.debug' => false]);

        $this->actingAs(User::factory()->create())
            ->getJson(route('voices.designEngines'))
            ->assertOk()
            ->assertJsonPath('qwen3', false)
            ->assertJsonPath('omnivoice', false);
    }

    public function test_com_env_profile_qwen3_volta_a_aparecer(): void
    {
        config(['app.debug' => false]);
        file_put_contents($this->marker, '{"prepared": true}');

        $this->actingAs(User::factory()->create())
            ->getJson(route('voices.designEngines'))
            ->assertOk()
            ->assertJsonPath('qwen3', true)
            ->assertJsonPath('omnivoice', false);
    }

    public function test_em_debug_as_locais_de_design_estao_disponiveis(): void
    {
        config(['app.debug' => true]);

        $this->actingAs(User::factory()->create())
            ->getJson(route('voices.designEngines'))
            ->assertOk()
            ->assertJsonPath('qwen3', true);
    }
}
