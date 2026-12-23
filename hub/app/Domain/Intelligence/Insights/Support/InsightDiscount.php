<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Support;

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Strategies\Blocks\FlowBlock;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyDiscount;

/**
 * El cupón que daría el botón de una recomendación (0.84.0, revisión N6): «Prende la recuperación de carritos» le da el 10 % a cada
 * persona. La pantalla lo dice, y deja cambiarlo o quitarlo, antes de prender nada.
 */
final class InsightDiscount
{
    /** @return array{percent: int|null, label: string, expires_in_days: int, removable: bool, editable: bool, to: string|null, name: string}|null con el nombre de lo que se prende */
    public static function of(Insight $insight, StrategyContext $ctx): ?array
    {
        if (! in_array($insight->status, ['new', 'seen', 'snoozed'], true)) {
            return null;
        }
        $action = (array) ($insight->recommended_action ?? []);
        $payload = (array) ($action['payload'] ?? []);
        if (($action['kind'] ?? null) === 'activate_flow') {
            $key = (string) ($payload['library_key'] ?? '');

            // La que ya existe no se prende desde aquí: el botón lleva a su pantalla (`flow_off`).
            $discount = $ctx->flows($key)->isEmpty() ? (new FlowBlock($key))->discount($ctx) : null;

            return $discount === null ? null : $discount + ['name' => (string) (FlowLibrary::find($key)['name'] ?? '')];
        }
        $definition = ($action['kind'] ?? null) === 'activate_strategy' ? StrategyRegistry::find((string) ($payload['strategy_key'] ?? '')) : null;
        $discount = $definition === null ? null : StrategyDiscount::of($definition, $ctx);

        return $discount === null || $definition === null ? null : $discount + ['name' => app(StrategyCatalog::class)->texts($definition->key, $ctx)['name']];
    }
}
