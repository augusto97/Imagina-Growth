<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * El buscador de la página de ayuda (0.91.0): por palabras y sin IA, en lo que está a la vista. Usa la misma normalización que la biblioteca
 * (`KnowledgeText`: sin tildes, sin mayúsculas y con los plurales recortados), y cuando una palabra no está en ninguna respuesta prueba, en este
 * orden: la misma palabra con otra terminación («cambio» y «cambiar»), otra forma de decirlo («domicilio» y «envío») y un error al escribir
 * («devolusion»). Si nada se parece, no devuelve nada: la página ofrece escribirle al negocio.
 *
 * @phpstan-type Entry array{ref: string, slug: string, title: string, topic: string|null, lead: string, words: array<string, float>}
 */
final class HelpSearch
{
    /** Cuántas se muestran. */
    public const MAX = 20;

    public const QUERY_MAX = 120;

    private const LEAD = 170;

    /** Otras formas de decir lo mismo. */
    private const SAME = [
        'envio enviar envian domicilio despacho entrega entregan delivery flete',
        'devolucion devolver devuelvo devuelven reembolso reintegro retracto regresar',
        'cambio cambiar cambian',
        'garantia danado defecto defectuoso roto',
        'pago pagar tarjeta transferencia nequi daviplata pse oxxo contraentrega efectivo credito cuota',
        'horario hora abren abierto cierran atienden',
        'direccion ubicacion ubicado sede sucursal local queda quedan',
        'cita reserva reservar agendar agenda turno',
        'pedido orden compra',
        'factura recibo comprobante',
        'precio costo valor vale cuesta tarifa',
        'talla medida tamano',
        'descuento cupon promocion oferta rebaja',
        'asesor persona telefono contacto whatsapp correo',
    ];

    /** Lo que puede seguirle a una raíz sin que sea otra palabra: «cambi-o» y «cambi-ar», o «envia-r» y «envia-do». «medi-da» y «medi-o» no van juntas. */
    private const ENDINGS = [
        '/^(?:[aeio]s?|[aei]r|[ae]n|[ai]d[oa]s?|[aei]mos|(?:a|ie)ndo|[ai]bles?|[ai]?cion(?:es)?|ion(?:es)?|[aei]dor(?:a|es)?|er[oa]s?|it[oa]s?|ia)?$/',
        '/^(?:[rns]|d[oa]s?|mos|ndo|bles?|cion(?:es)?|dor(?:a|es)?|miento|(?:[mts]e|nos)?(?:l[aoe]s?)?)$/',
    ];

    /** @return Entry lo que hace falta para buscarla y pintarla en una lista; se guarda en la caché */
    public static function entry(HelpItem $item, ?string $topicName): array
    {
        [$plain, $lead] = HelpMarkdown::texts($item->body, self::LEAD);
        $words = [];
        $add = function (string $text, float $each, bool $count) use (&$words): void {
            foreach (array_count_values(array_filter(explode(' ', KnowledgeText::normalize($text)))) as $word => $n) {
                $words[(string) $word] = ($words[(string) $word] ?? 0.0) + ($count ? 1 + log($n) : $each);
            }
        };
        $add($item->title, 5.0, false);
        $add((string) $topicName, 2.0, false);
        $add($plain, 1.0, true);

        return ['ref' => $item->ref, 'slug' => (string) $item->slug, 'title' => $item->title, 'topic' => $item->topic, 'lead' => $lead, 'words' => $words];
    }

    /**
     * De la que mejor responde a la que menos.
     *
     * @param  list<Entry>  $entries
     * @return list<Entry>
     */
    public static function find(array $entries, string $query): array
    {
        [$scores, $matched, $terms] = self::score($entries, $query);
        if ($scores === [] || $matched === []) {
            return [];
        }
        $best = max($matched);
        foreach ($scores as $i => $score) {
            // Con varias palabras, una que solo comparte la más común no acompaña a las que comparten más.
            if ($matched[$i] < $best - 1 || $terms > $matched[$i] * 2) {
                unset($scores[$i]);
            } else {
                $scores[$i] = $score * $matched[$i];
            }
        }
        arsort($scores);

        return array_values(array_map(fn (int $i): array => $entries[$i], array_slice(array_keys($scores), 0, self::MAX)));
    }

    /**
     * La que tiene todas las palabras de esa búsqueda, o null: con una así, el agente ya lo sabe.
     *
     * @param  list<Entry>  $entries
     * @return Entry|null
     */
    public static function covers(array $entries, string $query): ?array
    {
        [$scores, $matched, $terms] = self::score($entries, $query);
        $all = array_filter($scores, fn (int $i): bool => $matched[$i] === $terms, ARRAY_FILTER_USE_KEY);
        arsort($all);
        $first = array_key_first($all);

        return $first !== null ? $entries[$first] : null;
    }

    /**
     * El puntaje de cada respuesta que tiene alguna de las palabras, cuántas tiene y cuántas eran.
     *
     * @param  list<Entry>  $entries
     * @return array{0: array<int, float>, 1: array<int, int>, 2: int}
     */
    private static function score(array $entries, string $query): array
    {
        $terms = KnowledgeText::terms(mb_substr($query, 0, self::QUERY_MAX));
        $scores = $matched = [];
        foreach ($entries === [] ? [] : $terms as $term) {
            $hits = self::hits($entries, (string) $term);
            if ($hits === []) {
                continue;
            }
            $rare = log(1 + count($entries) / count($hits));
            foreach ($hits as $i => $weight) {
                $scores[$i] = ($scores[$i] ?? 0.0) + $rare * $weight;
                $matched[$i] = ($matched[$i] ?? 0) + 1;
            }
        }

        return [$scores, $matched, count($terms)];
    }

    /**
     * Cuánto pesa una palabra en cada respuesta que la tiene, o una parecida.
     *
     * @param  list<Entry>  $entries
     * @return array<int, float>
     */
    private static function hits(array $entries, string $term): array
    {
        $prefix = strlen($term) >= 4;
        $hits = self::weigh($entries, fn (string $word): bool => $word === $term || ($prefix && str_starts_with($word, $term)), 1.0);
        if ($hits !== [] || ctype_digit($term)) {
            return $hits;
        }
        $hits = self::weigh($entries, fn (string $word): bool => self::related($word, $term), 0.6);
        if ($hits !== []) {
            return $hits;
        }
        foreach (self::SAME as $group) {
            $words = explode(' ', KnowledgeText::normalize($group));
            if (in_array($term, $words, true)) {
                $hits = self::weigh($entries, fn (string $word): bool => in_array($word, $words, true), 0.5);
                if ($hits !== []) {
                    return $hits;
                }
            }
        }
        // Una letra de más, de menos o cambiada; en una palabra larga, dos.
        $slack = strlen($term) >= 9 ? 2 : 1;

        return strlen($term) < 5 ? [] : self::weigh($entries, fn (string $word): bool => strlen($word) >= 5 && $word[0] === $term[0] && abs(strlen($word) - strlen($term)) <= $slack && levenshtein($word, $term) <= $slack, 0.5);
    }

    /**
     * @param  list<Entry>  $entries
     * @param  callable(string): bool  $is
     * @return array<int, float>
     */
    private static function weigh(array $entries, callable $is, float $quality): array
    {
        $out = $known = [];
        foreach ($entries as $i => $entry) {
            $weight = 0.0;
            foreach ($entry['words'] as $word => $w) {
                $word = (string) $word;
                if ($known[$word] ??= $is($word)) {
                    $weight += $w;
                }
            }
            if ($weight > 0) {
                $out[$i] = $weight * $quality;
            }
        }

        return $out;
    }

    /** «cambio», «cambiar» y «cambiarla»: la misma raíz con otra terminación. */
    private static function related(string $word, string $term): bool
    {
        $short = min(strlen($word), strlen($term));
        if ($short < 5 || abs(strlen($word) - strlen($term)) > 4) {
            return false;
        }

        for ($n = 0; $n < $short && $word[$n] === $term[$n]; $n++);

        return $n >= max(4, $short - 1) && array_any(self::ENDINGS, fn (string $endings): bool => preg_match($endings, substr($word, $n)) === 1 && preg_match($endings, substr($term, $n)) === 1);
    }
}
