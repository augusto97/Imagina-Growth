<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Products;

use App\Domain\Commerce\Feed\Support\FeedAge;
use App\Domain\Commerce\Feed\Support\FeedDate;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\TeamPromises;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Support\ExactFigures;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;

/**
 * Un precio o un «sí hay» que pudo haber cambiado no se da como si fuera de ahora (0.95.0, docs/inteligencia.md §6.33). La instrucción lo pide
 * (`FileCatalog`); esto lo asegura en código con lo que la respuesta dice de los productos que consultó en el turno:
 *
 * - con más de tres días, se le pide corregirlo una vez y, si insiste, la respuesta sale con la fecha y el equipo recibe la pregunta (o, si no hay a
 *   quién preguntarle, con el enlace donde se ve el de hoy);
 * - con más de un día, se agrega de cuándo es si nadie lo ha dicho todavía en ese chat.
 *
 * Lo que una persona del equipo ya confirmó en el chat sí es de ahora.
 */
final class StaleCatalog
{
    private const EXCERPT = 200;

    /** Ya queda dicho que no es seguro: que pudo cambiar, que es lo último que se sabe o que falta confirmarlo. */
    private const NOT_SURE = '\b(?:pued[ea]n?|podr[ií]an?|pudo|pudieron)\s+(?:haber\s+)?cambi\w+|\b[uú]ltim[oa]s?\s+(?:precio|dato|valor|informaci[oó]n)|\blo\s+[uú]ltimo\s+que\s+(?:teng|sab)\w+'
        .'|\b(?:por|sin|falta)\s+confirmar|\blo\s+confirm(?:o|amos|e|emos)\b|\b(?:d[eé]jame|perm[ií]teme|voy\s+a)\s+confirmar';

    /** Que hay o que se acabó. Un horario o una cita no es de la tienda. */
    private const STOCK = '/\bs[ií],?\s+(?:hay|ten\w+|qued\w+|(?:lo|la|los|las)\s+ten\w+)\b|\b(?:hay|tenemos|quedan?)\b[^.!?\n]{0,60}\b(?:tallas?|colou?r(?:es)?|disponib\w+|existencias?|inventario|stock|unidad(?:es)?)\b'
        .'|\bdisponibles?\b(?!\s+para\s+(?:ayud|atend|resolv|lo\s+que))|\ben\s+(?:stock|existencias?|inventario)\b|\bagotad[oa]s?\b/iu';

    private const NOT_STOCK = '/\b(?:horarios?|citas?|cupos?|turnos?|agenda)\b/iu';

    /** @param  array{name: string, url: string|null}|null  $product  null si solo manda fotos */
    private function __construct(
        /** ¿Pasa de tres días? Entonces no se da como seguro; si no, basta con decir de cuándo es. */
        public readonly bool $unsure,
        private readonly string $from,
        private readonly ?array $product,
        private readonly ?string $price,
    ) {}

    /** ¿Sus precios y sus existencias ya no se dan como seguros? Pasa de tres días, o la tienda nunca confirmó de cuándo son. */
    public static function unsure(AgentRun $run): bool
    {
        return $run->productFile() !== null && FeedAge::of($run->productFile()->data_at) === FeedAge::STALE;
    }

    /**
     * Lo que a la respuesta le falta decir, o null si nada.
     *
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $calls  lo que consultó y lo que contestó el equipo
     * @param  list<string>  $said  lo que el negocio ya le escribió en el chat
     */
    public static function in(AgentRun $run, string $reply, array $calls, array $said): ?self
    {
        $age = FeedAge::of($run->productFile()?->data_at);
        if ($run->productFile() === null || $age === FeedAge::FRESH || trim($reply) === '') {
            return null;
        }
        $answers = array_column(array_filter($calls, fn (array $c): bool => $c['name'] === 'team_answer'), 'output');
        [$prices, $products] = self::seen($calls);
        $price = self::price($reply, $prices, ExactFigures::facts($answers)['numbers']);
        $stock = $products !== [] && $price === null && $answers === [] && self::saysStock($reply);
        // Las fotos que salen después también llevan su precio; con el dato viejo salen sin él.
        $photos = array_filter($run->productPhotos, fn (array $p): bool => ($p['price'] ?? null) !== null) !== [];
        if ($price === null && ! $stock && ! $photos) {
            return null;
        }
        $unsure = $age === FeedAge::STALE;
        [$at, $days] = FeedDate::local($run->productFile()->data_at, $run->workspace);
        $date = $at === null ? '' : match ($days) {
            1 => '|\bayer\b',
            default => '|\b'.$at->day.'\s+de\s+'.$at->isoFormat('MMMM').'\b|\b(?:el|del)\s+(?:pasado\s+)?'.$at->isoFormat('dddd').'\b|\bhace\s+(?:\S+\s+){0,2}d[ií]as\b',
        };
        $dated = fn (string $text): bool => preg_match('/'.self::NOT_SURE.$date.'/iu', $text) === 1;
        // Dicho una vez, basta: con el dato viejo, mientras el equipo lo tiene por contestar.
        if ($dated($reply) || ((! $unsure || TeamQuestions::someoneAnswers($run)) && array_filter($said, fn (string $text): bool => $dated($text) || preg_match('/\bcat[aá]logo\s+del?\b/iu', $text) === 1) !== [])) {
            return null;
        }

        return new self($unsure, FeedDate::from($run->productFile()->data_at, $run->workspace), $price['product'] ?? ($stock ? $products[0] : null), $price['text'] ?? null);
    }

    /** Lo que se le pide corregir, una vez. */
    public function correction(AgentRun $run): string
    {
        return "Lo que dijiste del producto sale del catálogo {$this->from} y puede haber cambiado: no lo des como seguro. Di que es lo último que tienes y de cuándo es, y "
            .($run->asksTeam !== null ? 'pregúntale al equipo con ask_team si sigue igual: dile a la persona que lo confirmas y le cuentas por aquí.' : 'comparte el enlace del producto para que vea el de hoy.');
    }

    /** La respuesta con lo que le faltaba. `$last`: lo que acaba de escribir la persona, para que el equipo sepa qué quiere. */
    public function fix(AgentRun $run, string $reply, string $last): string
    {
        if (! $this->unsure) {
            return rtrim($reply).' '.match (true) {
                $this->price !== null => __('Es el precio de nuestro catálogo :from.', ['from' => $this->from]),
                $this->product !== null => __('Es lo que dice nuestro catálogo :from.', ['from' => $this->from]),
                default => __('Los precios son los de nuestro catálogo :from.', ['from' => $this->from]),
            };
        }
        $reply = rtrim($reply).' '.($this->price !== null ? __('Es el último precio que tengo, :from, y puede haber cambiado.', ['from' => $this->from]) : __('Es lo último que tengo, :from, y puede haber cambiado.', ['from' => $this->from]));
        if ($this->ask($run, $last)) {
            return $reply.' '.__('Lo confirmo con el equipo y te cuento por aquí.');
        }

        return ($this->product['url'] ?? null) === null || str_contains($reply, $this->product['url']) ? $reply
            : $reply.' '.($this->price !== null ? __('El de hoy lo ves aquí: :url', ['url' => $this->product['url']]) : __('Aquí ves si hay hoy: :url', ['url' => $this->product['url']]));
    }

    /** Se lo pregunta al equipo, con la misma regla de `TeamQuestions::askPayment`. ¿Alguien lo va a contestar? */
    private function ask(AgentRun $run, string $last): bool
    {
        if ($run->asksTeam === null || $run->news !== null || $run->handoffReason !== null) {
            return false;
        }
        if ($run->teamAsks !== []) {
            return true;
        }
        if (TeamQuestions::blocked($run) !== null) {
            return false;
        }
        $last = mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', (string) PiiScrubber::scrub($last))), 0, self::EXCERPT, '…');
        $name = mb_strimwidth((string) ($this->product['name'] ?? ''), 0, 80, '…');
        $run->teamAsks[] = [
            'question' => (string) ($this->price !== null ? __('¿«:name» sigue en :price? Es lo que dice el catálogo :from.', ['name' => $name, 'price' => $this->price, 'from' => $this->from])
                : __('¿Hay «:name»? Lo que sabemos es del catálogo :from.', ['name' => $name, 'from' => $this->from])),
            'context' => $last !== '' ? (string) __('Escribió: «:text»', ['text' => $last]) : null,
            'options' => [(string) ($this->price !== null ? __('Sí, sigue igual') : __('Sí hay')), (string) __('Está agotado')], 'reusable' => false,
        ];

        return true;
    }

    /**
     * El precio que da la respuesta, si es de los que consultó y nadie del equipo lo confirmó.
     *
     * @param  list<array{value: float, product: array{name: string, url: string|null}, currency: string}>  $prices
     * @param  list<float>  $confirmed
     * @return array{product: array{name: string, url: string|null}, text: string}|null
     */
    private static function price(string $reply, array $prices, array $confirmed): ?array
    {
        foreach ($prices === [] ? [] : ExactFigures::figures(ExactFigures::amounts($reply)) as $figure) {
            foreach ($prices as $price) {
                $given = array_filter($figure['values'], fn (float $v): bool => abs($v - $price['value']) < 0.01);
                if ($given !== [] && array_filter($confirmed, fn (float $v): bool => abs($v - $price['value']) < 0.01) === []) {
                    return ['product' => $price['product'], 'text' => OrderActions::money((string) $price['value'], $price['currency'])];
                }
            }
        }

        return null;
    }

    private static function saysStock(string $reply): bool
    {
        foreach (TeamPromises::split($reply) as $sentence) {
            if (! str_contains($sentence, '?') && preg_match(self::STOCK, $sentence) === 1 && preg_match(self::NOT_STOCK, $sentence) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los productos que consultó en el turno y sus precios, con los de cada talla y el total de un cobro que dejó listo.
     *
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $calls
     * @return array{0: list<array{value: float, product: array{name: string, url: string|null}, currency: string}>, 1: list<array{name: string, url: string|null}>}
     */
    private static function seen(array $calls): array
    {
        $prices = $products = [];
        foreach ($calls as $call) {
            $out = $call['output'] ?? null;
            if (! is_array($out) || ! isset($out['as_of'])) {
                continue;
            }
            foreach ((array) ($out['products'] ?? []) as $p) {
                $p = (array) $p;
                $product = ['name' => (string) ($p['name'] ?? ''), 'url' => is_string($p['url'] ?? null) && $p['url'] !== '' ? $p['url'] : null];
                $products[] = $product;
                foreach ([$p['price'] ?? null, $p['regular_price'] ?? null, $p['sale_price'] ?? null, $p['total'] ?? null, ...array_column((array) ($p['variations'] ?? []), 'price')] as $value) {
                    if (is_numeric($value) && (float) $value > 0) {
                        $prices[] = ['value' => (float) $value, 'product' => $product, 'currency' => (string) ($p['currency'] ?? $out['currency'] ?? '')];
                    }
                }
            }
        }

        return [$prices, $products];
    }
}
