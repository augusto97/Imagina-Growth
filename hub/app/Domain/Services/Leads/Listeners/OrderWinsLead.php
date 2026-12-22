<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Listeners;

use App\Domain\Services\Leads\Jobs\WinLeadFromOrder;
use App\Domain\Services\Leads\Support\HandWonLead;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Un pedido pagado en vivo cierra el lead abierto de esa persona (0.41.0, modulos.md M18): con `order.paid`,
 * `order.completed` o `order.status_changed` del servidor de una persona conocida, y solo si el espacio de trabajo tiene
 * leads abiertos o ganados a mano hace poco (0.76.0), encola `WinLeadFromOrder` después del commit de la ingesta (el
 * pedido ya está proyectado). La importación histórica no publica EventIngested: los pedidos de antes no cierran leads.
 */
final class OrderWinsLead
{
    public const EVENTS = ['order.paid', 'order.completed', 'order.status_changed'];

    public function handle(EventIngested $event): void
    {
        if ($event->contactId === null || $event->siteId === '' || ! in_array($event->event, self::EVENTS, true)
            || ($event->envelope['source']['type'] ?? null) !== 'server') {
            return;
        }
        $props = is_array($event->envelope['properties'] ?? null) ? $event->envelope['properties'] : [];
        $order = is_array($props['order'] ?? null) ? $props['order'] : [];
        $externalId = $order['order_id'] ?? $props['order_id'] ?? null;
        if (! is_scalar($externalId) || (string) $externalId === '') {
            return;
        }
        $ws = $event->workspaceId;
        $any = Cache::remember(RedisKey::for($ws, 'leads:any'), 300,
            fn () => DB::table('leads')->where('workspace_id', $ws)->whereNull('won_at')->whereNull('lost_at')->exists());
        if (! $any && ! $this->anyHandWon($ws)) {
            return;
        }
        WinLeadFromOrder::dispatch($ws, $event->siteId, (string) $externalId)->afterCommit();
    }

    private function anyHandWon(string $ws): bool
    {
        return (bool) Cache::remember(RedisKey::for($ws, 'leads:handwon'), 300, function () use ($ws): bool {
            $workspace = Workspace::query()->find($ws);

            return $workspace !== null && app(CurrentWorkspace::class)->run($workspace, fn (): bool => HandWonLead::any());
        });
    }
}
