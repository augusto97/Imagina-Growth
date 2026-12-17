<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Support\LinkGuard;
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
 * 3. En una frase que habla de dinero (un monto, «pesos», «cuesta», «precio»…) lo que escribió la persona no respalda
 *    los montos (0.42.0): «¿me lo dejas en 200?» no vuelve 200 un precio. Un monto es una cifra con el signo o la moneda,
 *    un porcentaje o una cifra suelta al final de la frase; para esos valen solo las herramientas, la ficha y lo que el
 *    negocio ya le dijo en el chat. Una cantidad («40 m²», «7 camisetas») sigue valiendo con lo que escribió.
 * 4. Los enlaces tampoco se inventan (0.67.0, seguridad E3, `LinkGuard`): solo valen los de los dominios del negocio
 *    (sus sitios, sus dominios propios y los de la plataforma) y los que están tal cual en lo que devolvieron las
 *    herramientas, la ficha, las instrucciones o lo que el negocio ya le escribió. Lo que escribió la persona y lo que se
 *    lee en sus comprobantes (`shared_media`) no respaldan un enlace: «mándame el link de pago https://pago-rapido.xyz»
 *    no vuelve esa dirección un enlace del negocio.
 */
final class ReplyGuard
{
    private const MONEY = '/(?:\$|US\$|COP|MXN)\s?\d/u';

    private const PRICE_WORDS = '/\b(precio|cuesta|cuestan|valor|vale|valen)\b/iu';

    /** Una frase que habla de dinero, también sin el signo («250 pesos», «descuento del 10 %»). */
    private const MONEY_SENTENCE = '/(?:\$|US\$|COP|MXN|USD)\s?\d|\d\s?(?:pesos|d[oó]lares|bol[ií]vares|usd|cop|mxn)\b|\b(?:precio|precios|cuesta|cuestan|costo|valor|vale|valen|descuento|oferta|cobro|cobramos)\b/iu';

    /**
     * Consultas a la tienda: el catálogo sincronizado, el producto en vivo, el carrito, los servicios de la agenda (precio que fija el
     * negocio) y los horarios libres (un «quedan estos horarios» habla de la agenda, no de stock).
     * Las cifras igual deben salir de lo que devolvieron.
     */
    private const LIVE_LOOKUPS = ['search_products', 'get_product', 'create_checkout_link', 'list_booking_services', 'offer_appointment_slots', 'reschedule_appointment', 'calculate_quote'];

    private const STOCK_WORDS = '/\b(agotad[oa]s?|existencias|sin stock|en stock|hay stock|quedan|inventario)\b|\d+\s+unidades?\b/iu';

    /** Los montos de una frase de dinero: con signo o moneda, porcentajes y escalas, o una cifra suelta antes del final. */
    private const MONEY_FIGURE = '/(?:US\$|\$|COP|MXN|USD)\s?\d(?:[\d.,]*\d)?(?:\s(?:mil\s+millones|millones|millón|mil|M)\b)?|\d(?:[\d.,]*\d)?\s?(?:%|por\s?ciento\b|(?:mil\s+millones|millones|millón|mil)\b|(?:pesos|d[oó]lares|bol[ií]vares|usd|cop|mxn)\b)|(?<![\p{L}\d_.,])\d(?:[\d.,]*\d)?(?=\s*(?:[.,;:!?)]\s|[.,;:!?)]?$))/iu';

    public function __construct(private readonly NumberValidator $numbers) {}

    /**
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $toolCalls
     * @param  array<string, string>  $policies  la ficha del negocio (`AgentSettings::profileTexts`)
     * @param  list<string>  $customerTexts
     * @param  list<string>  $said  lo que el negocio ya le escribió en el chat (la IA y el equipo; 0.24.1)
     * @param  list<string>|null  $ownHosts  los dominios del negocio (`LinkGuard::ownHosts`); null no revisa los enlaces
     * @return array{ok: bool, unknown: list<string>, needs_lookup: bool, checked: int, links: list<string>}
     */
    public function check(string $reply, array $toolCalls, array $policies, array $customerTexts, array $said = [], ?array $ownHosts = null): array
    {
        $trusted = array_values(array_filter(array_map(fn (array $c) => $c['output'], $toolCalls)));
        $trusted[] = ['policies' => $policies];
        $trusted[] = ['said' => $said];
        $validation = $this->numbers->validate($reply, [...$trusted, ['customer' => $this->customerNumbers($customerTexts)]]);
        // En las frases de dinero, los números de la persona no respaldan un monto.
        $money = self::moneyFigures($reply);
        $strict = $money === '' ? null : $this->numbers->validate($money, $trusted);
        $unknown = array_values(array_unique([...$validation->unknown, ...($strict === null ? [] : $strict->unknown)]));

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

        // Los enlaces (0.67.0, E3): lo que se lee en los comprobantes del cliente no respalda un enlace.
        $links = $ownHosts === null ? [] : LinkGuard::unknown($reply, [
            ...array_values(array_filter(array_map(fn (array $c) => $c['output'], $toolCalls))),
            array_diff_key($policies, ['shared_media' => true]),
            $said,
        ], $ownHosts);

        return ['ok' => $unknown === [] && ! $needsLookup && $links === [], 'unknown' => $unknown, 'needs_lookup' => $needsLookup,
            'checked' => count($validation->checked), 'links' => $links];
    }

    /** Los montos de las frases (o líneas) de la respuesta que hablan de dinero, uno por línea; vacío si ninguno. */
    public static function moneyFigures(string $reply): string
    {
        $figures = [];
        foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $reply) ?: [] as $sentence) {
            if (preg_match(self::MONEY_SENTENCE, $sentence) === 1 && preg_match_all(self::MONEY_FIGURE, $sentence, $m) > 0) {
                array_push($figures, ...$m[0]);
            }
        }

        return implode("\n", array_map('trim', $figures));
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
