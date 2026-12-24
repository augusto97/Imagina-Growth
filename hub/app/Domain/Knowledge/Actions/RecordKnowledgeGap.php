<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Support\KnowledgeText;
use Illuminate\Support\Facades\DB;

/**
 * «Preguntas sin responder»: el agente buscó en la biblioteca y no encontró. Se guarda la pregunta del cliente sin
 * correos ni teléfonos (`PiiScrubber`), cifrada y recortada; la misma pregunta (igual después de normalizar) suma
 * `times` y actualiza la fecha. Una que el dueño descartó o ya respondió no vuelve a abrirse: solo cuenta.
 */
final class RecordKnowledgeGap
{
    private const MAX_CHARS = 300;

    public function handle(string $workspaceId, string $question): ?KnowledgeGap
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) PiiScrubber::scrub($question)));
        $clean = mb_substr($clean, 0, self::MAX_CHARS);
        $terms = KnowledgeText::terms($clean);
        if ($terms === []) {
            return null;
        }
        $hash = self::hash($clean);

        return DB::transaction(function () use ($workspaceId, $clean, $hash) {
            $gap = KnowledgeGap::query()->where('workspace_id', $workspaceId)->where('question_hash', $hash)->lockForUpdate()->first();
            if ($gap !== null) {
                $gap->forceFill(['times' => $gap->times + 1, 'last_asked_at' => now()])->save();

                return $gap;
            }

            return KnowledgeGap::query()->create([
                'workspace_id' => $workspaceId, 'question' => $clean, 'question_hash' => $hash, 'times' => 1, 'last_asked_at' => now(), 'status' => 'open',
            ]);
        });
    }

    /** La huella de una pregunta ya sin correos ni teléfonos. */
    public static function hash(string $question): string
    {
        return sha1(KnowledgeText::normalize($question));
    }
}
