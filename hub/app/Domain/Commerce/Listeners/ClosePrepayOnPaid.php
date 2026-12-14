<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Listeners;

use App\Domain\Commerce\Actions\RunOrderAction;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Un pedido con el enlace del pago anticipado abierto se pagó (0.48.0): la acción queda `paid` y el chat lo dice. Barato
 * en la ingesta: una consulta por `order.paid` y nada más si no hay un pago anticipado abierto en ese espacio de trabajo.
 */
final class ClosePrepayOnPaid
{
    public function __construct(private readonly RunOrderAction $run, private readonly CurrentWorkspace $current) {}

    public function handle(EventIngested $event): void
    {
        if ($event->event !== 'order.paid' || $event->siteId === '') {
            return;
        }
        $external = $event->envelope['properties']['order']['order_id'] ?? null;
        if (! is_scalar($external) || (string) $external === '') {
            return;
        }
        $open = OrderAction::withoutWorkspaceScope()->where('workspace_id', $event->workspaceId)
            ->where('kind', 'prepay')->where('status', 'link_sent')->pluck('order_id');
        if ($open->isEmpty()) {
            return;
        }
        $order = Order::withoutWorkspaceScope()->where('workspace_id', $event->workspaceId)->where('site_id', $event->siteId)
            ->where('external_id', (string) $external)->whereIn('id', $open)->first();
        $workspace = $order !== null ? Workspace::query()->find($event->workspaceId) : null;
        if ($order !== null && $workspace !== null) {
            $this->current->run($workspace, fn () => $this->run->paid($order));
        }
    }
}
