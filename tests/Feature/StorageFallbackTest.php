<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * O disco public do Laravel 13 com 'serve' => true registra a rota nativa
 * storage/{path} — é o que faz a URL das imagens (capa de projeto, avatar
 * de voz, capa de livro) resolver no app desktop, onde o symlink
 * public/storage não existe (o storage empacotado vive no AppData).
 */
class StorageFallbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_serves_public_disk_files(): void
    {
        Storage::disk('public')->makeDirectory('covers');
        Storage::disk('public')->put('covers/capa-teste.webp', 'bytes-da-imagem');

        $this->get('/storage/covers/capa-teste.webp')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp');
    }

    public function test_missing_and_traversal_paths_are_not_found(): void
    {
        $this->get('/storage/covers/inexistente.png')->assertNotFound();
        $this->get('/storage/../.env')->assertNotFound();
    }
}
