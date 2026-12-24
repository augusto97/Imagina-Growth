<?php

declare(strict_types=1);

namespace App\Domain\Flows\Graph;

use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Templates\Support\WhatsAppApproval;

/**
 * Por dónde sigue, sin cupón, quien compra sin descuento (0.94.0, `CouponHandler`). El correo y el SMS que siguen se recortan solos; el
 * texto de una plantilla de Meta no se puede recortar, así que un paso de WhatsApp que muestra el cupón nunca les escribiría. Se dice antes
 * de publicar: van por otra salida, con otro mensaje.
 */
final class NoCouponPath
{
    /**
     * Los pasos de WhatsApp de esa lista a los que puede llegar alguien sin cupón y que lo muestran.
     *
     * @param  array<string, string>  $templates  la plantilla de cada paso de envío (ID interno)
     * @return list<string>
     */
    public static function blocked(Graph $graph, string $workspaceId, array $templates): array
    {
        $reached = array_filter(array_intersect_key($templates, self::nodes($graph)), fn (string $node): bool => ($graph->node($node)['type'] ?? null) === NodeTypes::SEND_WHATSAPP, ARRAY_FILTER_USE_KEY);
        if ($reached === [] || WhatsAppApproval::textOnly($workspaceId)) {
            return [];
        }
        $needs = TemplateNeeds::forWorkspace($workspaceId, array_values(array_unique($reached)));

        return array_values(array_map(strval(...), array_keys(array_filter($reached, fn (string $template): bool => in_array('cupon', $needs[$template]['about'] ?? [], true)))));
    }

    /** @return array<string, true> los pasos a los que llega sin cupón, hasta el siguiente paso «Cupón» */
    private static function nodes(Graph $graph): array
    {
        $seen = [];
        foreach ($graph->nodesOfType(NodeTypes::COUPON) as $coupon) {
            if (($coupon['config']['only_if_needed'] ?? false) !== true) {
                continue;
            }
            $queue = array_filter([$graph->next($coupon['id'], NodeTypes::NOT_NEEDED, fallback: true)]);
            while ($queue !== []) {
                $id = array_shift($queue);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                if (($graph->node($id)['type'] ?? null) !== NodeTypes::COUPON) {
                    array_push($queue, ...array_column($graph->outgoing($id), 'to'));
                }
            }
        }

        return $seen;
    }
}
