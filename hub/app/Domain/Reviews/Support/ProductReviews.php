<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Commerce\Models\Product;
use App\Domain\Intelligence\Ai\Agent\Support\HiddenOrders;
use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Reviews\Actions\RefreshProductReviewSummaries;
use App\Domain\Reviews\Models\ProductReviewSummary;
use App\Domain\Reviews\Models\Review;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Lo que dicen las reseñas publicadas, para el agente con IA (0.87.0, inteligencia.md §6.7):
 *
 * - `ratings`: la calificación y cuántas son de cada producto de una lista, en **una sola consulta**.
 * - `about`: el detalle de un producto, o del negocio en general: la calificación, el resumen que ya estaba escrito y hasta `PHRASES`
 *   frases que hablen de lo que se pregunta, una por reseña, con lo que critican si alguien lo critica.
 *
 * Solo las publicadas, de ese negocio y de esa web, y nunca quién las escribió. No depende de «Resumen con IA en la ficha»
 * (`storefront.ai_summary`): eso es lo que se muestra en la tienda. Todo texto de una reseña sale por `said()`.
 */
final class ProductReviews
{
    /** Desde cuántas se dice un promedio: con menos, una sola persona lo mueve entero. */
    public const MIN = RefreshProductReviewSummaries::MIN_REVIEWS;

    public const PHRASES = 5;

    /** Cuántas van cuando ninguna habla de lo que se pregunta. */
    private const OTHERS = 3;

    private const PHRASE_MAX = 220;

    /** Las más recientes con texto, donde se busca lo que preguntan. */
    private const READ = 200;

    /** Por debajo de esto, quien pregunta merece saber que no a todos les fue bien. */
    private const REGULAR = 3.5;

    /** Lo que quiere saber quien pregunta por el negocio y no dice un tema. */
    private const TRUST = 'confianza confiable cumplidos serios recomendados atención servicio entrega envío llegó';

    /** Firmas que no son un nombre: «Cliente feliz» se queda como está. */
    private const NOBODY = ['cliente', 'clienta', 'comprador', 'compradora', 'usuario', 'usuaria', 'invitado', 'invitada', 'anonimo', 'anonima'];

    /** Terminaciones que se quitan para que «duración», «dura» y «duró» sean la misma palabra (sin tildes y en singular). */
    private const ENDINGS = '/(?:amiento|imiento|acion|icion|mente|encia|ancia|anza|ando|aron|ieron|aban|ador|edor|ados?|ado|ada|ido|ida|abl|ibl|ent|ant|ito|ita|aba|ar|er|ir|an|en|a|o|e)$/';

    /** ¿Tiene alguna que el agente pueda contar? Con las reseñas fuera del plan, no. */
    public static function any(Workspace $workspace, Site $site): bool
    {
        return app(Entitlements::class)->allows($workspace, 'reviews') && self::published($workspace, $site)->exists();
    }

    /**
     * La calificación de unos productos, desde `MIN` reseñas.
     *
     * @param  list<string>  $externalIds
     * @return array<array-key, array{rating: string, count: int}> por `external_id`
     */
    public static function ratings(Workspace $workspace, Site $site, array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }
        $rows = self::published($workspace, $site)->whereIn('external_product_id', array_slice($externalIds, 0, 20))
            ->groupBy('external_product_id')->havingRaw('COUNT(*) >= ?', [self::MIN])
            ->selectRaw('external_product_id, AVG(rating) AS average, COUNT(*) AS total')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->getAttribute('external_product_id')] = ['rating' => self::rating((float) $row->getAttribute('average')), 'count' => (int) $row->getAttribute('total')];
        }

        return $out;
    }

    /**
     * Lo que dicen de un producto (también con el id de una de sus variaciones) o, sin producto, del negocio y todo lo que vende.
     *
     * @param  string  $about  lo que quiere saber, con palabras sueltas («talla horma ajustado»); vacío, una idea general
     * @return array<string, mixed>
     */
    public static function about(Workspace $workspace, Site $site, ?string $externalId, string $about): array
    {
        $product = $externalId !== null ? self::product($site, $externalId) : null;
        if ($product !== null && ($product->getAttribute('deleted_at') !== null || $product->getAttribute('status') !== 'publish')) {
            return ['found' => false, 'note' => 'Ese producto ya no está a la venta.'];
        }
        $id = $product !== null ? (string) $product->external_id : $externalId;
        $reviews = fn (): Builder => self::published($workspace, $site)->when($id !== null, fn (Builder $q) => $q->where('external_product_id', $id));
        $totals = $reviews()->selectRaw('COUNT(*) AS total, AVG(rating) AS average')->first();
        $count = (int) $totals?->getAttribute('total');
        if ($count === 0) {
            return ['found' => false, 'note' => 'Todavía no tiene reseñas publicadas. Si preguntan, dilo con naturalidad y ayúdale con lo que dice la ficha.'];
        }
        $average = (float) $totals?->getAttribute('average');

        $roots = self::roots(KnowledgeText::terms($about !== '' || $id !== null ? $about : self::TRUST));
        [$told, $topic, $orders] = self::opinions($reviews(), $roots);
        if ($orders !== []) {
            // A quien administra el agente le llega el aviso, una vez por producto.
            $from = $product ?? self::product($site, (string) $orders[0]['product']);
            HiddenOrders::found($workspace->id, ['type' => 'review', 'ref' => $site->id.':'.$orders[0]['product'], 'name' => (string) $from?->name,
                'url' => $from?->getAttribute('permalink'), 'text' => $orders[0]['text']]);
        }
        $notes = array_values(array_filter([
            match (true) {
                $told === [] => 'Solo dejaron la calificación, sin comentarios.',
                $about !== '' && $topic === 0 => 'Ninguna reseña habla de eso: dilo así y no lo deduzcas de las demás.',
                $about !== '' && $topic === 1 && $count >= self::MIN => 'De eso habla una sola persona: cuéntalo así.',
                default => null,
            },
            $count < self::MIN ? 'Son muy pocas: cuéntalo como lo que dijo quien la escribió, no como lo que opina la mayoría.' : null,
            $count >= self::MIN && $average < self::REGULAR ? 'La calificación es regular: si preguntan, dilo con honestidad y cuenta también lo que critican.' : null,
        ]));

        return array_filter([
            'found' => true,
            'product_id' => $id,
            'product' => $product !== null ? (string) $product->name : null,
            'of' => $id === null ? 'el negocio y lo que vende' : null,
            'url' => $product?->getAttribute('permalink'),
            'rating' => $count >= self::MIN ? self::rating($average) : null,
            'count' => $count,
            ...($id !== null ? self::summary($site, $id, $count, $average) : []),
            'opinions' => $told,
            'note' => implode(' ', $notes),
        ], fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * **El único lugar** por donde pasa el texto de una reseña camino a la IA: lo escribió un desconocido. El título y el texto llegan
     * juntos y enteros porque el limpiador común de textos ajenos (`UntrustedText`, docs/diseno/agente-pregunta-equipo.md §7) va aquí,
     * antes de partirlos: después solo se cuentan las frases que hablan de lo que se pregunta, y de una orden escondida podría quedar
     * la segunda frase sin la primera, que es la que la delata. La que le habla a la IA no se cuenta, ni en pedazos.
     *
     * @param  list<string>  $orders  la orden que traiga
     * @return array{0: list<string>, 1: list<string>} las frases del título, cada una con su punto, y las del texto
     */
    private static function said(string $title, string $body, string $author, array &$orders = []): array
    {
        UntrustedText::safe($title."\n".$body, $orders);
        if ($orders !== []) {
            return [[], []];
        }

        return [
            array_map(fn (string $s): string => preg_match('/[.!?…]$/u', $s) === 1 ? $s : $s.'.', self::sentences($title, $author)),
            self::sentences($body, $author),
        ];
    }

    /**
     * Las frases que quedan de una reseña o de su resumen: en texto plano, sin el nombre con que la firmó y sin las que mandan a otra
     * parte (un enlace, un correo, un teléfono, una cuenta).
     *
     * @return list<string>
     */
    private static function sentences(string $text, string $author = ''): array
    {
        $text = UntrustedText::safe($text); // antes de buscar enlaces: una letra que no se ve los parte
        $out = [];
        foreach (preg_split('/(?<=[.!?…])\s+|\n+/u', self::unsigned(ProductQa::plain($text, 4000), $author)) ?: [] as $sentence) {
            $sentence = trim((string) preg_replace('/\s+/u', ' ', $sentence));
            $elsewhere = LinkGuard::links($sentence) !== [] || PiiScrubber::scrub($sentence) !== $sentence || preg_match('/(?<![\p{L}\d.])@[\w.]{2,}/u', $sentence) === 1;
            if (! $elsewhere && preg_match('/[\p{L}\d]/u', $sentence) === 1) {
                $out[] = $sentence;
            }
        }

        return $out;
    }

    /** Sin el nombre de quien firma («Camila T.»): escrito como nombre en cualquier parte, o como sea después de «soy» o «atentamente». */
    private static function unsigned(string $text, string $author): string
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}]+/u', $author) ?: [], fn (string $w): bool => $w !== ''));
        if ($words === [] || in_array(Str::lower(Str::ascii($words[0])), self::NOBODY, true)) {
            return $text;
        }
        foreach ($words as $i => $word) {
            if (mb_strlen($word) < 3) {
                continue; // la inicial del apellido: va con el nombre
            }
            // Con el apellido completo si la reseña lo dice: firma «Camila T.» y escribe «soy Camila Torres».
            $initial = Str::upper(mb_substr($words[$i + 1] ?? '', 0, 1));
            $last = $initial !== '' ? '(?:\s+'.$initial.'\p{L}*\.?)?' : '';
            $name = preg_quote(Str::title($word), '/').'|'.preg_quote(Str::upper($word), '/');
            $text = (string) preg_replace('/(?<!\p{L})(?:'.$name.')(?!\p{L})'.$last.'/u', '', $text);
            $text = (string) preg_replace('/\b((?:soy|me llamo|mi nombre es|atte|att|atentamente)[\s.,:-]+)(?:'.$name.')(?!\p{L})'.$last.'/iu', '$1', $text);
        }

        return $text;
    }

    /** @return Builder<Review> */
    private static function published(Workspace $workspace, Site $site): Builder
    {
        return Review::query()->where('workspace_id', $workspace->id)->where('site_id', $site->id)->where('status', 'published');
    }

    /** El producto de ese id en el catálogo; si es una variación, el producto: las reseñas son de él. */
    private static function product(Site $site, string $externalId): ?Product
    {
        $find = fn (string $id): ?Product => Product::query()->where('site_id', $site->id)->where('external_id', $id)
            ->first(['id', 'external_id', 'parent_external_id', 'name', 'permalink', 'status', 'deleted_at']);
        $row = $find($externalId);
        $parent = (string) $row?->getAttribute('parent_external_id');

        return $parent !== '' ? $find($parent) ?? $row : $row;
    }

    /** «4,7 de 5», como se escribe en el país del negocio y con el mismo redondeo que ve la gente en la tienda. */
    private static function rating(float $average): string
    {
        $average = round($average, 1);

        return NumberStyle::format($average, floor($average) === $average ? 0 : 1).' de 5';
    }

    /**
     * Lo que ya se había resumido (`RefreshProductReviewSummaries`), si todavía describe lo que hay: con reseñas nuevas que cambian el
     * promedio, o muchas más que entonces, ya no.
     *
     * @return array{summary?: string, liked?: list<string>, disliked?: list<string>}
     */
    private static function summary(Site $site, string $externalId, int $count, float $average): array
    {
        $saved = ProductReviewSummary::query()->where('site_id', $site->id)->where('external_product_id', $externalId)->first();
        if ($saved === null || abs($count - $saved->reviews_count) > max(2, 0.3 * $count) || abs($average - (float) $saved->average) > 0.4) {
            return [];
        }
        $points = fn (?array $list): array => array_values(array_filter(array_map(fn (mixed $p): string => implode(' ', self::sentences((string) $p)), $list ?? [])));

        return ['summary' => implode(' ', self::sentences($saved->summary)), 'liked' => $points($saved->positives), 'disliked' => $points($saved->negatives)];
    }

    /**
     * @param  Builder<Review>  $reviews
     * @param  list<string>  $roots  lo que se pregunta
     * @return array{0: list<array{text: string, tone: string}>, 1: int, 2: list<array{product: string|null, text: string}>} las frases, cuántas
     *                                                                                                                       reseñas hablan de lo que se pregunta y las órdenes escondidas
     */
    private static function opinions(Builder $reviews, array $roots): array
    {
        $rows = $reviews->where(fn (Builder $q) => $q->where('body', '!=', '')->orWhere('title', '!=', ''))
            ->orderByDesc('published_at')->orderByDesc('id')->limit(self::READ)->get(['id', 'external_product_id', 'rating', 'title', 'body', 'author_name']);
        $hidden = [];
        $topic = [];
        $others = [];
        foreach ($rows as $row) {
            $orders = [];
            [$title, $body] = self::said((string) $row->title, (string) $row->body, (string) $row->author_name, $orders);
            if ($orders !== []) {
                $hidden[] = ['product' => $row->external_product_id, 'text' => $orders[0]];
            }
            $sentences = [...$title, ...$body];
            if ($sentences === []) {
                continue;
            }
            $hits = array_map(fn (string $s): int => count(array_intersect($roots, self::rootsIn($s))), $sentences);
            $score = array_sum($hits);
            // De una reseña larga, solo lo que habla de lo que se pregunta. Si lo dice el título («Muy lavable»), con lo que sigue.
            if ($score > 0 && array_sum(array_slice($hits, count($title))) === 0 && isset($hits[count($title)])) {
                $hits[count($title)] = 1;
            }
            $said = $score > 0 ? array_values(array_filter($sentences, fn (int $i): bool => $hits[$i] > 0, ARRAY_FILTER_USE_KEY)) : $sentences;
            $text = self::clip(implode(' ', $said), $score > 0 ? $roots : []);
            // Dos personas que escribieron lo mismo («Excelente») cuentan una vez.
            $key = KnowledgeText::normalize($text);
            if ($score > 0) {
                $topic[$key] ??= ['text' => $text, 'rating' => (int) $row->rating, 'score' => $score];
            } else {
                $others[$key] ??= ['text' => $text, 'rating' => (int) $row->rating, 'score' => (int) (KnowledgeText::wordCount($text) > 3)];
            }
        }
        $picked = $topic !== [] ? self::pick(array_values($topic), self::PHRASES) : self::pick(array_values($others), $roots === [] ? self::PHRASES : self::OTHERS);

        return [array_map(fn (array $o): array => ['text' => $o['text'], 'tone' => match (true) {
            $o['rating'] >= 4 => 'favorable',
            $o['rating'] === 3 => 'a medias',
            default => 'crítica',
        }], $picked), count($topic), $hidden];
    }

    /**
     * Las que más hablan de lo que se pregunta (sin una pregunta, las que dicen algo más que «Excelente») y, entre iguales, las más
     * recientes. Si hay a favor y en contra, van de las dos.
     *
     * @param  list<array{text: string, rating: int, score: int}>  $told
     * @return list<array{text: string, rating: int, score: int}>
     */
    private static function pick(array $told, int $max): array
    {
        usort($told, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $picked = array_slice($told, 0, $max);
        foreach ([fn (array $o): bool => $o['rating'] <= 3, fn (array $o): bool => $o['rating'] > 3] as $side) {
            $missing = array_values(array_filter(array_slice($told, $max), $side));
            if ($missing !== [] && array_filter($picked, $side) === []) {
                $picked[$max - 1] = $missing[0];
            }
        }

        return array_values($picked);
    }

    /**
     * Recortado sin partir una palabra. Si lo que se pregunta está más adelante (hay quien escribe todo sin un punto), empieza cerca de ahí.
     *
     * @param  list<string>  $roots
     */
    private static function clip(string $text, array $roots): string
    {
        if (mb_strlen($text) <= self::PHRASE_MAX) {
            return $text;
        }
        $start = 0;
        if ($roots !== [] && preg_match_all('/[\p{L}\d]+/u', $text, $words, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($words[0] as [$word, $byte]) {
                if (array_intersect($roots, self::rootsIn($word)) !== []) {
                    $at = mb_strlen(substr($text, 0, $byte));
                    $start = $at + 60 > self::PHRASE_MAX ? $at - 80 : 0;
                    break;
                }
            }
        }
        $cut = mb_substr($text, $start, self::PHRASE_MAX);
        $cut = $start > 0 ? '…'.preg_replace('/^\S*\s+/u', '', $cut) : $cut;

        return $start + self::PHRASE_MAX >= mb_strlen($text) ? $cut : rtrim((string) preg_replace('/\s+\S*$/u', '', $cut), ' ,;:.').'…';
    }

    /** @return list<string> */
    private static function rootsIn(string $text): array
    {
        return self::roots(explode(' ', KnowledgeText::normalize($text)));
    }

    /**
     * Palabras ya sin tildes y en singular, sin su terminación: «duración», «dura» y «duró» quedan iguales. No es un lematizador: solo
     * decide qué frases van primero.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function roots(array $words): array
    {
        $roots = array_map(function (string $word): string {
            if (strlen($word) <= 3) {
                return $word.'.'; // entera: «sol» no es «sola»
            }
            $root = (string) preg_replace(self::ENDINGS, '', $word);
            $root = strlen($root) >= 3 ? $root : $word;

            return strlen($root) > 3 ? rtrim($root, 'i') : $root;
        }, $words);

        return array_values(array_unique($roots));
    }
}
