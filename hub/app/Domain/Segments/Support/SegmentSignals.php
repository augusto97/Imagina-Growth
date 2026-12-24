<?php

declare(strict_types=1);

namespace App\Domain\Segments\Support;

use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Jobs\RecomputeSegmentJob;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * «A este contacto le pasó algo»: anota los segmentos que dependen de ese tipo de evento (`DependencyIndex`) y encola el
 * recálculo del contacto (único por contacto, con espera). Lo usan los eventos ingeridos (`QueueSegmentEvaluation`) y
 * los cambios de los chats que no son eventos (0.32.0, K5: llegó un mensaje, se clasificó, se etiquetó o se calificó el
 * chat), con el seudoevento `chat.changed`. Con el índice en caché no se consulta la base.
 */
final class SegmentSignals
{
    /** Seudoevento de los cambios de un chat (los grupos `type: chat`). */
    public const CHAT_CHANGED = 'chat.changed';

    /** Seudoevento de los datos y etiquetas que cambia el equipo, un flujo o una conexión (0.78.0): no son eventos del sitio. */
    public const PROFILE_CHANGED = 'profile.changed';

    /** Dos perfiles que se unieron o se separaron (0.78.0): cambian sus compras, chats, leads y datos a la vez. */
    public const PROFILE_MERGED = 'profile.merged';

    /** Seudoevento de los paquetes de sesiones (0.83.0): el equipo ajustó, devolvió o le cambió la fecha a uno, o volvió una sesión. */
    public const PACKAGE_CHANGED = 'package.changed';

    /** Seudoevento de un caso que pasó a otra persona (0.94.0): el visitante del chat de la web comprobó quién es. Lo demás de un caso sí es un evento. */
    public const CASE_MOVED = 'case.moved';

    private const ONE_BY_ONE = 100;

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

    public static function profileChanged(string $workspaceId, ?string $contactId): void
    {
        self::contact($workspaceId, $contactId, self::PROFILE_CHANGED);
    }

    public static function packageChanged(string $workspaceId, ?string $contactId): void
    {
        self::contact($workspaceId, $contactId, self::PACKAGE_CHANGED);
    }

    public static function profileMerged(string $workspaceId, ?string $contactId): void
    {
        self::contact($workspaceId, $contactId, self::PROFILE_MERGED);
    }

    /**
     * Muchas personas a la vez (etiquetar en lote, 0.78.0): hasta `ONE_BY_ONE` se revisa cada una; con más, se calculan
     * completos los grupos que miran esos datos.
     *
     * @param  list<string>  $contactIds
     */
    public static function profilesChanged(string $workspaceId, array $contactIds): void
    {
        if (count($contactIds) <= self::ONE_BY_ONE) {
            foreach ($contactIds as $id) {
                self::profileChanged($workspaceId, $id);
            }

            return;
        }
        foreach (DependencyIndex::relevantSegments(DependencyIndex::load($workspaceId), self::PROFILE_CHANGED) as $segmentId) {
            RecomputeSegmentJob::dispatch($workspaceId, $segmentId)->afterCommit();
        }
    }
}
