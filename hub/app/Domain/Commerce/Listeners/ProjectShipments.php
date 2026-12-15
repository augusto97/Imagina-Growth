<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Listeners;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Shipping\RecordShipment;
use App\Domain\Commerce\Shipping\ShippingSettings;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Los envíos desde la tienda (0.49.0): `shipment.updated` (la guía de un plugin de seguimiento) y `order.status_changed`
 * cuando el estado del pedido dice algo del envío (`ShippingSettings`). Barato en la ingesta: los demás eventos salen en
 * la primera línea y un cambio de estado que no es de envío no consulta nada (salvo «Completado», que lee los ajustes).
 */
final class ProjectShipments
{
    public function __construct(private readonly RecordShipment $record, private readonly CurrentWorkspace $current) {}

    public function handle(EventIngested $event): void
    {
        if (($event->event !== 'shipment.updated' && $event->event !== 'order.status_changed') || $event->siteId === '') {
            return;
        }
        $props = is_array($event->envelope['properties'] ?? null) ? $event->envelope['properties'] : [];
        $at = self::time($event->envelope['occurred_at'] ?? null);
        if ($event->event === 'order.status_changed') {
            $to = (string) ($props['to'] ?? '');
            $bare = str_starts_with($to, 'wc-') ? substr($to, 3) : $to;
            if ($bare !== 'completed' && ! isset(ShippingSettings::STATUSES[$bare])) {
                return;
            }
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        $site = $workspace !== null ? Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->find($event->siteId) : null;
        if ($workspace === null || $site === null) {
            return;
        }
        $this->current->run($workspace, function () use ($event, $workspace, $site, $props, $at): void {
            if ($event->event === 'shipment.updated') {
                $this->record->fromStore($workspace, $site, $props, $event->contactId, $at);

                return;
            }
            $external = is_scalar($props['order_id'] ?? null) ? (string) $props['order_id'] : '';
            $order = $external === '' ? null : Order::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
                ->where('site_id', $site->id)->where('external_id', $external)->first();
            if ($order !== null) {
                $this->record->fromOrderStatus($workspace, $order, (string) ($props['to'] ?? ''), $at);
            }
        });
    }

    private static function time(mixed $value): CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : CarbonImmutable::now();
        } catch (\Throwable) {
            return CarbonImmutable::now();
        }
    }
}
