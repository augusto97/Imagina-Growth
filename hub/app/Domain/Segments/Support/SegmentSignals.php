<?php

declare(strict_types=1);

namespace App\Domain\Segments\Support;

use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * «A este contacto le pasó algo»: anota los segmentos que dependen de ese tipo de evento (`DependencyIndex`) y encola el
 * recálculo del contacto (único por contacto, con espera). Lo usan los eventos ingeridos (`QueueSegmentEvaluation`) y
 * los cambios de los chats que no son eventos (0.33.0, K5: llegó un mensaje, se clasificó, se etiquetó o se calificó el
 * chat), con el seudoevento `chat.changed`. Con el índice en caché no se consulta la base.
 */
final class SegmentSignals
{
    /** Seudoevento de los cambios de un chat (los grupos `type: chat`). */
    public const CHAT_CHANGED = 'chat.changed';

    public static function contact(string $workspaceId, ?string $contactId, string $event): void
    {
        if ($contactId === null || $contactId === '') {
            return;
        }
        $index = DependencyIndex::cached($workspaceId);
        if ($index === null) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                return;
            }
            $index = app(CurrentWorkspace::class)->run($workspace, fn () => DependencyIndex::load($workspace->id));
        }
        $segmentIds = DependencyIndex::relevantSegments($index, $event);
        if ($segmentIds === []) {
            return;
        }
        PendingSegmentEvaluation::add($workspaceId, $contactId, $segmentIds);
        EvaluateContactSegmentsJob::dispatch($workspaceId, $contactId, true)->delay(now()->addSeconds(EvaluateContactSegmentsJob::DELAY_SECONDS));
    }

    public static function chatChanged(string $workspaceId, ?string $contactId): void
    {
        self::contact($workspaceId, $contactId, self::CHAT_CHANGED);
    }
}
