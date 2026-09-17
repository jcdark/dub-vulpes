<?php

namespace Tests\Unit;

use App\Services\LocalModelManager;
use App\Services\RunnerUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocalModelManagerTest extends TestCase
{
    public function test_health_checks_runner(): void
    {
        Http::fake(['*/healthz' => Http::response(['ok' => true, 'device' => 'cuda'])]);

        $manager = new LocalModelManager('http://127.0.0.1:8765');

        $this->assertTrue($manager->healthy());
        $this->assertSame('cuda', $manager->health()['device']);
    }

    public function test_health_false_when_runner_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->assertFalse((new LocalModelManager('http://127.0.0.1:8765'))->healthy());
    }

    public function test_status_throws_friendly_exception_when_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->expectException(RunnerUnavailableException::class);
        $this->expectExceptionMessage('início automático falhou');

        (new LocalModelManager('http://127.0.0.1:8765'))->status();
    }

    public function test_wait_ready_polls_until_ready(): void
    {
        Http::fakeSequence()
            ->push(['chatterbox' => ['status' => 'loading']])
            ->push(['chatterbox' => ['status' => 'ready']]);

        $this->assertTrue((new LocalModelManager('http://127.0.0.1:8765'))->waitReady('chatterbox', 5));
    }

    public function test_wait_ready_returns_false_on_error(): void
    {
        Http::fake([
            '*/models/status' => Http::response(['chatterbox' => ['status' => 'error', 'error' => 'OOM']]),
        ]);

        $this->assertFalse((new LocalModelManager('http://127.0.0.1:8765'))->waitReady('chatterbox', 5));
    }
}
