<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Vínculo do projeto com a pasta no Google Drive do usuário (backup da
// série; futuros Workspaces — docs/tasks/T10–T13). O id da pasta é criado
// pelo OAuth (ProjectDriveController); os arquivos em si são a T11.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('drive_folder_id')->nullable();
            $table->timestamp('drive_linked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['drive_folder_id', 'drive_linked_at']);
        });
    }
};
