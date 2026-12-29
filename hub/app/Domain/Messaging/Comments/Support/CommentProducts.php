<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Commerce\Feed\Support\FeedPrices;
use App\Domain\Commerce\Models\Product;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\PlusTax;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Los productos de la tienda de los que habla un comentario (0.86.0): los que nombra quien comentó o la publicación. No es la
 * búsqueda de `search_products` del agente, que recibe en pocas palabras lo que la persona busca: aquí casi siempre dicen
 * «¿precio?» y el producto está dentro del texto de la publicación, así que cuenta más una palabra que pocos productos tienen
 * («terracota») que una que tienen casi todos («galón»). Solo lee el catálogo que ya está en el hub.
 */
final class CommentProducts
{
    /** Una palabra del comentario vale por tres de la publicación. */
    private const COMMENT_WEIGHT = 3;

    private const COMMENT_WORDS = 12;

    private const POST_WORDS = 40;

    private const CANDIDATES = 200;

    /** Uno muy por debajo del mejor no es del que hablan. */
    private const CLOSE = 0.6;

    private const DETAIL_MAX = 200;

    /** Palabras de un comentario o de una publicación que no nombran un producto. */
    private const COMMON = [
        'los', 'las', 'del', 'una', 'uno', 'unos', 'unas', 'para', 'por', 'con', 'sin', 'que', 'mas', 'muy', 'tus', 'sus', 'mis', 'este', 'esta', 'estos', 'estas', 'ese',
        'esa', 'esos', 'esas', 'todo', 'toda', 'todos', 'todas', 'pero', 'como', 'cual', 'cuales', 'donde', 'cuando', 'quien', 'desde', 'hasta', 'entre', 'sobre', 'solo',
        'tambien', 'aqui', 'hola', 'buenas', 'buenos', 'dias', 'tardes', 'noches', 'favor', 'gracias', 'porfa', 'precio', 'precios', 'valor', 'cuanto', 'cuanta', 'cuantos',
        'cuesta', 'cuestan', 'costo', 'vale', 'valen', 'info', 'informacion', 'tiene', 'tienen', 'tienes', 'hay', 'quiero', 'quisiera', 'necesito', 'comprar', 'pedido',
        'pedir', 'envio', 'envios', 'hacen', 'llega', 'llego', 'llegan', 'nuevo', 'nueva', 'nuevos', 'nuevas', 'disponible', 'disponibles', 'tienda', 'compra', 'producto',
        'productos', 'color', 'colores', 'talla', 'tallas',
    ];

    /**
     * Los que mejor coinciden, cada uno con lo que se puede decir de él.
     *
     * @return list<array{name: string, text: string}>
     */
    public function find(string $workspaceId, string $comment, string $post, int $limit = 3): array
    {
        $said = self::words($comment, self::COMMENT_WORDS);
        $words = array_values(array_unique([...$said, ...self::words($post, self::POST_WORDS)]));
        $site = $words === [] ? null : self::site($workspaceId);
        if ($site === null) {
            return [];
        }
        $rows = self::catalog($site)
            ->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->orWhere('name', 'like', '%'.self::stem($word).'%');
                }
            })->orderByDesc('purchases_30d')->limit(self::CANDIDATES)
            ->get(['id', 'type', 'name', 'price', 'regular_price', 'currency', 'stock_status', 'short_description', 'description', 'specs', 'permalink', 'product_feed_id', 'plus_tax'])->all();

        $names = array_map(fn (Product $p): array => self::words((string) $p->getAttribute('name'), 20), $rows);
        $scores = array_fill_keys(array_keys($rows), 0.0);
        foreach ($words as $n => $word) {
            $with = array_keys(array_filter($names, fn (array $name): bool => array_filter($name, fn (string $part) => self::same($part, $word)) !== []));
            foreach ($with as $i) {
                // Una palabra rara dice más que una común, y un nombre dicho completo, más que uno a medias.
                $scores[$i] += ($n < count($said) ? self::COMMENT_WEIGHT : 1) / count($with) * (1 + 1 / count($names[$i]));
            }
        }
        arsort($scores);
        $best = (float) reset($scores);
        $currency = (string) ($site->currency ?: Workspace::query()->whereKey($workspaceId)->value('currency'));
        $unsure = FeedPrices::unsure($workspaceId, array_map(fn (Product $p): mixed => $p->getAttribute('product_feed_id'), $rows));

        return array_values(array_map(fn (int $i): array => self::present($rows[$i], $currency, isset($unsure[(string) $rows[$i]->getAttribute('product_feed_id')])),
            array_slice(array_keys(array_filter($scores, fn (float $s) => $s > 0 && $s >= self::CLOSE * $best)), 0, $limit)));
    }

    /** Cuántos productos publicados tiene la tienda. */
    public function count(string $workspaceId): int
    {
        $site = self::site($workspaceId);

        return $site !== null ? self::catalog($site)->count() : 0;
    }

    private static function site(string $workspaceId): ?Site
    {
        return Site::query()->where('workspace_id', $workspaceId)->mainSite()->first();
    }

    /** @return Builder<Product> los publicados, sin contar sus variaciones */
    private static function catalog(Site $site): Builder
    {
        return Product::query()->where('site_id', $site->id)->whereNull('deleted_at')->whereNull('parent_external_id')->where('status', 'publish');
    }

    /**
     * El precio (con el de antes, si está en oferta), si hay y para qué sirve. Una descripción puede llevar un precio viejo: sus
     * montos no van.
     *
     * Uno de un archivo (0.95.0) va en su moneda y, si el archivo no dice si hay, lo dice. Con un catálogo de más de tres días (`$unsure`) no va ni el
     * precio ni si hay: la respuesta es pública y nadie la revisa antes.
     *
     * @return array{name: string, text: string}
     */
    private static function present(Product $product, string $currency, bool $unsure = false): array
    {
        // La ficha llega de la tienda: sus datos sirven y una orden escondida en ellos no llega a la IA (0.87.0).
        $name = UntrustedText::line((string) $product->getAttribute('name'), 250);
        $price = (float) $product->getAttribute('price');
        $regular = (float) $product->getAttribute('regular_price');
        $file = $product->getAttribute('product_feed_id') !== null;
        $own = $file ? strtoupper((string) $product->getAttribute('currency')) : '';
        $money = fn (float $amount): string => $own === '' || $own === strtoupper($currency) ? Money::format($amount, $currency) : Money::format($amount, $own).' '.$own;
        $text = $name;
        if ($price > 0 && ! $unsure) {
            $text .= ': '.($product->getAttribute('type') === 'variable' ? 'desde ' : '').PlusTax::add($money($price), $product->plus_tax).($regular > $price ? ' (antes '.$money($regular).')' : '');
        }
        $text .= '. '.match (true) {
            $unsure => 'El precio y si hay están por confirmar: el catálogo es de hace días',
            $product->getAttribute('stock_status') === 'outofstock' => 'Agotado',
            $product->getAttribute('stock_status') === 'onbackorder' => 'Por encargo',
            $file && $product->getAttribute('stock_status') === null => 'No sabemos si hay hoy',
            default => 'Disponible',
        }.'.';
        foreach ([$product->getAttribute('short_description') ?: $product->getAttribute('description'), $product->getAttribute('specs')] as $detail) {
            $detail = trim((string) preg_replace(['/(?:US)?\$\s?\d[\d.,]*/u', '/\s+/u'], ['', ' '], UntrustedText::safe((string) $detail)));
            if ($detail !== '') {
                $text .= ' '.rtrim(Str::limit($detail, self::DETAIL_MAX), '.').'.';
            }
        }

        return ['name' => $name, 'text' => trim($text.' '.$product->getAttribute('permalink'))];
    }

    /** @return list<string> las palabras que pueden nombrar un producto, sin tildes ni repetidas */
    private static function words(string $text, int $max): array
    {
        $words = array_filter(explode(' ', CommentReplies::text((string) preg_replace('#https?://\S+|@\S+#u', ' ', $text))),
            fn (string $w) => strlen($w) >= 3 && ! in_array($w, self::COMMON, true));

        return array_slice(array_values(array_unique($words)), 0, $max);
    }

    /** La misma palabra, también en plural: «galón» y «galones». */
    private static function same(string $a, string $b): bool
    {
        return $a === $b || $a.'s' === $b || $a.'es' === $b || $b.'s' === $a || $b.'es' === $a;
    }

    /** Para buscarla en la base también en singular. */
    private static function stem(string $word): string
    {
        return strlen($word) > 4 && str_ends_with($word, 's') ? substr($word, 0, str_ends_with($word, 'es') ? -2 : -1) : $word;
    }
}
