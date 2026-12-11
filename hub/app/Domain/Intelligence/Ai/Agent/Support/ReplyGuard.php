<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Support\NumberValidator;

/**
 * «No inventa precios ni stock» en código, no solo en el prompt (M11):
 *
 * 1. Toda cifra de la respuesta debe estar en lo que devolvieron las herramientas
 *    en este turno (también los trozos de la biblioteca, `search_knowledge`), en la
 *    ficha del negocio o, si es un entero pequeño (cantidades, hasta 999), en lo que
 *    escribió la persona.
 * 2. Si la respuesta habla de precio (un monto que no es de la ficha, «cuesta»,
 *    «precio») o de stock («unidades», «agotado», «quedan»), en el turno tuvo que
 *    haber una consulta exitosa a la tienda (`search_products`, que desde la 0.6.0
 *    trae el precio y la disponibilidad del catálogo sincronizado; `get_product` o
 *    `create_checkout_link`; para el precio de un servicio de la agenda,
 *    `list_booking_services`; para una cotización, `calculate_quote`, 0.33.0). Un precio que sale
 *    tal cual de la ficha o de un trozo de la biblioteca que encontró el turno no la
 *    necesita (el precio «desde» de un servicio lo fija el negocio); el stock, siempre. Desde la 0.17.0 vale lo mismo
 *    para un procedimiento que abrió el turno (`open_procedure`) y para las instrucciones del negocio (van en la ficha).
 *    Desde la 0.22.0, una acción propia que consultó el sistema del negocio con éxito también cuenta como consulta, y lo
 *    que devolvieron las acciones de este chat en las últimas 24 h son hechos (`AgentContext::actionFacts`).
 */
final class ReplyGuard
{
    private const MONEY = '/(?:\$|US\$|COP|MXN)\s?\d/u';

    private const PRICE_WORDS = '/\b(precio|cuesta|cuestan|valor|vale|valen)\b/iu';

    /**
     * Consultas a la tienda: el catálogo sincronizado, el producto en vivo, el carrito, los servicios de la agenda (precio que fija el
     * negocio) y los horarios libres (un «quedan estos horarios» habla de la agenda, no de stock).
     * Las cifras igual deben salir de lo que devolvieron.
     */
    private const LIVE_LOOKUPS = ['search_products', 'get_product', 'create_checkout_link', 'list_booking_services', 'offer_appointment_slots', 'reschedule_appointment', 'calculate_quote'];

    private const STOCK_WORDS = '/\b(agotad[oa]s?|existencias|sin stock|en stock|hay stock|quedan|inventario)\b|\d+\s+unidades?\b/iu';

    public function __construct(private readonly NumberValidator $numbers) {}

    /**
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $toolCalls
     * @param  array<string, string>  $policies  la ficha del negocio (`AgentSettings::profileTexts`)
     * @param  list<string>  $customerTexts
     * @param  list<string>  $said  lo que el negocio ya le escribió en el chat (la IA y el equipo; 0.24.1)
     * @return array{ok: bool, unknown: list<string>, needs_lookup: bool, checked: int}
     */
    public function check(string $reply, array $toolCalls, array $policies, array $customerTexts, array $said = []): array
    {
        $facts = array_values(array_filter(array_map(fn (array $c) => $c['output'], $toolCalls)));
        $facts[] = ['policies' => $policies];
        $facts[] = ['customer' => $this->customerNumbers($customerTexts)];
        $facts[] = ['said' => $said];
        $validation = $this->numbers->validate($reply, $facts);

        // Una acción propia que consultó el sistema del negocio (0.22.0, `action_<key>`) también es una consulta en vivo.
        $lookedUp = collect($toolCalls)->contains(fn (array $c) => (in_array($c['name'], self::LIVE_LOOKUPS, true) || str_starts_with($c['name'], 'action_'))
            && $c['error'] === null && ($c['output']['found'] ?? $c['output']['ok'] ?? true) !== false);
        // Si todas las cifras son de la ficha (p. ej. «el envío cuesta $12.000») o de lo que encontró la biblioteca en
        // este turno («la limpieza cuesta desde $80.000»), no es un precio de producto que haya que consultar en vivo.
        // Lo mismo con un procedimiento que abrió (0.17.0): sus cifras las fijó el negocio. Y con lo que ya se le dijo en
        // el chat (0.24.1): repetir el precio que ya le dio no es un precio nuevo.
        $knowledge = array_values(array_filter(array_map(fn (array $c) => in_array($c['name'], ['search_knowledge', 'open_procedure'], true) && $c['error'] === null
            && ($c['output']['found'] ?? false) === true ? $c['output'] : null, $toolCalls)));
        $onlyKnownNumbers = $this->numbers->validate($reply, [$policies, ['said' => $said], ...$knowledge])->ok();
        $claimsPrice = ! $onlyKnownNumbers && (preg_match(self::MONEY, $reply) === 1 || preg_match(self::PRICE_WORDS, $reply) === 1);
        $claimsStock = preg_match(self::STOCK_WORDS, $reply) === 1;
        $needsLookup = ($claimsPrice || $claimsStock) && ! $lookedUp;

        return ['ok' => $validation->ok() && ! $needsLookup, 'unknown' => $validation->unknown, 'needs_lookup' => $needsLookup, 'checked' => count($validation->checked)];
    }

    /**
     * @param  list<string>  $texts
     * @return list<int>
     */
    private function customerNumbers(array $texts): array
    {
        $out = [];
        foreach ($texts as $text) {
            if (preg_match_all('/(?<![\d.,$])\d{1,3}(?![\d.,])/u', $text, $m) > 0) {
                foreach ($m[0] as $n) {
                    $out[] = (int) $n;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
