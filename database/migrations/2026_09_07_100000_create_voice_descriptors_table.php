<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Descrições de voz pré-cadastradas para o autocomplete do campo
     * "Descreva como você quer a voz" (Criar Voz): lista pelo nome no
     * idioma da interface, insere o nome em inglês.
     */
    public function up(): void
    {
        Schema::create('voice_descriptors', function (Blueprint $table) {
            $table->id();
            $table->string('name_pt');
            $table->string('name_en')->unique();
            $table->timestamps();
        });

        if (DB::table('voice_descriptors')->count() === 0) {
            DB::table('voice_descriptors')->insert(
                collect(self::SEED)->map(fn (array $row) => [
                    'name_pt' => $row[0],
                    'name_en' => $row[1],
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all()
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_descriptors');
    }

    protected const SEED = [
        ['Masculina', 'male voice'],
        ['Feminina', 'female voice'],
        ['Grave', 'deep voice'],
        ['Aguda', 'high-pitched voice'],
        ['Jovem', 'young voice'],
        ['Adulta', 'adult voice'],
        ['Idosa', 'elderly voice'],
        ['Infantil', 'child voice'],
        ['Narrador', 'narrator'],
        ['Narradora', 'female narrator'],
        ['Calorosa', 'warm'],
        ['Confidente', 'confident'],
        ['Suave', 'soft'],
        ['Energética', 'energetic'],
        ['Alegre', 'cheerful'],
        ['Séria', 'serious'],
        ['Dramática', 'dramatic'],
        ['Calma', 'calm'],
        ['Sensual', 'sensual'],
        ['Rouca', 'raspy'],
        ['Sussurrada', 'whispering'],
        ['Robótica', 'robotic'],
        ['Épica', 'epic'],
        ['Cinematográfica', 'cinematic'],
        ['Tom de estúdio', 'studio-quality tone'],
        ['Nasalizada', 'nasal'],
        ['Rádio AM', 'radio announcer'],
        ['Locutor de trailer', 'movie trailer announcer'],
        ['Âncora de notícias', 'news anchor'],
        ['Contadora de histórias', 'storyteller'],
        ['Apresentadora', 'tv host'],
        ['Professora', 'teacher'],
        ['Sotaque brasileiro', 'Brazilian accent'],
        ['Sotaque português', 'European Portuguese accent'],
        ['Sotaque americano', 'American accent'],
        ['Sotaque britânico', 'British accent'],
        ['Fala rápida', 'fast-paced'],
        ['Fala lenta', 'slow-paced'],
        ['Voz de documentário', 'documentary voice'],
        ['Voz de videogame', 'video game voice'],
        ['Voz de anime', 'anime voice'],
        ['Voz de vilã', 'villain voice'],
        ['Voz de herói', 'hero voice'],
    ];
};
