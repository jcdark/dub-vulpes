<?php

namespace App\Http\Controllers;

use App\Models\VoiceDescriptor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Catálogo de descrições de voz do autocomplete "Descreva como você quer a
 * voz" (Criar Voz): lista pelo nome no idioma da interface, insere o nome
 * em inglês no texto. Mesmo padrão da tela de Emoções (cadastro/remoção).
 */
class VoiceDescriptorController extends Controller
{
    public function index()
    {
        return Inertia::render('VoiceDescriptors/Index', [
            'descriptors' => VoiceDescriptor::orderBy('name_pt')
                ->get(['id', 'name_pt', 'name_en', 'name_es', 'name_fr', 'name_ch']),
        ]);
    }

    /** Lista para o dropdown do painel de criação de voz (JSON). */
    public function options()
    {
        return response()->json([
            'descriptors' => VoiceDescriptor::orderBy('name_pt')
                ->get(['id', 'name_pt', 'name_en', 'name_es', 'name_fr', 'name_ch']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name_pt' => ['required', 'string', 'max:100'],
            'name_en' => ['required', 'string', 'max:100', Rule::unique('voice_descriptors', 'name_en')],
            'name_es' => ['nullable', 'string', 'max:100'],
            'name_fr' => ['nullable', 'string', 'max:100'],
            'name_ch' => ['nullable', 'string', 'max:100'],
        ]);

        VoiceDescriptor::create($this->descriptorPayload($validated));

        return back()->with('status', 'Descrição de voz cadastrada com sucesso.');
    }

    public function destroy(VoiceDescriptor $voiceDescriptor)
    {
        $voiceDescriptor->delete();

        return back()->with('status', 'Descrição de voz removida.');
    }

    /** Campos de idioma vazios entram como string vazia (colunas com default ''). */
    private function descriptorPayload(array $validated): array
    {
        return [
            'name_pt' => $validated['name_pt'],
            'name_en' => $validated['name_en'],
            'name_es' => $validated['name_es'] ?? '',
            'name_fr' => $validated['name_fr'] ?? '',
            'name_ch' => $validated['name_ch'] ?? '',
        ];
    }
}
