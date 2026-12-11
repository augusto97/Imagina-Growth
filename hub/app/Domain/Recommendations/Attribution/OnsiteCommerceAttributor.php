<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Attribution;

use App\Analytics\Ch;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Contracts\RecommendationService;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Recommendations\Models\OnsiteBanner;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Paso 5 de AttributeOrder (0.30.0, revisión de módulos W5; hub/CLAUDE.md §9): la recomendación o el banner de la tienda
 * que la persona tocó antes de comprar, dentro de la ventana de atribución por clic (`MoneyGenerated::clickDays`, la misma
 * de los mensajes).
 *
 * - **Recomendación:** el último `recommendation.clicked` de un producto que está en el pedido → `attributed_reco_kind`
 *   (el tipo: `trending`, `bought_together`…).
 * - **Banner:** el último `banner.clicked` → `attributed_banner_id` (un banner lleva a cualquier compra).
 *
 * La persona se busca como en el paso 1: por el contacto del pedido, sus `anonymous_id` confirmados en MariaDB, el del
 * evento del pedido y los de `identity_map`. Se guardan los dos y MoneyGenerated decide: cuenta solo si ningún módulo
 * anterior (mensajes, widgets, carritos recuperados…) explica el pedido, así nada se cuenta dos veces.
 */
final class OnsiteCommerceAttributor
{
    /** @param  array{anonymous_id?: string|null}  $hints */
    public function attribute(Workspace $workspace, Order $order, array $hints = []): void
    {
        $found = $this->latestClicks($workspace, $order, $hints);
        $order->forceFill([
            'attributed_reco_kind' => $found['reco'],
            'attributed_banner_id' => $found['banner'],
        ])->save();
    }

    /**
     * @param  array{anonymous_id?: string|null}  $hints
     * @return array{reco: string|null, banner: string|null}
     */
    private function latestClicks(Workspace $workspace, Order $order, array $hints): array
    {
        $none = ['reco' => null, 'banner' => null];
        $anon = self::anonymousIds($order->contact_id, $hints['anonymous_id'] ?? null);
        if ($order->contact_id === null && $anon === []) {
            return $none;
        }
        $products = DB::table('order_items')->where('workspace_id', $workspace->id)->where('order_id', $order->id)
            ->pluck('external_product_id')->map(fn ($v) => (string) $v)->filter(fn (string $v) => $v !== '')->unique()->values()->all();
        $at = CarbonImmutable::instance($order->created_at ?? now())->endOfSecond();
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT event, argMax(if(event = 'banner.clicked', toString(properties.banner_id), toString(properties.kind)), occurred_at) AS ref
                 FROM events
                 WHERE workspace_id = {workspace_id:UInt32}
                   AND event IN ('recommendation.clicked', 'banner.clicked')
                   AND occurred_at >= {from:DateTime64(3)} AND occurred_at <= {to:DateTime64(3)}
                   AND (event = 'banner.clicked' OR product_id IN {products:Array(String)})
                   AND (
                        (contact_id != '' AND contact_id = {contact:String})
                        OR anonymous_id IN {anon:Array(String)}
                        OR anonymous_id IN (SELECT anonymous_id FROM identity_map WHERE workspace_id = {workspace_id:UInt32} AND contact_id = {contact:String})
                   )
                 GROUP BY event",
                [
                    'from' => $at->subDays(MoneyGenerated::clickDays($workspace))->utc()->format('Y-m-d H:i:s.v'),
                    'to' => $at->utc()->format('Y-m-d H:i:s.v'),
                    'products' => self::chArray($products),
                    'contact' => $order->contact_id ?? '-',
                    'anon' => self::chArray($anon),
                ],
            );
        } catch (Throwable $e) {
            report($e);

            return $none;
        }
        $out = $none;
        foreach ($rows as $row) {
            $ref = (string) ($row['ref'] ?? '');
            if ($row['event'] === 'recommendation.clicked' && in_array($ref, RecommendationService::KINDS, true)) {
                $out['reco'] = $ref;
            }
            if ($row['event'] === 'banner.clicked' && str_starts_with($ref, OnsiteBanner::ID_PREFIX.'_')) {
                $id = substr($ref, strlen(OnsiteBanner::ID_PREFIX) + 1);
                // Solo un banner de este espacio de trabajo (el evento llega del navegador).
                $out['banner'] = OnsiteBanner::query()->whereKey($id)->exists() ? $id : null;
            }
        }

        return $out;
    }

    /**
     * Los `anonymous_id` del contacto ya confirmados en MariaDB más el del evento del pedido (como OrderAttributor).
     *
     * @return list<string>
     */
    private static function anonymousIds(?string $contactId, mixed $hint): array
    {
        $ids = $contactId === null ? [] : ContactIdentity::query()->where('contact_id', $contactId)->where('type', 'anonymous_id')
            ->limit(200)->pluck('value')->map(fn ($v) => (string) $v)->all();
        if (is_string($hint) && $hint !== '') {
            $ids[] = $hint;
        }

        return array_values(array_unique($ids));
    }

    /** @param  array<int, string>  $values */
    private static function chArray(array $values): string
    {
        return '['.implode(',', array_map(fn (string $v) => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $v)."'", $values)).']';
    }
}
