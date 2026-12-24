<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Templates\Support\TemplateNeeds;

/**
 * Los datos que trae el inicio de una automatización para sus mensajes (0.84.0, `TemplateNeeds`): «dejó un carrito» trae el
 * carrito; «agendó una cita», la cita; un cumpleaños, ninguno. Es lo que arma `TemplateContext` al enviar, mirado antes de
 * publicar. El cupón no viene del inicio: lo crea un paso «Cupón» anterior.
 */
final class TriggerData
{
    /** De qué propiedad del evento sale cada dato: las mismas que mira `TemplateContext`. */
    private const FROM_PROPS = [
        'cart_id' => 'carrito', 'cart_token' => 'carrito', 'order' => 'pedido', 'order_id' => 'pedido', 'renewal_order_id' => 'pedido',
        'pay_url' => 'pago', 'product_id' => 'producto', 'shipment_id' => 'envio', 'appointment_id' => 'cita', 'purchase_id' => 'paquete',
        'lead_id' => 'lead', 'quote_id' => 'cotizacion', 'payment_link_id' => 'cobro', 'subscription_id' => 'suscripcion', 'case_id' => 'caso', 'fields' => 'evento',
    ];

    /** @var array<string, list<string>>|null */
    private static ?array $events = null;

    /**
     * @param  array<string, mixed>|null  $trigger
     * @return list<string>|null null: no se sabe (los datos los manda otro sistema), así que no se exige nada
     */
    public static function of(?array $trigger): ?array
    {
        return match ($trigger['type'] ?? null) {
            'event' => str_starts_with((string) ($trigger['event'] ?? ''), 'custom.') ? null : (self::events()[(string) ($trigger['event'] ?? '')] ?? []),
            'date' => self::dates()[(string) ($trigger['attribute'] ?? '')] ?? [],
            'segment', 'threshold', 'manual', FlowPhrases::TYPE => [],
            WatchRule::TYPE => app(WatchedMoments::class)->get((string) ($trigger['moment'] ?? ''))?->data() ?? [],
            default => null,
        };
    }

    /**
     * Los eventos que traen algún dato, según el contrato (`resources/schemas/events`).
     *
     * @return array<string, list<string>>
     */
    public static function events(): array
    {
        if (self::$events !== null) {
            return self::$events;
        }
        $out = [];
        foreach (glob(resource_path('schemas/events/*.json')) ?: [] as $file) {
            $name = basename($file, '.json');
            $schema = str_starts_with($name, '_') ? null : json_decode((string) file_get_contents($file), true);
            $found = array_values(array_unique(array_intersect_key(self::FROM_PROPS, is_array($schema['properties'] ?? null) ? $schema['properties'] : [])));
            // No todo caso es de un pedido o de una cita (0.91.0): no se promete lo que muchas veces falta.
            $found = in_array('caso', $found, true) ? ['caso'] : $found;
            if ($found !== []) {
                $out[$name] = array_values(array_filter(TemplateNeeds::DATA, fn (string $d): bool => in_array($d, $found, true)));
            }
        }

        return self::$events = $out;
    }

    /** @return array<string, list<string>> las fechas que traen algún dato: la reposición, con el último pedido como carrito */
    public static function dates(): array
    {
        return array_fill_keys(TemplateContext::REORDER_ATTRIBUTES, ['carrito', 'producto']);
    }

    /**
     * De lo que necesita un mensaje, lo que no va a tener al llegar a este paso.
     *
     * @param  list<string>  $needs  `TemplateNeeds`
     * @param  array<string, mixed>  $trigger
     * @return list<string>
     */
    public static function missing(array $needs, array $trigger, Graph $graph, string $nodeId): array
    {
        $given = self::of($trigger) ?? TemplateNeeds::DATA;

        return array_values(array_filter($needs, fn (string $d): bool => $d === 'cupon' ? ! self::couponBefore($graph, $nodeId) : ! in_array($d, $given, true)));
    }

    /** ¿Hay un paso «Cupón» por el que se pasa antes de llegar a este? */
    private static function couponBefore(Graph $graph, string $nodeId): bool
    {
        $seen = [$nodeId => true];
        $queue = [$nodeId];
        while ($queue !== []) {
            $to = array_shift($queue);
            foreach ($graph->edges as $edge) {
                if ($edge['to'] !== $to || isset($seen[$edge['from']])) {
                    continue;
                }
                if (($graph->node($edge['from'])['type'] ?? null) === NodeTypes::COUPON) {
                    return true;
                }
                $seen[$edge['from']] = true;
                $queue[] = $edge['from'];
            }
        }

        return false;
    }
}
