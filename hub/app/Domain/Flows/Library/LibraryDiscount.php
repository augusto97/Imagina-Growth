<?php

declare(strict_types=1);

namespace App\Domain\Flows\Library;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Templates\Library\TemplateLibrary;

/**
 * El descuento de una automatización de la biblioteca (0.84.0, revisión M14): el cupón que recibe cada persona. Antes de activarla se
 * dice cuánto es y en qué mensajes va, y el negocio pone otro porcentaje o lo quita, si queda algo por enviar: un regalo de
 * cumpleaños sin regalo no es nada.
 */
final class LibraryDiscount
{
    /**
     * @param  array<string, mixed>  $graph
     * @return array{percent: int, expires_in_days: int, removable: bool}|null `null`: no da descuento
     */
    public static function of(array $graph): ?array
    {
        $coupon = self::coupon($graph);

        return ($coupon['kind'] ?? null) !== 'percent' ? null : [
            'percent' => (int) ($coupon['amount'] ?? 0),
            'expires_in_days' => (int) ($coupon['expires_in_days'] ?? 7),
            'removable' => LibraryCatalog::messages(self::without($graph)) > 0,
        ];
    }

    /**
     * El cupón del recorrido como está en su paso «Cupón» (`{kind, amount, expires_in_days…}`), o `null` si no da uno.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>|null
     */
    public static function coupon(array $graph): ?array
    {
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            if (($node['type'] ?? null) === NodeTypes::COUPON) {
                return (array) ($node['config'] ?? []);
            }
        }

        return null;
    }

    /**
     * ¿Le falta el valor? Así llega el de una automatización o un formulario que trajo la agencia (0.94.0): cada negocio decide el suyo.
     *
     * @param  array<string, mixed>|null  $coupon  `{kind, amount…}`
     */
    public static function isBlank(?array $coupon): bool
    {
        return $coupon !== null && ($coupon['kind'] ?? 'percent') !== 'free_shipping' && ! (is_numeric($coupon['amount'] ?? null) && (float) $coupon['amount'] > 0);
    }

    /**
     * El recorrido con otro porcentaje; con 0, sin el cupón ni los mensajes que lo anuncian; con un cupón (`{kind, amount,
     * expires_in_days}`), con ese mismo: la bienvenida da el de la ventana que la acompaña. `null` lo deja como viene.
     *
     * @param  array<string, mixed>  $graph
     * @param  int|array<string, mixed>|null  $percent
     * @return array<string, mixed>
     *
     * @throws InvalidFlow si sin el descuento no queda ningún mensaje
     */
    public static function apply(array $graph, int|array|null $percent): array
    {
        if (is_array($percent)) {
            return self::with($graph, array_filter([
                'kind' => $percent['kind'] ?? null, 'amount' => $percent['amount'] ?? null, 'minimum_amount' => $percent['minimum_amount'] ?? null,
                'expires_in_days' => isset($percent['expires_in_days']) ? max(1, min(90, (int) $percent['expires_in_days'])) : null,
            ], fn (mixed $v) => $v !== null));
        }
        $discount = $percent === null ? null : self::of($graph);
        if ($discount === null || $percent === $discount['percent']) {
            return $graph;
        }
        if ($percent === 0) {
            return $discount['removable'] ? self::without($graph) : throw new InvalidFlow(['discount' => __('Sin el descuento no queda ningún mensaje por enviar. Cambia el porcentaje o crea una desde cero.')]);
        }

        return self::with($graph, ['amount' => (string) $percent]);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $coupon
     * @return array<string, mixed>
     */
    private static function with(array $graph, array $coupon): array
    {
        foreach ((array) ($graph['nodes'] ?? []) as $i => $node) {
            if ($node['type'] === NodeTypes::COUPON) {
                $graph['nodes'][$i]['config'] = $coupon + (array) $node['config'];
            }
        }

        return $graph;
    }

    /** ¿Ese texto de la biblioteca anuncia el cupón? En un correo es su propio bloque; en los demás, lo dice el texto. */
    public static function shown(string $templateKey): bool
    {
        $entry = TemplateLibrary::entry($templateKey);

        return $entry !== null && (in_array('coupon', (array) ($entry['blocks'] ?? []), true) || str_contains((string) json_encode($entry['copy'] ?? []), 'cupon.'));
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    private static function without(array $graph): array
    {
        return LibraryAdapter::withoutNodes($graph, function (array $node): bool {
            $key = $node['config']['template_key'] ?? null;

            return $node['type'] === NodeTypes::COUPON || (in_array($node['type'], ['send_whatsapp', 'send_email', 'send_sms'], true) && is_string($key) && self::shown($key));
        });
    }
}
