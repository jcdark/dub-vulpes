<?php

namespace Tests\Unit;

use App\Support\AudioFilename;
use Tests\TestCase;

class AudioFilenameTest extends TestCase
{
    public function test_nome_concatena_motor_voz_estrategia_e_hash(): void
    {
        $name = AudioFilename::make('chatterbox', 'Maria Tavares', false);

        // "{motor}_{voz}_{TTS}_{hash-unico}.mp3" — partes slugificadas (ASCII)
        $this->assertSame(1, preg_match('/^Chatterbox-Multilingual-V3_Maria-Tavares_TTS_[0-9a-f]+\.mp3$/', $name), $name);
    }

    public function test_modo_hibrido_marca_tts_sts(): void
    {
        $name = AudioFilename::make('qwen3', 'Narradora', true);

        $this->assertSame(1, preg_match('/^Qwen3-TTS_Narradora_TTS\+STS_[0-9a-f]+\.mp3$/', $name), $name);
    }

    public function test_acentos_sao_transliterados(): void
    {
        $name = AudioFilename::make('qwen3', 'José João', false);

        $this->assertStringContainsString('Jose-Joao', $name);
    }

    public function test_engine_desconhecida_usa_o_proprio_id(): void
    {
        $name = AudioFilename::make('motor-novo', 'Voz', false);

        $this->assertStringStartsWith('motor-novo_Voz_TTS_', $name);
    }

    public function test_hash_garante_nomes_diferentes_entre_geracoes(): void
    {
        $one = AudioFilename::make('chatterbox', 'Maria', false);
        $two = AudioFilename::make('chatterbox', 'Maria', false);

        $this->assertNotSame($one, $two);
    }
}
