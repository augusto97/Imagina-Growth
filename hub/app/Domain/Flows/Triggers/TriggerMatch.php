<?php

declare(strict_types=1);

namespace App\Domain\Flows\Triggers;

use App\Domain\Flows\Graph\Filters;
use App\Domain\Sites\Models\Site;

/**
 * ¿Un evento cumple las condiciones con las que empieza una automatización? La usan la entrada de verdad (`RouteFlowTriggers`) y la revisión
 * que dice por qué no entra nadie (`Health\FlowSilence`, 0.89.0): si cada una tuviera la suya, la app podría culpar a una condición que sí se cumple.
 *
 * «Contraentrega» son todos los métodos que el dueño marcó así en los ajustes de pedidos del sitio, no solo el `cod` de WooCommerce
 * (0.78.0): muchos la cobran con la transportadora y «Confirmar contraentrega» no entraba.
 */
final class TriggerMatch
{
    private const PAYMENT_METHOD = 'order.payment_method.id';

    /**
     * @param  array<mixed>  $filters
     * @param  array<mixed>  $props
     * @param  string|null  $siteId  la tienda que mandó el evento
     */
    public static function passes(array $filters, array $props, string $workspaceId, ?string $siteId): bool
    {
        return Filters::matches($filters, $props) || self::passesAsCod($filters, $props, $workspaceId, $siteId);
    }

    /**
     * @param  array<mixed>  $filters
     * @param  array<mixed>  $props
     */
    private static function passesAsCod(array $filters, array $props, string $workspaceId, ?string $siteId): bool
    {
        $method = data_get($props, self::PAYMENT_METHOD);
        $asksCod = array_filter($filters, fn ($f): bool => is_array($f) && ($f['prop'] ?? null) === self::PAYMENT_METHOD
            && in_array($f['operator'] ?? null, ['eq', 'in'], true) && in_array('cod', (array) ($f['value'] ?? []), true));
        if ($asksCod === [] || ! is_string($method) || $method === '' || $method === 'cod' || $siteId === null) {
            return false;
        }
        $site = Site::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->find($siteId);
        if (! in_array($method, (array) ($site?->effectiveSettings()['cod_gateways'] ?? []), true)) {
            return false;
        }
        data_set($props, self::PAYMENT_METHOD, 'cod');

        return Filters::matches($filters, $props);
    }
}
