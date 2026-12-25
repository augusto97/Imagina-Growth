<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\HelpPage\Support\AnswerLinks;
use App\Domain\Intelligence\Ai\Support\ExactFigures;
use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Intelligence\Ai\Support\NumberValidator;

/**
 * «No inventa precios ni stock» en código, no solo en el prompt (M11):
 *
 * 1. Toda cifra de la respuesta debe estar en lo que devolvieron las herramientas
 *    en este turno (también los trozos de la biblioteca, `search_knowledge`), en la
 *    ficha del negocio o, si es un entero pequeño (cantidades, hasta 999), en lo que
 *    escribió la persona. Exacta (0.75.0, `NumberValidator::exact`): un precio redondeado, un «2x1» o un «mitad de precio»
 *    que nadie fijó, y un monto en letras, tampoco salen.
 * 2. Si la respuesta habla de precio (un monto que no es de la ficha, «cuesta»,
 *    «precio») o de stock («unidades», «agotado», «quedan»), en el turno tuvo que
 *    haber una consulta exitosa a la tienda (`search_products`, que desde la 0.6.0
 *    trae el precio y la disponibilidad del catálogo sincronizado; `get_product` o
 *    `create_checkout_link`; para el precio de un servicio de la agenda,
 *    `list_booking_services`; para una cotización, `calculate_quote`, 0.33.0, o `prepare_quote` y `my_quotes`, 0.92.0). Un precio que sale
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
 *    Un enlace de la página de ayuda (0.91.0) además tiene que abrir algo que esté a la vista (`AnswerLinks::broken`).
 * 5. Las reseñas (0.87.0, `ReviewClaims`): la calificación solo sale de la herramienta, lo que contó un comprador vale
 *    como opinión y no como dato, y una reseña no respalda un precio, una promoción ni un enlace.
 * 6. Un espacio sin llenar («[precio]», `UnfilledBlanks`) tampoco sale (0.89.0): es un dato que el negocio no ha escrito. Los
 *    corchetes de un producto de la tienda («Camiseta [negra]») o de lo que escribió la persona no son un espacio.
 */
final class ReplyGuard
{
    private const MONEY = '/(?:\$|US\$|COP|MXN)\s?\d/u';

    private const PRICE_WORDS = '/\b(precio|cuesta|cuestan|valor|vale|valen)\b/iu';

    /**
     * Consultas a la tienda: el catálogo sincronizado, el producto en vivo, el carrito, los servicios de la agenda (precio que fija el
     * negocio) y los horarios libres (un «quedan estos horarios» habla de la agenda, no de stock); sus citas y horas apartadas
     * traen lo que cuesta la que está por pagar (0.79.0); sus paquetes, cuántas sesiones le quedan (0.83.0). Lo que contestó una
     * persona del equipo (0.87.0, `team_answer`) también es una consulta: alguien del negocio lo miró.
     * Las cifras igual deben salir de lo que devolvieron.
     */
    private const LIVE_LOOKUPS = ['search_products', 'get_product', 'create_checkout_link', 'list_booking_services', 'offer_appointment_slots', 'my_appointments', 'pay_appointment_balance', 'reschedule_appointment', 'calculate_quote', 'prepare_quote', 'my_quotes', 'send_charge', 'prepare_product_charge', 'my_packages', 'list_packages', 'send_package_link', 'team_answer'];

    /** El pedido de la persona (0.90.0): respalda lo que cuesta ese pedido, pero no dice cuánto queda de un producto. */
    private const ORDER_LOOKUPS = ['get_order_status'];

    private const STOCK_WORDS = '/\b(agotad[oa]s?|existencias|sin stock|en stock|hay stock|quedan(?!'.self::FIT.')|inventario)\b|\d+\s+unidades?\b/iu';

    /** «Quedan grandes» o «quedan muy bien» hablan de cómo sienta, no de cuántas hay (0.87.0, las reseñas). */
    private const FIT = '\s+(?:(?:un\s+poco|un\s+poquito|algo|muy|m[aá]s|bastante|s[uú]per|bien)\s+)*(?:bien|mal|perfect[oa]s?|grandes?|peque[ñn][oa]s?|chic[oa]s?|ajustad[oa]s?|apretad[oa]s?|holgad[oa]s?|anch[oa]s?|angost[oa]s?|larg[oa]s?|cort[oa]s?|flojos?|flojas?|suelt[oa]s?|just[oa]s?|bonit[oa]s?|lind[oa]s?)\b(?!\s+poc)';

    public function __construct(private readonly NumberValidator $numbers) {}

    /**
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $toolCalls
     * @param  array<string, string>  $policies  la ficha del negocio (`AgentSettings::profileTexts`)
     * @param  list<string>  $customerTexts
     * @param  list<string>  $said  lo que el negocio ya le escribió en el chat (la IA y el equipo; 0.24.1)
     * @param  list<string>|null  $ownHosts  los dominios del negocio (`LinkGuard::ownHosts`); null no revisa los enlaces
     * @return array{ok: bool, unknown: list<string>, needs_lookup: bool, checked: int, links: list<string>, blanks: list<string>, reviews?: list<string>}
     */
    public function check(string $reply, array $toolCalls, array $policies, array $customerTexts, array $said = [], ?array $ownHosts = null): array
    {
        // Lo que dice de las reseñas (0.87.0): sus calificaciones quedan revisadas aquí y ya no están en `$reviews->text`. Sin reseñas en
        // el turno, `facts` y `business` son lo que devolvieron las herramientas.
        $reviews = ReviewClaims::in($reply, $toolCalls, [$policies, $said], $customerTexts);
        $trusted = [];
        $trusted[] = ['policies' => $policies];
        $trusted[] = ['said' => $said];
        // Las medidas que pidió la persona («una valla de 3x2») no son una promoción.
        $trusted[] = ['measures' => ExactFigures::measures(implode("\n", $customerTexts))];
        // En las frases de dinero, los números de la persona no respaldan un monto (0.42.0).
        $figures = $reviews->figures(fn (string $text, array $opinions) => $this->numbers->exact($text,
            [...$reviews->facts, ...$trusted, ...$opinions, ['customer' => $this->customerNumbers($customerTexts)]], [...$reviews->business, ...$trusted]));

        // Una acción propia que consultó el sistema del negocio (0.22.0, `action_<key>`) también es una consulta en vivo.
        $lookedUp = collect($toolCalls)->contains(fn (array $c) => (in_array($c['name'], self::LIVE_LOOKUPS, true) || str_starts_with($c['name'], 'action_'))
            && $c['error'] === null && ($c['output']['found'] ?? $c['output']['ok'] ?? true) !== false);
        // Si todas las cifras son de la ficha (p. ej. «el envío cuesta $12.000») o de lo que encontró la biblioteca en
        // este turno («la limpieza cuesta desde $80.000»), no es un precio de producto que haya que consultar en vivo.
        // Lo mismo con un procedimiento que abrió (0.17.0): sus cifras las fijó el negocio. Y con lo que ya se le dijo en
        // el chat (0.24.1): repetir el precio que ya le dio no es un precio nuevo.
        $knowledge = array_values(array_filter(array_map(fn (array $c) => in_array($c['name'], ['search_knowledge', 'open_procedure'], true) && $c['error'] === null
            && ($c['output']['found'] ?? false) === true ? $c['output'] : null, $toolCalls)));
        // Tampoco lo que dicen las reseñas (0.87.0): «vale la pena, 4,7 de 5» no es un precio. Y lo que quedó de confirmar con el equipo
        // (`ask_team`) no es un dato: «te confirmo si quedan» no dice que queden. Lo mismo con lo que pidió permiso para hacer (0.90.0).
        $asks = array_values(array_filter(array_map(fn (array $c) => ($c['name'] === 'ask_team' || ($c['output']['approval'] ?? false) === true) && ($c['output']['asked'] ?? false) === true ? $c['output'] : null, $toolCalls)));
        [$claimed, $figuresClaimed] = $asks !== [] ? [TeamPromises::asserted($reply), TeamPromises::asserted($reviews->text)] : [$reply, $reviews->text];
        $onlyKnownNumbers = $this->numbers->exact($figuresClaimed, [$policies, ['said' => $said], ...$knowledge, ...$reviews->read, ...$asks])->ok();
        $claimsPrice = ! $onlyKnownNumbers && (preg_match(self::MONEY, $claimed) === 1 || preg_match(self::PRICE_WORDS, $claimed) === 1);
        $claimsStock = preg_match(self::STOCK_WORDS, $claimed) === 1;
        $sawOrder = collect($toolCalls)->contains(fn (array $c) => in_array($c['name'], self::ORDER_LOOKUPS, true) && $c['error'] === null && ($c['output']['found'] ?? false) === true);
        $needsLookup = ! $lookedUp && ($claimsStock || ($claimsPrice && ! $sawOrder));

        // Los enlaces (0.67.0, E3): lo que se lee en los comprobantes del cliente no respalda un enlace.
        $links = $ownHosts === null ? [] : LinkGuard::unknown($reply, [
            ...$reviews->business,
            array_diff_key($policies, ['shared_media' => true]),
            $said,
        ], $ownHosts);
        // La página de ayuda (0.91.0): su dominio es del negocio, así que se mira que abra algo que esté a la vista.
        if ($ownHosts !== null) {
            $links = array_values(array_unique([...$links, ...AnswerLinks::broken($reply)]));
        }

        $blanks = UnfilledBlanks::in($reply);
        if ($blanks !== []) {
            $named = array_filter($toolCalls, fn (array $c): bool => ! in_array($c['name'], ['search_knowledge', 'open_procedure'], true));
            $literal = implode("\n", [(string) json_encode(array_column($named, 'output'), JSON_UNESCAPED_UNICODE), ...$customerTexts]);
            $blanks = array_values(array_filter($blanks, fn (string $b): bool => ! str_contains($literal, $b)));
        }

        return ['ok' => $figures['unknown'] === [] && ! $needsLookup && $links === [] && $blanks === [], 'unknown' => $figures['unknown'], 'needs_lookup' => $needsLookup,
            'checked' => $figures['checked'], 'links' => $links, 'blanks' => $blanks] + ($figures['reviews'] !== [] ? ['reviews' => $figures['reviews']] : []);
    }

    /**
     * @param  list<string>  $texts
     * @return list<int>
     */
    private function customerNumbers(array $texts): array
    {
        $out = [];
        foreach ($texts as $text) {
            if (preg_match_all('/(?<![\d.,$])\d{1,3}(?!\d|[.,]\d)/u', $text, $m) > 0) {
                foreach ($m[0] as $n) {
                    $out[] = (int) $n;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
