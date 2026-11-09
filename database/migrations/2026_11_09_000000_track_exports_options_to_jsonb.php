<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // json → jsonb no PostgreSQL: o tipo json NÃO tem operador de
        // igualdade ("options" = json_encode(...) quebrava o cache do
        // Salvar áudio com "operator does not exist: json = unknown").
        // O jsonb compara diretamente. No SQLite a coluna já é text —
        // nada a fazer (o dono: 09/11/2026).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE track_exports ALTER COLUMN options TYPE jsonb USING options::jsonb');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE track_exports ALTER COLUMN options TYPE json USING options::text::json');
        }
    }
};
