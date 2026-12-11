<?php

declare(strict_types=1);

namespace App\Domain\Segments\Listeners;

use App\Domain\Segments\Support\SegmentSignals;
use App\Ingest\Events\EventIngested;

/**
 * Al llegar un evento de un contacto, anota los segmentos que dependen de ese
 * tipo de evento y encola el recálculo del contacto (único por contacto, con
 * espera): solo esos segmentos se reevalúan (R8 de la auditoría). Con el índice
 * en caché no se consulta la base (`SegmentSignals`).
 */
final class QueueSegmentEvaluation
{
    public function handle(EventIngested $event): void
    {
        SegmentSignals::contact($event->workspaceId, $event->contactId, $event->event);
    }
}
