<?php

namespace App\Http\Controllers;

use App\Models\Emotion;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class EmotionController extends Controller
{
    public function index()
    {
        return Inertia::render('Emotions/Index', [
            'emotions' => Emotion::orderBy('emotion_br')
                ->get(['id', 'emotion_br', 'emotion_en', 'emotion_es', 'emotion_fr', 'emotion_ch']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'emotion_br' => ['required', 'string', 'max:100'],
            'emotion_en' => ['required', 'string', 'max:100', Rule::unique('emotions', 'emotion_en')],
            'emotion_es' => ['nullable', 'string', 'max:100'],
            'emotion_fr' => ['nullable', 'string', 'max:100'],
            'emotion_ch' => ['nullable', 'string', 'max:100'],
        ]);

        Emotion::create($this->emotionPayload($validated));

        return back()->with('status', 'Emoção cadastrada com sucesso.');
    }

    public function destroy(Emotion $emotion)
    {
        $emotion->delete();

        return back()->with('status', 'Emoção removida.');
    }

    /** Campos de idioma vazios entram como string vazia (colunas com default ''). */
    private function emotionPayload(array $validated): array
    {
        return [
            'emotion_br' => $validated['emotion_br'],
            'emotion_en' => $validated['emotion_en'],
            'emotion_es' => $validated['emotion_es'] ?? '',
            'emotion_fr' => $validated['emotion_fr'] ?? '',
            'emotion_ch' => $validated['emotion_ch'] ?? '',
        ];
    }
}
