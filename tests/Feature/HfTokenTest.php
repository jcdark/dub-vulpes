<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\HfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HfTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(HfToken::path());
    }

    protected function tearDown(): void
    {
        @unlink(HfToken::path());
        parent::tearDown();
    }

    public function test_salva_token_informado_no_desktop_e_resolve_dele(): void
    {
        $user = User::factory()->create();
        $token = 'hf_'.str_repeat('a', 30);

        $this->actingAs($user)
            ->postJson(route('settings.hf-token.store'), ['token' => $token])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame($token, HfToken::fromFile());
    }

    public function test_rejeita_token_com_formato_invalido_sem_gravar_nada(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('settings.hf-token.store'), ['token' => 'sk_nao_e_hf'])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message_key', 'dashboard.hf_token.invalid');

        $this->assertFileDoesNotExist(HfToken::path());
    }

    public function test_espacos_em_branco_sao_ignorados_ao_salvar(): void
    {
        $user = User::factory()->create();
        $token = 'hf_'.str_repeat('c', 30);

        $this->actingAs($user)
            ->postJson(route('settings.hf-token.store'), ['token' => "  {$token}\n"])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame($token, HfToken::fromFile());
    }

    public function test_from_file_vazio_sem_arquivo(): void
    {
        $this->assertSame('', HfToken::fromFile());
    }
}
