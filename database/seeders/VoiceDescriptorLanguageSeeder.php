<?php

namespace Database\Seeders;

use App\Models\VoiceDescriptor;
use Illuminate\Database\Seeder;

/**
 * Preenche as colunas es/fr/ch das descrições de voz existentes (mesmas
 * linhas do seed da migration 2026_09_07_100000) — idempotente.
 */
class VoiceDescriptorLanguageSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::TRANSLATIONS as $nameEn => [$es, $fr, $ch]) {
            VoiceDescriptor::where('name_en', $nameEn)->update([
                'name_es' => $es,
                'name_fr' => $fr,
                'name_ch' => $ch,
            ]);
        }
    }

    protected const TRANSLATIONS = [
        'male voice' => ['Masculina', 'Voix masculine', '男声'],
        'female voice' => ['Feminina', 'Voix féminine', '女声'],
        'deep voice' => ['Grave', 'Voix grave', '低沉的声音'],
        'high-pitched voice' => ['Aguda', 'Voix aiguë', '高亢的声音'],
        'young voice' => ['Jovem', 'Voix jeune', '年轻的声音'],
        'adult voice' => ['Adulta', 'Voix adulte', '成人的声音'],
        'elderly voice' => ['Idosa', 'Voix âgée', '苍老的声音'],
        'child voice' => ['Infantil', 'Voix d\'enfant', '童声'],
        'narrator' => ['Narrador', 'Narrateur', '旁白（男）'],
        'female narrator' => ['Narradora', 'Narratrice', '旁白（女）'],
        'warm' => ['Calorosa', 'Chaleureuse', '温暖'],
        'confident' => ['Confidente', 'Assurée', '自信'],
        'soft' => ['Suave', 'Douce', '轻柔'],
        'energetic' => ['Energética', 'Énergique', '充满活力'],
        'cheerful' => ['Alegre', 'Joyeuse', '开朗'],
        'serious' => ['Séria', 'Sérieuse', '严肃'],
        'dramatic' => ['Dramática', 'Dramatique', '戏剧化'],
        'calm' => ['Calma', 'Calme', '平静'],
        'sensual' => ['Sensual', 'Sensuelle', '性感'],
        'raspy' => ['Rouca', 'Éraillée', '沙哑'],
        'whispering' => ['Sussurrada', 'Murmurée', '耳语'],
        'robotic' => ['Robótica', 'Robotique', '机械感'],
        'epic' => ['Épica', 'Épique', '史诗'],
        'cinematic' => ['Cinematográfica', 'Cinématique', '电影感'],
        'studio-quality tone' => ['Tom de estúdio', 'Ton de qualité studio', '录音棚级音色'],
        'nasal' => ['Nasalizada', 'Nasillarde', '鼻音'],
        'radio announcer' => ['Rádio AM', 'Animateur radio', '电台播音员'],
        'movie trailer announcer' => ['Locutor de trailer', 'Voix de bande-annonce', '电影预告片配音'],
        'news anchor' => ['Âncora de notícias', 'Présentateur d\'information', '新闻主播'],
        'storyteller' => ['Contadora de histórias', 'Conteuse d\'histoires', '讲故事的人'],
        'tv host' => ['Apresentadora', 'Animatrice TV', '电视主持人'],
        'teacher' => ['Professora', 'Professeure', '教师'],
        'Brazilian accent' => ['Sotaque brasileiro', 'Accent brésilien', '巴西口音'],
        'European Portuguese accent' => ['Sotaque português', 'Accent portugais', '葡萄牙口音'],
        'American accent' => ['Sotaque americano', 'Accent américain', '美式口音'],
        'British accent' => ['Sotaque britânico', 'Accent britannique', '英式口音'],
        'fast-paced' => ['Fala rápida', 'Débit rapide', '语速快'],
        'slow-paced' => ['Fala lenta', 'Débit lent', '语速慢'],
        'documentary voice' => ['Voz de documentário', 'Voix de documentaire', '纪录片旁白'],
        'video game voice' => ['Voz de videogame', 'Voix de jeu vidéo', '电子游戏配音'],
        'anime voice' => ['Voz de anime', 'Voix d\'anime', '动漫配音'],
        'villain voice' => ['Voz de vilã', 'Voix de méchant', '反派配音'],
        'hero voice' => ['Voz de herói', 'Voix de héros', '英雄配音'],
    ];
}
