<?php

namespace Database\Seeders;

use App\Models\Emotion;
use Illuminate\Database\Seeder;

class EmotionSeeder extends Seeder
{
    /**
     * Emoções de referência da documentação do Fish Audio (S2) em todos os
     * idiomas da interface (br/en/es/fr/ch). O dropdown do autocomplete "["
     * exibe o nome no idioma corrente; a tag enviada à API continua em
     * inglês (emotion_en).
     */
    public function run(): void
    {
        $emotions = [
            // [br, en, es, fr, ch]
            ['Feliz', 'happy', 'Feliz', 'Heureux', '开心'],
            ['Triste', 'sad', 'Triste', 'Triste', '悲伤'],
            ['Com raiva', 'angry', 'Enojado', 'En colère', '生气'],
            ['Animado', 'excited', 'Entusiasmado', 'Enthousiaste', '兴奋'],
            ['Calmo', 'calm', 'Tranquilo', 'Calme', '平静'],
            ['Nervoso', 'nervous', 'Nervioso', 'Nerveux', '紧张'],
            ['Confiante', 'confident', 'Seguro', 'Confiant', '自信'],
            ['Surpreso', 'surprised', 'Sorprendido', 'Surpris', '惊讶'],
            ['Satisfeito', 'satisfied', 'Satisfecho', 'Satisfait', '满意'],
            ['Encantado', 'delighted', 'Encantado', 'Enchanté', '欣喜'],
            ['Assustado', 'scared', 'Asustado', 'Effrayé', '害怕'],
            ['Preocupado', 'worried', 'Preocupado', 'Inquiet', '担心'],
            ['Chateado', 'upset', 'Molesto', 'Contrarié', '心烦'],
            ['Frustrado', 'frustrated', 'Frustrado', 'Frustré', '沮丧'],
            ['Deprimido', 'depressed', 'Deprimido', 'Déprimé', '抑郁'],
            ['Empático', 'empathetic', 'Empático', 'Empathique', '共情'],
            ['Envergonhado', 'embarrassed', 'Avergonzado', 'Embarrassé', '尴尬'],
            ['Enojado', 'disgusted', 'Disgustado', 'Dégoûté', '厌恶'],
            ['Comovido', 'moved', 'Conmovido', 'Ému', '感动'],
            ['Orgulhoso', 'proud', 'Orgulloso', 'Fier', '自豪'],
            ['Relaxado', 'relaxed', 'Relajado', 'Détendu', '放松'],
            ['Grato', 'grateful', 'Agradecido', 'Reconnaissant', '感激'],
            ['Curioso', 'curious', 'Curioso', 'Curieux', '好奇'],
            ['Sarcástico', 'sarcastic', 'Sarcástico', 'Sarcastique', '讽刺'],
            ['Desdenhoso', 'disdainful', 'Desdeñoso', 'Méprisant', '轻蔑'],
            ['Infeliz', 'unhappy', 'Infeliz', 'Malheureux', '不开心'],
            ['Ansioso', 'anxious', 'Ansioso', 'Anxieux', '焦虑'],
            ['Histérico', 'hysterical', 'Histérico', 'Hystérique', '歇斯底里'],
            ['Indiferente', 'indifferent', 'Indiferente', 'Indifférent', '冷漠'],
            ['Incerto', 'uncertain', 'Incierto', 'Incertain', '不确定'],
            ['Cético', 'doubtful', 'Escéptico', 'Douteux', '怀疑'],
            ['Confuso', 'confused', 'Confundido', 'Confus', '困惑'],
            ['Decepcionado', 'disappointed', 'Decepcionado', 'Déçu', '失望'],
            ['Arrependido', 'regretful', 'Arrepentido', 'Regrettant', '后悔'],
            ['Culpado', 'guilty', 'Culpable', 'Culpable', '内疚'],
            ['Envergonhado (profundo)', 'ashamed', 'Avergonzado (profundo)', 'Honteux', '羞愧'],
            ['Com ciúmes', 'jealous', 'Celoso', 'Jaloux', '嫉妒'],
            ['Com inveja', 'envious', 'Envidioso', 'Envieux', '羡慕'],
            ['Esperançoso', 'hopeful', 'Esperanzado', 'Espérant', '充满希望'],
            ['Otimista', 'optimistic', 'Optimista', 'Optimiste', '乐观'],
            ['Pessimista', 'pessimistic', 'Pesimista', 'Pessimiste', '悲观'],
            ['Nostálgico', 'nostalgic', 'Nostálgico', 'Nostalgique', '怀旧'],
            ['Solitário', 'lonely', 'Solitario', 'Solitaire', '孤独'],
            ['Entediado', 'bored', 'Aburrido', 'Ennuyé', '无聊'],
            ['Contemptuoso', 'contemptuous', 'Despectivo', 'Méprisant', '蔑视'],
            ['Solidário', 'sympathetic', 'Compasivo', 'Compatissant', '同情'],
            ['Compassivo', 'compassionate', 'Compasivo', 'Compatissant', '慈悲'],
            ['Determinado', 'determined', 'Determinado', 'Déterminé', '坚定'],
            ['Resignado', 'resigned', 'Resignado', 'Résigné', '无奈'],
            ['Sussurrando', 'whispering', 'Susurrando', 'Murmurant', '低语'],
            ['Gritando', 'shouting', 'Gritando', 'Criant', '喊叫'],
            ['Berros', 'screaming', 'Chillidos', 'Hurlements', '尖叫'],
            ['Tom suave', 'soft tone', 'Tono suave', 'Ton doux', '柔和语气'],
            ['Com pressa', 'in a hurry tone', 'Con prisa', 'Ton pressé', '急促语气'],
            ['Ênfase', 'emphasis', 'Énfasis', 'Emphase', '强调'],
            ['Rindo', 'laughing', 'Riendo', 'Riant', '笑'],
            ['Risadinha', 'chuckling', 'Risita', 'Ricanant', '轻笑'],
            ['Chorando', 'sobbing', 'Sollozando', 'Sanglotant', '啜泣'],
            ['Choro alto', 'crying loudly', 'Llorando fuerte', 'Pleurant fort', '大哭'],
            ['Suspirando', 'sighing', 'Suspirando', 'Soupirant', '叹气'],
            ['Gemendo', 'groaning', 'Gimiendo', 'Gémissant', '呻吟'],
            ['Ofegante', 'panting', 'Jadeando', 'Haletant', '喘气'],
            ['Ofego', 'gasping', 'Jadeo', 'Halètement', '倒吸气'],
            ['Bocejando', 'yawning', 'Bostezando', 'Bâillant', '打哈欠'],
            ['Roncando', 'snoring', 'Roncando', 'Ronflant', '打鼾'],
            ['Pausa curta', 'break', 'Pausa corta', 'Pause courte', '短停顿'],
            ['Pausa longa', 'long-break', 'Pausa larga', 'Pause longue', '长停顿'],
        ];

        foreach ($emotions as [$br, $en, $es, $fr, $ch]) {
            Emotion::firstOrCreate(
                ['emotion_en' => $en],
                [
                    'emotion_br' => $br,
                    'emotion_es' => $es,
                    'emotion_fr' => $fr,
                    'emotion_ch' => $ch,
                ],
            );
        }
    }
}
