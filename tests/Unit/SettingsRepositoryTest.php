<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsRepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_persists_and_reads_setting(): void
    {
        $user = User::factory()->create();

        (new SettingsRepository)->set($user, 'generation_strategy', 'tts');

        $this->assertSame('tts', (new SettingsRepository)->get($user, 'generation_strategy'));
    }

    public function test_null_value_removes_setting(): void
    {
        $user = User::factory()->create();
        $repository = new SettingsRepository;

        $repository->set($user, 'default_tts_engine', 'elevenlabs');
        $repository->set($user, 'default_tts_engine', null);

        $this->assertNull($repository->get($user, 'default_tts_engine'));
        $this->assertSame('fish', $repository->get($user, 'default_tts_engine', 'fish'));
        $this->assertSame(0, DB::table('settings')->where('user_id', $user->id)->count());
    }

    public function test_value_is_encrypted_at_rest(): void
    {
        $user = User::factory()->create();

        (new SettingsRepository)->set($user, 'api_key_elevenlabs', 'super-secret-value-123456');

        $raw = (string) DB::table('settings')
            ->where('user_id', $user->id)
            ->where('key', 'api_key_elevenlabs')
            ->value('value');

        $this->assertNotSame('super-secret-value-123456', $raw);
        $this->assertStringStartsWith('eyJ', $raw);
        $this->assertStringNotContainsString('super-secret-value-123456', $raw);
    }

    public function test_get_with_default_when_missing(): void
    {
        $user = User::factory()->create();

        $this->assertNull((new SettingsRepository)->get($user, 'missing'));
        $this->assertSame('fallback', (new SettingsRepository)->get($user, 'missing', 'fallback'));
    }
}
