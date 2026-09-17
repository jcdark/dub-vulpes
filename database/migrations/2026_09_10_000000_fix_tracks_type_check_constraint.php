<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // O ->change() de enum para string (2026_08_19_000001) não remove a
        // check constraint no PostgreSQL: ela continua restrita a
        // audio/subtitle e o firstOrCreate da faixa "Vídeo Original"
        // (type=video) viola a constraint no upload de vídeo. Recoloca a
        // constraint já com 'video' — mesmo formato do banco antigo.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE tracks DROP CONSTRAINT IF EXISTS tracks_type_check');
        DB::statement("ALTER TABLE tracks ADD CONSTRAINT tracks_type_check CHECK (type IN ('video', 'audio', 'subtitle'))");
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE tracks DROP CONSTRAINT IF EXISTS tracks_type_check');
    }
};
