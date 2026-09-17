<?php

namespace Tests\Unit;

use App\Support\GpuPolicy;
use Tests\TestCase;

class GpuPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        @unlink(GpuPolicy::path());
        parent::tearDown();
    }

    public function test_arquivo_ausente_significa_automatico(): void
    {
        @unlink(GpuPolicy::path());

        $this->assertNull(GpuPolicy::primaryIndex());
    }

    public function test_roundtrip_escreve_e_le_indice(): void
    {
        GpuPolicy::write(1);
        $this->assertSame(1, GpuPolicy::primaryIndex());

        GpuPolicy::write(0);
        $this->assertSame(0, GpuPolicy::primaryIndex());

        GpuPolicy::write(null);
        $this->assertNull(GpuPolicy::primaryIndex());
    }

    public function test_valores_invalidos_no_arquivo_viram_automatico(): void
    {
        file_put_contents(GpuPolicy::path(), json_encode(['primary_gpu' => 'lixo']));
        $this->assertNull(GpuPolicy::primaryIndex());

        file_put_contents(GpuPolicy::path(), 'isto não é json');
        $this->assertNull(GpuPolicy::primaryIndex());
    }
}
