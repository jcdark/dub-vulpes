<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\TtsManager;
use App\Services\Tts\TtsProvider;
use InvalidArgumentException;
use Tests\TestCase;

class TtsManagerTest extends TestCase
{
    protected function fakeProvider(string $name): TtsProvider
    {
        return new class($name) implements TtsProvider
        {
            public function __construct(protected string $name) {}

            public function name(): string
            {
                return $this->name;
            }

            public function styles(): array
            {
                return ['normal' => 'Normal'];
            }

            public function isConfigured(?User $user): bool
            {
                return true;
            }

            public function installed(): bool
            {
                return true;
            }

            public function assertVoice(Voice $voice): void {}

            public function tts(string $text, Voice $voice, string $style): string
            {
                return 'mp3';
            }

            public function listVoices(?User $user): array
            {
                return [];
            }

            public function withUser(?User $user): static
            {
                return $this;
            }
        };
    }

    public function test_resolves_default_engine_from_config(): void
    {
        config(['engines.tts' => [
            'fish' => ['label' => 'Fish', 'kind' => 'cloud', 'provider' => fn () => $this->fakeProvider('fish')],
        ]]);

        $manager = new TtsManager;

        $this->assertSame('fish', $manager->engine()->name());
        $this->assertTrue($manager->has('fish'));
        $this->assertFalse($manager->has('nope'));
    }

    public function test_throws_for_unknown_engine(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TtsManager)->engine('nope');
    }

    public function test_available_lists_engines_with_metadata(): void
    {
        config(['engines.tts' => [
            'fish' => ['label' => 'Fish Audio', 'kind' => 'cloud', 'provider' => fn () => $this->fakeProvider('fish')],
            'elevenlabs' => ['label' => 'ElevenLabs', 'kind' => 'cloud', 'provider' => fn () => $this->fakeProvider('elevenlabs')],
        ]]);

        $available = (new TtsManager)->available();

        $this->assertCount(2, $available);
        $this->assertSame('fish', $available[0]['id']);
        $this->assertSame('Fish Audio', $available[0]['label']);
        $this->assertSame('cloud', $available[0]['kind']);
        $this->assertTrue($available[0]['configured']);
        $this->assertArrayHasKey('styles', $available[0]);
    }
}
