<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Actions;

use App\Domain\Messaging\Comments\AnswerComment;
use App\Domain\Messaging\Comments\CommentAlerts;
use App\Domain\Messaging\Comments\Models\SocialComment;

/**
 * Los comentarios que la IA tomó y nunca terminó (0.81.0, el servidor se cortó a mitad): a los `MINUTES` pasan al equipo con
 * el motivo `unfinished`. No los vuelve a tomar la IA: su respuesta pudo haber salido en la red sin que quedara anotada.
 */
final class ReleaseStuckComments
{
    public const MINUTES = 10;

    /** @return int cuántos se soltaron */
    public function handle(int $limit = 500): int
    {
        $released = 0;
        $rows = SocialComment::withoutWorkspaceScope()->where('ai_status', AnswerComment::WORKING)->where('ai_at', '<=', now()->subMinutes(self::MINUTES))
            ->orderBy('ai_at')->limit($limit)->get(['id', 'workspace_id', 'status', 'replied_at']);
        foreach ($rows as $row) {
            // Quien ya lo respondió a mano no tiene nada que revisar.
            $waits = $row->status === SocialComment::OPEN && $row->replied_at === null;
            // `ai_at` es de ahora: así entra en el aviso de los que esperan al equipo.
            $done = SocialComment::withoutWorkspaceScope()->whereKey($row->id)->where('ai_status', AnswerComment::WORKING)
                ->update(['ai_status' => $waits ? 'team' : 'skipped', 'ai_reason' => 'unfinished', 'ai_at' => now(), 'updated_at' => now()]);
            $released += $done;
            if ($done > 0 && $waits) {
                CommentAlerts::queue($row->workspace_id);
            }
        }

        return $released;
    }
}
