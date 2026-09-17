<?php

namespace Database\Seeders;

use App\Models\Emotion;
use Illuminate\Database\Seeder;

/**
 * Preenche as colunas es/fr/ch das emoções existentes — cobre instalações
 * antigas cujo seed rodou antes das novas colunas. Idempotente.
 */
class EmotionLanguageSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::TRANSLATIONS as $emotionEn => [$es, $fr, $ch]) {
            Emotion::where('emotion_en', $emotionEn)->update([
                'emotion_es' => $es,
                'emotion_fr' => $fr,
                'emotion_ch' => $ch,
            ]);
        }
    }

    protected const TRANSLATIONS = [
        'happy' => ['Feliz', 'Heureux', '开心'],
        'sad' => ['Triste', 'Triste', '悲伤'],
        'angry' => ['Enojado', 'En colère', '生气'],
        'excited' => ['Entusiasmado', 'Enthousiaste', '兴奋'],
        'calm' => ['Tranquilo', 'Calme', '平静'],
        'nervous' => ['Nervioso', 'Nerveux', '紧张'],
        'confident' => ['Seguro', 'Confiant', '自信'],
        'surprised' => ['Sorprendido', 'Surpris', '惊讶'],
        'satisfied' => ['Satisfecho', 'Satisfait', '满意'],
        'delighted' => ['Encantado', 'Enchanté', '欣喜'],
        'scared' => ['Asustado', 'Effrayé', '害怕'],
        'worried' => ['Preocupado', 'Inquiet', '担心'],
        'upset' => ['Molesto', 'Contrarié', '心烦'],
        'frustrated' => ['Frustrado', 'Frustré', '沮丧'],
        'depressed' => ['Deprimido', 'Déprimé', '抑郁'],
        'empathetic' => ['Empático', 'Empathique', '共情'],
        'embarrassed' => ['Avergonzado', 'Embarrassé', '尴尬'],
        'disgusted' => ['Disgustado', 'Dégoûté', '厌恶'],
        'moved' => ['Conmovido', 'Ému', '感动'],
        'proud' => ['Orgulloso', 'Fier', '自豪'],
        'relaxed' => ['Relajado', 'Détendu', '放松'],
        'grateful' => ['Agradecido', 'Reconnaissant', '感激'],
        'curious' => ['Curioso', 'Curieux', '好奇'],
        'sarcastic' => ['Sarcástico', 'Sarcastique', '讽刺'],
        'disdainful' => ['Desdeñoso', 'Méprisant', '轻蔑'],
        'unhappy' => ['Infeliz', 'Malheureux', '不开心'],
        'anxious' => ['Ansioso', 'Anxieux', '焦虑'],
        'hysterical' => ['Histérico', 'Hystérique', '歇斯底里'],
        'indifferent' => ['Indiferente', 'Indifférent', '冷漠'],
        'uncertain' => ['Incierto', 'Incertain', '不确定'],
        'doubtful' => ['Escéptico', 'Douteux', '怀疑'],
        'confused' => ['Confundido', 'Confus', '困惑'],
        'disappointed' => ['Decepcionado', 'Déçu', '失望'],
        'regretful' => ['Arrepentido', 'Regrettant', '后悔'],
        'guilty' => ['Culpable', 'Culpable', '内疚'],
        'ashamed' => ['Avergonzado (profundo)', 'Honteux', '羞愧'],
        'jealous' => ['Celoso', 'Jaloux', '嫉妒'],
        'envious' => ['Envidioso', 'Envieux', '羡慕'],
        'hopeful' => ['Esperanzado', 'Espérant', '充满希望'],
        'optimistic' => ['Optimista', 'Optimiste', '乐观'],
        'pessimistic' => ['Pesimista', 'Pessimiste', '悲观'],
        'nostalgic' => ['Nostálgico', 'Nostalgique', '怀旧'],
        'lonely' => ['Solitario', 'Solitaire', '孤独'],
        'bored' => ['Aburrido', 'Ennuyé', '无聊'],
        'contemptuous' => ['Despectivo', 'Méprisant', '蔑视'],
        'sympathetic' => ['Compasivo', 'Compatissant', '同情'],
        'compassionate' => ['Compasivo', 'Compatissant', '慈悲'],
        'determined' => ['Determinado', 'Déterminé', '坚定'],
        'resigned' => ['Resignado', 'Résigné', '无奈'],
        'whispering' => ['Susurrando', 'Murmurant', '低语'],
        'shouting' => ['Gritando', 'Criant', '喊叫'],
        'screaming' => ['Chillidos', 'Hurlements', '尖叫'],
        'soft tone' => ['Tono suave', 'Ton doux', '柔和语气'],
        'in a hurry tone' => ['Con prisa', 'Ton pressé', '急促语气'],
        'emphasis' => ['Énfasis', 'Emphase', '强调'],
        'laughing' => ['Riendo', 'Riant', '笑'],
        'chuckling' => ['Risita', 'Ricanant', '轻笑'],
        'sobbing' => ['Sollozando', 'Sanglotant', '啜泣'],
        'crying loudly' => ['Llorando fuerte', 'Pleurant fort', '大哭'],
        'sighing' => ['Suspirando', 'Soupirant', '叹气'],
        'groaning' => ['Gimiendo', 'Gémissant', '呻吟'],
        'panting' => ['Jadeando', 'Haletant', '喘气'],
        'gasping' => ['Jadeo', 'Halètement', '倒吸气'],
        'yawning' => ['Bostezando', 'Bâillant', '打哈欠'],
        'snoring' => ['Roncando', 'Ronflant', '打鼾'],
        'break' => ['Pausa corta', 'Pause courte', '短停顿'],
        'long-break' => ['Pausa larga', 'Pause longue', '长停顿'],
    ];
}
