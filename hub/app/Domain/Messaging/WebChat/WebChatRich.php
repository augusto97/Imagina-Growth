<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Commerce\Feed\Support\FeedPrices;
use App\Domain\Commerce\Feed\Support\LinkedProducts;
use App\Domain\Commerce\Models\Product;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\TrackedLink;
use App\Domain\Messaging\Support\ContactLinkToken;
use App\Domain\Messaging\Support\NumberedOptions;
use Illuminate\Support\Collection;

/**
 * Lo que el chat de la web pinta además del texto (0.26.0, docs/diseno/chat-web.md §7.3):
 *
 * - **Opciones para tocar:** un saliente con opciones (agenda, calificación, confirmar una acción) guarda el texto
 *   numerado y `payload.options` (NumberedOptions). Al navegador va el texto sin la lista ni el «Responde con el número»
 *   y las opciones aparte; tocar una envía su título, que `NumberedOptions::match` traduce como siempre.
 * - **Tarjetas:** los enlaces de un saliente (ya rastreados, `/c/{código}`) que llevan a un producto del catálogo
 *   sincronizado salen como tarjeta con la foto, el nombre, el precio y si está agotado; el enlace para comprar o pagar
 *   (`payload.sell`) sale como tarjeta «Tu carrito está listo». La URL de la tarjeta es la misma rastreada del texto:
 *   el clic se cuenta y atribuye igual.
 */
final class WebChatRich
{
    /** Tarjetas por mensaje como máximo. */
    public const MAX_CARDS = 3;

    /**
     * El texto sin la lista numerada y las opciones para tocar (`[]` si el mensaje no trae opciones).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: list<array{n: int, title: string}>}
     */
    public static function options(array $payload, string $text): array
    {
        $options = NumberedOptions::fromPayload($payload);
        if ($options === []) {
            return [$text, []];
        }
        $lines = preg_split('/\R/u', $text) ?: [$text];
        $first = $options[0]['n'].'. '.$options[0]['title'];
        foreach ($lines as $i => $line) {
            if (trim($line) === $first) {
                $text = trim(implode("\n", array_slice($lines, 0, $i)));
                break;
            }
        }

        return [$text, array_map(fn (array $o) => ['n' => $o['n'], 'title' => $o['title']], $options)];
    }

    /**
     * Las tarjetas de cada saliente, en lote (una consulta para los enlaces y otra para los productos).
     *
     * @param  Collection<int, Message>  $messages
     * @return array<string, list<array<string, mixed>>> id del mensaje → tarjetas
     */
    public static function cards(string $workspaceId, Collection $messages): array
    {
        $out = $messages->filter(fn (Message $m) => $m->direction === 'out');
        if ($out->isEmpty()) {
            return [];
        }
        $base = ContactLinkToken::base();
        $links = TrackedLink::query()->where('workspace_id', $workspaceId)->whereIn('message_id', $out->pluck('id')->all())->get(['code', 'message_id', 'url']);
        $byCode = $links->keyBy('code');
        $permalinks = [];
        foreach ($links as $link) {
            foreach (self::variants((string) $link->url) as $v) {
                $permalinks[$v] = true;
            }
        }
        // Los de un archivo (0.95.0) se buscan aparte: por su página, con su talla y sin un precio de hace días.
        $fromFile = LinkedProducts::find($workspaceId, array_values(array_unique($links->pluck('url')->all())));
        $products = $permalinks === [] ? collect() : Product::query()->where('workspace_id', $workspaceId)->whereNull('deleted_at')->whereNull('parent_external_id')
            ->where('status', 'publish')->whereNull('product_feed_id')->whereIn('permalink', array_keys($permalinks))
            ->get(['permalink', 'name', 'image_url', 'price', 'regular_price', 'sale_price', 'currency', 'stock_status', 'plus_tax']);
        $byPermalink = [];
        foreach ($products as $p) {
            foreach (self::variants((string) $p->permalink) as $v) {
                $byPermalink[$v] ??= $p;
            }
        }

        $cards = [];
        foreach ($out as $m) {
            $payload = (array) ($m->payload ?? []);
            $text = is_string($payload['text'] ?? null) ? $payload['text'] : '';
            preg_match_all('#https?://[^\s<>"\')\]]+#i', $text, $found);
            $sell = is_array($payload['sell'] ?? null) ? (string) ($payload['sell']['kind'] ?? '') : '';
            // La tarjeta del enlace para comprar o pagar: «cart», o «payment» también para un pago pendiente. Una sola.
            $sellCard = match ($sell) {
                'cart' => 'cart',
                'payment', 'pending_payment' => 'payment',
                default => null,
            };
            $list = [];
            foreach (array_unique($found[0]) as $url) {
                $url = rtrim($url, '.,;:!?');
                $code = str_starts_with($url, $base.'/c/') ? substr($url, strlen($base) + 3) : null;
                $target = $code !== null && isset($byCode[$code]) ? (string) $byCode[$code]->url : $url;
                $product = null;
                foreach (self::variants($target) as $v) {
                    $product ??= $byPermalink[$v] ?? null;
                }
                if ($product === null && isset($fromFile[$target])) {
                    $list[] = self::fromFile($url, $fromFile[$target]['product'], $fromFile[$target]['unsure']);
                } elseif ($product !== null) {
                    $sale = $product->sale_price !== null && (float) $product->sale_price > 0 && (float) $product->sale_price < (float) ($product->regular_price ?? 0);
                    $list[] = array_filter([
                        'kind' => 'product',
                        'url' => $url,
                        'title' => mb_substr((string) $product->name, 0, 120),
                        'image' => is_string($product->image_url) && preg_match('#^https://#i', $product->image_url) === 1 ? $product->image_url : null,
                        'price' => (string) $product->price,
                        'regular_price' => $sale ? (string) $product->regular_price : null,
                        'plus_tax' => $product->plus_tax ? true : null,
                        'currency' => $product->currency !== null ? (string) $product->currency : null,
                        'out_of_stock' => $product->stock_status === 'outofstock' ? true : null,
                    ], fn ($v) => $v !== null);
                } elseif ($sellCard !== null && ! in_array($sellCard, array_column($list, 'kind'), true)) {
                    // El enlace para comprar o pagar que armó el agente o el equipo.
                    $list[] = ['kind' => $sellCard, 'url' => $url];
                }
                if (count($list) >= self::MAX_CARDS) {
                    break;
                }
            }
            if ($list !== []) {
                $cards[$m->id] = $list;
            }
        }

        return $cards;
    }

    /**
     * La tarjeta de un producto de un archivo (0.95.0): sin precio si el archivo no lo trae y, si su dato es de hace días, sin precio ni si hay.
     *
     * @return array<string, mixed>
     */
    private static function fromFile(string $url, Product $product, bool $unsure): array
    {
        [$price, $regular] = [FeedPrices::shown($product->getAttribute('price'), $unsure), FeedPrices::shown($product->getAttribute('regular_price'), $unsure)];
        $image = $product->getAttribute('image_url');

        return array_filter([
            'kind' => 'product',
            'url' => $url,
            'title' => mb_substr((string) $product->getAttribute('name'), 0, 120),
            'image' => is_string($image) && preg_match('#^https://#i', $image) === 1 ? $image : null,
            'price' => $price,
            'regular_price' => $price !== null && $regular !== null && (float) $regular > (float) $price ? $regular : null,
            'plus_tax' => $price !== null && $product->plus_tax ? true : null,
            'currency' => $product->getAttribute('currency'),
            'out_of_stock' => ! $unsure && $product->getAttribute('stock_status') === 'outofstock' ? true : null,
        ], fn ($v) => $v !== null);
    }

    /** @return list<string> la URL sin consulta ni fragmento, con y sin la barra final, en http y https */
    private static function variants(string $url): array
    {
        $clean = (string) preg_replace('/[?#].*$/', '', trim($url));
        if ($clean === '' || preg_match('#^https?://#i', $clean) !== 1) {
            return [];
        }
        $bare = rtrim($clean, '/');
        $https = (string) preg_replace('#^http://#i', 'https://', $bare);

        return array_values(array_unique([$clean, $bare, $bare.'/', $https, $https.'/']));
    }
}
