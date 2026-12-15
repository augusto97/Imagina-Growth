<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Http;

use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Commerce\Shipping\ShipmentStatus;
use App\Domain\Commerce\Shipping\ShippingSettings;
use App\Domain\Flows\Models\Flow;
use App\Domain\Recommendations\Queries\OnsiteCommerceStats;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Envíos (0.49.0): los ajustes (`settings.shipping`) y las cifras de 30 días. Ver: `ws.viewWorkspace`; cambiar:
 * `ws.manageWorkspace`.
 */
final class ShippingController
{
    public const STATS_DAYS = 30;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET shipping */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');

        return response()->json(['data' => $this->data()]);
    }

    /** PUT shipping/settings {completed_means} */
    public function save(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['completed_means' => ['required', 'string', 'in:'.implode(',', ShippingSettings::COMPLETED_MEANS)]]);
        $ws = $this->current->get();
        $value = ShippingSettings::normalize($data);
        $settings = (array) ($ws->settings ?? []);
        $settings['shipping'] = $value;
        $ws->forceFill(['settings' => $settings])->save();
        $audit->handle('shipping.settings_saved', $ws, $value, $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $this->data()]);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $ws = $this->current->get();
        $flow = Flow::query()->where('template_key', 'shipment_updates')->whereIn('status', ['active', 'draft', 'paused'])
            ->orderByRaw("FIELD(status, 'active', 'paused', 'draft')")->first(['id', 'status']);

        return [
            'settings' => ShippingSettings::of($ws),
            'options' => ['completed_means' => ShippingSettings::COMPLETED_MEANS],
            'stats' => self::stats(),
            'flow' => $flow === null ? null : ['id' => $flow->publicId(), 'status' => $flow->status],
            'plugin' => OnsiteCommerceStats::plugin(PluginRelease::SHIPMENTS),
        ];
    }

    /** @return array{days: int, total: int, by_status: array<string, int>, notified: int, unmatched: int, by_source: array<string, int>} */
    private static function stats(): array
    {
        $since = now()->subDays(self::STATS_DAYS);
        $rows = OrderShipment::query()->where('updated_at', '>=', $since)
            ->selectRaw('status, source, (order_id IS NULL) AS unmatched, (notified IS NOT NULL AND JSON_LENGTH(notified) > 0) AS was_notified, COUNT(*) AS n')
            ->groupBy('status', 'source', 'unmatched', 'was_notified')->toBase()->get();
        $byStatus = array_fill_keys(ShipmentStatus::STATUSES, 0);
        $bySource = ['store' => 0, 'status' => 0];
        $total = $notified = $unmatched = 0;
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $total += $n;
            $status = (string) $row->status;
            if (isset($byStatus[$status])) {
                $byStatus[$status] += $n;
            }
            $source = (string) $row->source;
            if (isset($bySource[$source])) {
                $bySource[$source] += $n;
            }
            $notified += (int) $row->was_notified === 1 ? $n : 0;
            $unmatched += (int) $row->unmatched === 1 ? $n : 0;
        }

        return ['days' => self::STATS_DAYS, 'total' => $total, 'by_status' => $byStatus, 'notified' => $notified, 'unmatched' => $unmatched, 'by_source' => $bySource];
    }
}
