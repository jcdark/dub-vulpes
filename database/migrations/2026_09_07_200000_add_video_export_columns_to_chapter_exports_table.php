<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Exportação de vídeo do capítulo (Salvar Vídeo do editor): o mesmo
     * registro de export passa a distinguir áudio (mixdown) de vídeo e a
     * carregar o progresso da conversão ffmpeg (percentual + fps).
     */
    public function up(): void
    {
        Schema::table('chapter_exports', function (Blueprint $table) {
            $table->string('kind')->default('audio')->after('user_id'); // audio | video
            $table->unsignedTinyInteger('progress')->nullable()->after('status'); // 0-100
            $table->text('meta')->nullable()->after('progress'); // JSON: frame, fps, total_frames, duration
        });
    }

    public function down(): void
    {
        Schema::table('chapter_exports', function (Blueprint $table) {
            $table->dropColumn(['kind', 'progress', 'meta']);
        });
    }
};
