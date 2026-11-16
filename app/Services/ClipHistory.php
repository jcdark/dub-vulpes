<?php

namespace App\Services;

use App\Models\TrackClip;
use App\Models\TrackClipHistory;

/**
 * Arquiva o estado atual de um clip de áudio no histórico (dedupe por
 * media_path) antes de substituí-lo por uma nova geração.
 */
class ClipHistory
{
    public static function archive(TrackClip $clip): void
    {
        if ($clip->media_path === null) {
            return;
        }

        $exists = TrackClipHistory::where('track_clip_id', $clip->id)
            ->where('media_path', $clip->media_path)
            ->exists();

        if ($exists) {
            return;
        }

        TrackClipHistory::create([
            'track_clip_id' => $clip->id,
            'content' => $clip->content,
            'media_path' => $clip->media_path,
            'voice_id' => $clip->voice_id,
            // Clips IMPORTADOS (dados migrados) não têm timestamps — o
            // generated_at é obrigatório no histórico: entra com a data
            // corrente, que é a data em que o material está na base local
            'generated_at' => $clip->updated_at ?? $clip->created_at ?? now(),
        ]);
    }
}
