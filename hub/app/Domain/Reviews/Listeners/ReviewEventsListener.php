<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Listeners;

use App\Domain\Reviews\Actions\ProjectStoreReview;
use App\Domain\Reviews\Jobs\ScheduleOrderFollowUps;
use App\Domain\Sites\Models\Site;
use App\Domain\Surveys\Jobs\ScheduleServiceSurveys;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Escucha la ingesta en vivo (M15):
 * - `order.completed` y `order.paid` → programa la solicitud de reseña y las
 *   encuestas NPS y CSAT del pedido (job en la cola `default`).
 * - `appointment.completed` y `lead.won` → programa las encuestas de un negocio de servicios (0.78.0). Una cita vieja que se marca tarde no
 *   pregunta nada, salvo que lo pidan (0.94.0, `startsFlows`).
 * - `review.submitted` y `review.updated` (la tienda la cambió o la retiró, 0.78.0)
 *   → proyecta la reseña nativa de WooCommerce en `reviews`.
 *
 * La importación histórica no publica EventIngested (hub/CLAUDE.md §5): las
 * reseñas importadas las guarda IngestProcessor y los pedidos viejos no generan
 * solicitudes.
 */
final class ReviewEventsListener
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ProjectStoreReview $projector) {}

    public function handle(EventIngested $event): void
    {
        if ($event->event === 'order.completed' || $event->event === 'order.paid') {
            $orderId = $event->envelope['properties']['order']['order_id'] ?? $event->envelope['properties']['order_id'] ?? null;
            if (is_scalar($orderId) && (string) $orderId !== '' && $event->siteId !== '') {
                ScheduleOrderFollowUps::dispatch($event->workspaceId, $event->siteId, (string) $orderId, $event->event === 'order.paid' ? 'paid' : 'completed')->afterCommit();
            }

            return;
        }
        if ($event->event === 'appointment.completed' || $event->event === 'lead.won') {
            if (! $event->startsFlows) {
                return;
            }
            $subject = $event->envelope['properties'][$event->event === 'lead.won' ? 'lead_id' : 'appointment_id'] ?? null;
            if (is_string($subject) && $subject !== '') {
                ScheduleServiceSurveys::dispatch($event->workspaceId, $event->event === 'lead.won' ? 'lead_won' : 'appointment', $subject)->afterCommit();
            }

            return;
        }
        if (! in_array($event->event, ['review.submitted', 'review.updated'], true)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        // El sitio se busca ya dentro del espacio de trabajo (0.78.0): la ingesta publica el evento fuera de él, y sin eso
        // ninguna reseña de la tienda entraba en vivo.
        $this->current->run($workspace, function () use ($event): void {
            $site = Site::query()->find($event->siteId);
            if ($site !== null) {
                $this->projector->handle($site, $event->envelope, $event->contactId);
            }
        });
    }
}
