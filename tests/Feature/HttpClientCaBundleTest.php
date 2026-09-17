<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * CA bundle global do HTTP client: o php.ini do Apache (WAMP) e o PHP do EXE
 * podem vir sem cacert — o Guzzle falharia com cURL error 60 em qualquer
 * HTTPS (ex.: "Salvar e validar" do ElevenLabs). O AppServiceProvider repassa
 * o FISH_CA_BUNDLE (mesmo bundle do Fish Audio) para todas as chamadas Http::.
 */
class HttpClientCaBundleTest extends TestCase
{
    public function test_http_client_usa_ca_bundle_configurado(): void
    {
        $bundle = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-cacert-test.pem';
        file_put_contents($bundle, 'PEM');

        config(['fish.verify_ssl' => true, 'fish.ca_bundle' => $bundle]);
        $this->assertSame($bundle, Http::getOptions()['verify']);

        // Bundle apontando para arquivo inexistente: mantém o default do Guzzle
        config(['fish.ca_bundle' => 'C:/inexistente/cacert.pem']);
        $this->assertTrue(Http::getOptions()['verify']);

        // Sem bundle configurado: default do Guzzle (php.ini do ambiente)
        config(['fish.ca_bundle' => null]);
        $this->assertTrue(Http::getOptions()['verify']);

        // verify_ssl desligado: não valida certificado (dev local)
        config(['fish.verify_ssl' => false]);
        $this->assertFalse(Http::getOptions()['verify']);

        unlink($bundle);
    }
}
