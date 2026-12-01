<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Cast "encrypted" tolerante à troca de chave do app.
 *
 * O pacote desktop usa chave de criptografia por máquina (NativeAppKey):
 * quem atualiza de uma versão antiga tem settings gravadas com a chave
 * anterior e a decriptação passa a falhar. O cast padrão lançaria
 * DecryptException em qualquer leitura (crash da tela); aqui o valor vira
 * null — a setting é tratada como ausente e o usuário recadastra (ex.:
 * chave da API do Fish/ElevenLabs em Configurações → Engines).
 */
class EncryptedOrNull implements CastsAttributes
{
    public function get($model, string $key, $value, array $attributes)
    {
        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    public function set($model, string $key, $value, array $attributes)
    {
        return [$key => $value === null ? null : Crypt::encryptString($value)];
    }
}
