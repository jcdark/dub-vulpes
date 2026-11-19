<?php

namespace App\Services;

use App\Support\EnginePaths;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Medidor de semelhança de vozes do Voice Lab (Modificação de Voz): compara
 * o áudio ORIGINAL com cada versão gerada via embeddings de falante
 * (ECAPA-TDNN do speechbrain, cosseno 0–1) na CPU. O número é um PROXY
 * perceptual — serve para o usuário calibrar os knobs de similaridade e
 * distanciar a voz derivada do timbre original (vozes "sem direitos
 * autorais" para dublagem).
 *
 * Roda com o python da venv do seed-vc (que já tem torch + librosa) por um
 * CLI dedicado (resources/python/voice_similarity.py), no padrão do
 * voice_analyzer. Falha NUNCA lança: devolve null e registra no log —
 * a geração é entregue mesmo sem a métrica.
 */
class VoiceSimilarity
{
    public function compare(string $audioA, string $audioB): ?float
    {
        $home = EnginePaths::seedVcHome();
        $python = EnginePaths::venvPython($home);
        $script = resource_path('python'.DIRECTORY_SEPARATOR.'voice_similarity.py');

        if (! is_file($python) || ! is_file($script)) {
            return null;
        }

        @mkdir(storage_path('app/tmp'), 0777, true);
        $out = storage_path('app/tmp/similarity-'.uniqid('', true).'.json');

        try {
            $process = new Process(
                [
                    $python,
                    $script,
                    '--a', $audioA,
                    '--b', $audioB,
                    '--out', basename($out),
                ],
                storage_path('app/tmp'),
                [
                    // Sem isso o console Windows usa cp1252 (mesma guarda do
                    // voice_analyzer)
                    'PYTHONIOENCODING' => 'utf-8',
                    // Cache do checkpoint ECAPA (~85 MB baixado do HF)
                    'FISHDUB_SPEECHBRAIN_HOME' => storage_path('app/speechbrain'),
                ],
            );
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($out)) {
                Log::warning('VoiceSimilarity: medição falhou — '
                    .mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 500));

                return null;
            }

            $payload = json_decode((string) file_get_contents($out), true) ?: [];
            $similarity = isset($payload['similarity']) ? (float) $payload['similarity'] : null;

            if ($similarity === null || $similarity < 0 || $similarity > 1) {
                Log::warning('VoiceSimilarity: saída inválida do CLI.');

                return null;
            }

            return $similarity;
        } catch (\Throwable $e) {
            Log::warning('VoiceSimilarity: '.$e->getMessage());

            return null;
        } finally {
            @unlink($out);
        }
    }
}
