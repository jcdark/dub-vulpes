<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->unsignedInteger('position')->default(0);
            $table->index(['project_id', 'position']);
        });

        // Popula a posição pela ordem atual (id) de cada projeto
        $projects = DB::table('chapters')
            ->select('project_id')
            ->distinct()
            ->pluck('project_id');
        foreach ($projects as $projectId) {
            DB::table('chapters')
                ->where('project_id', $projectId)
                ->orderBy('id')
                ->pluck('id')
                ->each(function (int $chapterId, int $index) {
                    DB::table('chapters')
                        ->where('id', $chapterId)
                        ->update(['position' => $index]);
                });
        }
    }

    public function down(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'position']);
            $table->dropColumn('position');
        });
    }
};
