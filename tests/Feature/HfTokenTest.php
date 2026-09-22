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

    public function test_salva_token_informado_no_banco_e_resolve_dele(): void
    {
        $user = User::factory()->create();
        $token = 'hf_'.str_repeat('a', 30);

        $this->actingAs($user)
            ->postJson(route('settings.hf-token.store'), ['token' => $token])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('hf.source', 'saved')
            ->assertJsonPath('hf.masked', HfToken::mask($token));

        $this->assertSame($token, HfToken::savedToken());
        $this->assertSame($token, HfToken::resolve());
        $this->assertSame('saved', HfToken::source());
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
        $this->assertSame('', HfToken::savedToken());
    }

    public function test_espacos_em_branco_sao_ignorados_ao_salvar(): void
    {
        $user = User::factory()->create();
        $token = 'hf_'.str_repeat('c', 30);

        $this->actingAs($user)
            ->postJson(route('settings.hf-token.store'), ['token' => "  {$token}\n"])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame($token, HfToken::savedToken());
    }

    public function test_from_file_vazio_sem_arquivo(): void
    {
        $this->assertSame('', HfToken::fromFile());
    }

    /**
     * Precedência do resolve(): o token especializado salvo no app (banco)
     * vence o arquivo legado da primeira abertura do desktop; sem token
     * salvo, o resolve volta para o arquivo. (A env da máquina é a última
     * fonte — não é mexida nos testes.)
     */
    public function test_token_salvo_tem_precedencia_sobre_o_arquivo_legado(): void
    {
        $user = User::factory()->create();
        $legacy = 'hf_'.str_repeat('f', 30);
        @file_put_contents(HfToken::path(), json_encode(['token' => $legacy]));

        try {
            $this->actingAs($user)
                ->postJson(route('settings.hf-token.store'), ['token' => 'hf_'.str_repeat('b', 30)])
                ->assertOk();

            $this->assertSame('hf_'.str_repeat('b', 30), HfToken::resolve());
            $this->assertSame('saved', HfToken::source());

            // Remoção pelo endpoint: resolve cai para o arquivo legado
            $this->actingAs($user)
                ->deleteJson(route('settings.hf-token.destroy'))
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('hf.source', 'file');

            $this->assertSame($legacy, HfToken::resolve());
            $this->assertSame('file', HfToken::source());
        } finally {
            @unlink(HfToken::path());
        }
    }
}
