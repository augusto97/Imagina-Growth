<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Tools\ProductReviewTools;
use App\Domain\Intelligence\Ai\Data\NumberValidation;

/**
 * Lo que una respuesta dice de las reseñas (0.87.0, inteligencia.md §6.7). Lo mira `ReplyGuard` antes que las demás cifras:
 *
 * - **La calificación solo sale de una herramienta.** «5 estrellas» no pasa si el producto tiene 4,7, aunque una reseña diga «le doy 5
 *   estrellas», otro dato traiga un 5 o la persona lo pregunte así. También vale la que escribió el negocio («hotel 4 estrellas»).
 * - **Lo que contó un comprador es su opinión.** Una cifra que solo está en una reseña («me duró 8 meses») vale si la respuesta la cuenta
 *   como de ellos, no como un dato del producto.
 * - **Una reseña no respalda** un precio, una promoción ni un enlace. Cuántas reseñas hay, tampoco un precio.
 */
final readonly class ReviewClaims
{
    /** Lo que se le pide corregir, además de quitar o cambiar la cifra. */
    public const CORRECTION = 'La calificación va tal cual la trae la herramienta, y lo que contó alguien en una reseña se dice como opinión («quienes lo compraron cuentan que…»), nunca como un dato del producto.';

    private const SCORE = '(10|\d(?:[.,]\d{1,2})?|dos|tres|cuatro|cinco)';

    /** En este orden: en «4,7 de 5 estrellas», las cinco estrellas son el máximo y no la calificación. */
    private const CLAIMS = [
        // «4,7 de 5», «4,7/5», «4 sobre 5 estrellas», «9 de 10»; «4 de 5 clientes» es otra cosa
        '/(?<![\p{L}\d.,\/])'.self::SCORE.'\s*(?:de|sobre|\/)\s*(5|cinco|10|diez)(?:[.,]0)?\b(?![.,\/]\d)(?!\s+(?:client|person|comprador|usuari))(?:\s+estrellas\b)?/iu',
        // «5 estrellas», «cinco estrellas», «5 ⭐»
        '/(?<![\p{L}\d.,\/])'.self::SCORE.'\s*(?:estrellas\b(?:\s*(?:de|sobre|\/)\s*(?:5|cinco)(?:[.,]0)?\b)?|[⭐★🌟])/iu',
        // «su calificación es de 4,7»
        '/\b(?:calificaci[oó]n|puntuaci[oó]n|puntaje|valoraci[oó]n)(?:\s+(?:promedio|general|media|total))?(?:\s+(?:es|va|est[aá]))?\s*(?:de|en|:)?\s*(\d(?:[.,]\d{1,2})?)(?!\d|[.,]\d|\s*%|\s*(?!(?:con|y|en|seg[uú]n|por|sobre)\b)\p{L})/iu',
        // «⭐⭐⭐⭐⭐»
        '/([⭐★🌟]\x{FE0F}?(?:\s*[⭐★🌟]\x{FE0F}?)+)/u',
    ];

    /** «4 de 5» solo es una calificación si la frase habla de eso: «vas en el paso 2 de 5» o «llega el 4/5», no. */
    private const ABOUT_REVIEWS = '/estrella|[⭐★🌟]|calific|puntu|puntaje|promedio|rese[ñn]a|opini|valoraci|compraron|comprador|\bles?\s+(?:dan|dieron|ponen|pusieron)\b/iu';

    /** Lo que se clasifica por estrellas sin que nadie lo reseñe: aquí la persona sí puede decir cuántas («busco un hotel 4 estrellas»). */
    private const CATEGORY = '/\b(?:hotel(?:es)?|hostal(?:es)?|resorts?|apartahotel(?:es)?|hospedajes?|alojamientos?|restaurantes?|categor[ií]a)\s+(?:\p{L}+\s+)?$/iu';

    private const WORDS = ['dos' => 2.0, 'tres' => 3.0, 'cuatro' => 4.0, 'cinco' => 5.0];

    /** Lo cuenta como dicho por otras personas. «Cuenta con 8 meses de garantía» o «rinde para 4 personas», no. */
    private const TOLD = '/\bquien(?:es)?\s+(?:ya\s+)?(?:l[oa]s?\s+)?(?:compr|us|prob|pid|tien|llev)|\b(?:l[oa]s|algun[oa]s|vari[oa]s|much[oa]s|otr[oa]s?|un[oa]?|nuestr[oa]s)\s+(?:client[ea]s?|comprador|personas?|usuari[oa]s?)\b'
        .'|\balguien\b|rese[ñn]as?\b|\bopini[oó]n|\bopinan?\b|\bcoment(?:ario|an?\b|aron|[oó]\b)|\bcuentan\b(?!\s+con\b)|\bcuenta\s+que\b|\bdicen\b|\bdijo\b|\bdijeron\b|\bmencionan?\b|\bcoinciden\b|\bdestacan\b|\bcritican\b|\bnotaron\b|\bles?\s+(?:dur|qued|rind|sirvi|sali|lleg|funcion|pareci|toc)[oói]/iu';

    /** Lo que escribió la gente en el resultado de `read_reviews`; lo demás (cuántas son, la calificación) lo contó el hub. */
    private const SAID = ['summary' => 1, 'liked' => 1, 'disliked' => 1, 'opinions' => 1];

    /**
     * @param  string  $text  la respuesta sin sus calificaciones, que ya quedaron revisadas aquí
     * @param  list<string>  $unknown  las calificaciones que nadie dio
     * @param  list<array<string, mixed>>  $facts  lo que devolvieron las herramientas, sin lo que escribió la gente en las reseñas
     * @param  list<array<string, mixed>>  $business  lo mismo sin nada de las reseñas: lo único que respalda dinero y enlaces
     * @param  list<array<string, mixed>>  $read  lo que encontró `read_reviews`: hablar de eso no es hablar de un precio sin consultarlo
     * @param  list<array<string, mixed>>  $opinions  lo que escribió la gente
     */
    private function __construct(
        public string $text,
        public array $unknown,
        public array $facts,
        public array $business,
        public array $read,
        private array $opinions,
    ) {}

    /**
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $toolCalls
     * @param  array<array-key, mixed>  $own  lo que escribió el negocio: su ficha, sus instrucciones y lo que ya se dijo en el chat
     * @param  list<string>  $customerTexts
     */
    public static function in(string $reply, array $toolCalls, array $own, array $customerTexts): self
    {
        $facts = $business = $read = $opinions = $ratings = [];
        foreach ($toolCalls as $call) {
            $output = $call['output'];
            if ($output === null || $output === []) {
                continue;
            }
            if ($call['name'] === ProductReviewTools::NAME) {
                $ratings[] = $output['rating'] ?? null;
                $facts[] = self::withoutScale(array_diff_key($output, self::SAID));
                $business[] = array_intersect_key($output, ['product_id' => 1, 'product' => 1, 'url' => 1]);
                $read[] = $output;
                $opinions[] = array_intersect_key($output, self::SAID);

                continue;
            }
            $products = is_array($output['products'] ?? null) ? $output['products'] : [];
            array_push($ratings, ...array_values(array_map(fn (mixed $p): mixed => is_array($p) ? $p['reviews']['rating'] ?? null : null, $products)));
            $each = fn (callable $with): array => $products === [] ? $output : ['products' => array_map(fn (mixed $p): mixed => is_array($p) ? $with($p) : $p, $products)] + $output;
            $facts[] = $each(fn (array $p): array => is_array($p['reviews'] ?? null) ? ['reviews' => self::withoutScale($p['reviews'])] + $p : $p);
            $business[] = $each(fn (array $p): array => array_diff_key($p, ['reviews' => 1]));
        }
        $ratings = array_map(fn (string $r): float => self::value((string) strtok($r, ' ')), array_values(array_filter($ratings, is_string(...))));

        // Lo que el negocio dice de sí mismo («hotel 4 estrellas») o ya le dijo. La persona no pone la calificación: solo la categoría.
        $backed = [];
        array_walk_recursive($own, self::collect($backed));
        array_walk_recursive($business, self::collect($backed));
        $asked = [];
        array_walk_recursive($customerTexts, self::collect($asked, true));
        $unknown = [];
        $text = self::each($reply, function (string $claim, string $raw, bool $category) use ($ratings, $backed, $asked, &$unknown): string {
            // Cinco estrellas dibujadas son un 4,7 redondeado, como en cualquier tienda; escritas, no.
            $given = array_map(fn (float $r): string => mb_substr_count($claim, '*') === 1 ? round($r).'*' : (string) $r, $ratings);
            if (! in_array($claim, [...$given, ...$backed, ...($category ? $asked : [])], true)) {
                $unknown[] = $raw;
            }

            return ' ';
        });
        // «Le ponen 4,7»: la misma cifra sin decir de cuánto. Con el signo o la moneda ya es un precio.
        foreach (array_unique($ratings, SORT_REGULAR) as $rating) {
            if (floor($rating) !== $rating) {
                $text = (string) preg_replace('/(?<![\d.,$\p{L}])(?<!\$\s)'.str_replace('.', '[.,]', (string) $rating).'(?!\d|[.,]\d|\s?(?:%|(?:mil|millones|pesos|d[oó]lares|usd|cop|mxn)\b))/iu', ' ', $text);
            }
        }

        return new self($text, array_values(array_unique($unknown)), $facts, $business, $read, $opinions);
    }

    /**
     * Las cifras de la respuesta. Lo que cuenta como dicho por otros se compara también con lo que dicen las reseñas; lo que afirma, no.
     *
     * @param  callable(string, list<array<string, mixed>>): NumberValidation  $exact  un texto contra los hechos del turno más estos
     * @return array{unknown: list<string>, checked: int, reviews: list<string>} `reviews`: la calificación que nadie dio y lo que solo dijo un comprador y aquí se afirma
     */
    public function figures(callable $exact): array
    {
        [$stated, $told] = $this->opinions === [] ? [$this->text, ''] : self::split($this->text);
        $facts = $exact($stated, []);
        $opinions = $told === '' ? new NumberValidation([], []) : $exact($told, $this->opinions);
        $asFact = $facts->unknown === [] || $this->opinions === [] ? [] : array_values(array_diff($facts->unknown, $exact($stated, $this->opinions)->unknown));

        return ['unknown' => array_values(array_unique([...$this->unknown, ...$facts->unknown, ...$opinions->unknown])), 'checked' => count($facts->checked) + count($opinions->checked), 'reviews' => [...$this->unknown, ...$asFact]];
    }

    /**
     * Lo que la respuesta afirma y lo que cuenta como dicho por quienes compraron: desde la frase que lo dice hasta el fin del párrafo, o de
     * la lista que presenta («Esto cuentan quienes la compraron:»).
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $text): array
    {
        $parts = [[], []];
        $told = false;
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $paragraph) {
            foreach (preg_split('/(?<=[.!?…])\s+|\n+/u', $paragraph) ?: [] as $sentence) {
                $told = $told || preg_match(self::TOLD, $sentence) === 1;
                $parts[(int) $told][] = $sentence;
            }
            $told = $told && str_ends_with(rtrim($paragraph), ':');
        }

        return [implode("\n", $parts[0]), implode("\n", $parts[1])];
    }

    /**
     * «4,7 de 5» como «4,7»: el 5 es de cuánto y no respalda un «3 de cada 5 clientes».
     *
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function withoutScale(array $given): array
    {
        return is_string($given['rating'] ?? null) ? ['rating' => (string) strtok($given['rating'], ' ')] + $given : $given;
    }

    /**
     * Junta en `$found` las calificaciones de cada texto; con `$categories`, solo las de una categoría («hotel 4 estrellas»).
     *
     * @param  list<string>  $found
     */
    private static function collect(array &$found, bool $categories = false): \Closure
    {
        return function (mixed $text) use (&$found, $categories): void {
            if (! is_string($text)) {
                return;
            }
            self::each($text, function (string $claim, string $raw, bool $category) use (&$found, $categories): string {
                if ($category || ! $categories) {
                    $found[] = $claim;
                }

                return ' ';
            });
        };
    }

    /**
     * El texto con cada calificación cambiada por lo que responda `$with`: recibe la cifra («4.7», «9/10» si no es de 5, «5*» si son
     * estrellas dibujadas), cómo la escribieron y si es una categoría.
     *
     * @param  callable(string, string, bool): string  $with
     */
    private static function each(string $text, callable $with): string
    {
        foreach (self::CLAIMS as $pattern) {
            $text = (string) preg_replace_callback($pattern, function (array $m) use ($text, $with): string {
                [$raw, $at] = $m[0];
                $drawn = preg_match_all('/[⭐★🌟]/u', $m[1][0]);
                if ($drawn > 0) {
                    return $with($drawn.'*', trim($raw), false);
                }
                $value = self::value($m[1][0]);
                $of = in_array(mb_strtolower($m[2][0] ?? ''), ['10', 'diez'], true) ? 10 : 5;
                if ($value > $of || (floor($value) === $value && ! self::isRating($text, $raw, $at))) {
                    return $raw;
                }

                return $with($value.($of === 10 ? '/10' : ''), trim($raw), preg_match(self::CATEGORY, substr($text, 0, $at)) === 1);
            }, $text, flags: PREG_OFFSET_CAPTURE);
        }

        return $text;
    }

    /** ¿La frase donde está habla de una calificación? */
    private static function isRating(string $text, string $raw, int $at): bool
    {
        $before = preg_split('/[.!?…]\s|\n/u', substr($text, 0, $at)) ?: [];
        $after = preg_split('/[.!?…](?:\s|$)|\n/u', substr($text, $at + strlen($raw)), 2) ?: [];

        return preg_match(self::ABOUT_REVIEWS, end($before).$raw.($after[0] ?? '')) === 1;
    }

    private static function value(string $score): float
    {
        return self::WORDS[mb_strtolower($score)] ?? (float) str_replace(',', '.', $score);
    }
}
