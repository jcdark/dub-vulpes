<?php

namespace Tests\Unit;

use App\Models\UserSetting;
use App\Support\NativeAppKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class NativeAppKeyTest extends TestCase
{
    private string $arquivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arquivo = sys_get_temp_dir().'/fishdub-teste-appkey-'.uniqid('', true).'.txt';
    }

    protected function tearDown(): void
    {
        @unlink($this->arquivo);

        parent::tearDown();
    }

    public function test_resolve_cria_chave_valida_e_mantem_estavel(): void
    {
        $primeira = NativeAppKey::resolve($this->arquivo);

        $this->assertNotNull($primeira);
        $this->assertTrue(NativeAppKey::valid($primeira));
        $this->assertSame(32, strlen((string) base64_decode(substr((string) $primeira, 7), true)));
        $this->assertFileExists($this->arquivo);

        // segundo processo (worker da fila) lê a mesma chave do disco
        $this->assertSame($primeira, NativeAppKey::resolve($this->arquivo));
    }

    public function test_arquivo_corrompido_regenera_chave_valida(): void
    {
        file_put_contents($this->arquivo, 'lixo');

        $key = NativeAppKey::resolve($this->arquivo);

        $this->assertTrue(NativeAppKey::valid($key));
        $this->assertSame($key, trim((string) file_get_contents($this->arquivo)));
    }

    public function test_pasta_inacessivel_devolve_null_sem_explodir(): void
    {
        // arquivo dentro de um "arquivo" (não é pasta): mkdir/falha gravação
        $arquivo = sys_get_temp_dir().'/fishdub-teste-bloco-'.uniqid('', true);
        file_put_contents($arquivo, 'x');

        $this->assertNull(NativeAppKey::resolve($arquivo.'/chave.txt'));

        @unlink($arquivo);
    }

    public function test_cast_decripta_com_a_chave_da_maquina(): void
    {
        $setting = new UserSetting(['value' => 'sk-fish-123']);
        $this->assertNotSame('sk-fish-123', $setting->getAttributes()['value']);
        $this->assertSame('sk-fish-123', $setting->value);
    }

    public function test_cast_de_settings_de_versao_antiga_decripta_para_null(): void
    {
        // simula o upgrade: a setting foi gravada com a chave anterior ao app
        // receber a chave por máquina (valor ilegível para a chave atual).
        // setRawAttribute = o dado cru do banco, SEM passar pelo cast de
        // escrita (que criptografaria de novo com a chave atual)
        $valorAntigo = Crypt::encryptString('sk-elevenlabs-antigo');

        // troca a chave da máquina: o encrypter é singleton E a fachada
        // Crypt cacheia a instância resolvida — limpe os dois para que a
        // próxima leitura resolva com a chave nova (em produção isso não é
        // preciso: o hook da chave roda no boot, antes de qualquer Crypt)
        config(['app.key' => NativeAppKey::generate()]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $setting = new UserSetting;
        $setting->setRawAttributes(['value' => $valorAntigo]);

        $this->assertNull($setting->value);
    }

    public function test_cast_nao_envolvendo_criptografia_null_passa_null(): void
    {
        $setting = UserSetting::make(['value' => null]);

        $this->assertNull($setting->value);
        $this->assertArrayHasKey('value', $setting->getAttributes());
        $this->assertNull($setting->getAttributes()['value']);
    }

    public function test_cast_aceita_payload_invalido_sem_derrubar_a_leitura(): void
    {
        // payload que não é nem um payload válido do encrypter (dado cru do
        // banco — ex.: linha editada à mão)
        $setting = new UserSetting;
        $setting->setRawAttributes(['value' => 'definitivamente-nao-e-base64-de-payload']);

        $this->assertNull($setting->value);
    }

    public function test_decrypt_exception_ainda_e_lancada_pelo_encrypter_padrao(): void
    {
        // garante que o try/catch do cast pega a exceção certa (e que ela
        // continua existindo para outros usos do Crypt)
        $this->expectException(DecryptException::class);
        Crypt::decryptString('definitivamente-invalido');
    }
}
