<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Reviews\Actions\RewardReview;
use App\Domain\Reviews\Models\Review;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;
use XMLWriter;

/**
 * El XML de «Product Reviews» de Google, versión 2.4 (la única que acepta Google), para Merchant Center:
 * https://developers.google.com/product-review-feeds/schema y el XSD
 * http://www.google.com/shopping/reviews/schema/product/2.4/product_reviews.xsd (revisados el 2026-12-15).
 *
 * - Google toma cada descarga como el feed completo (lo que falta se borra): van todas las reseñas publicadas de
 *   productos publicados, sin tope de fechas, por lotes de `CHUNK`.
 * - El orden de los elementos es el de la secuencia del XSD: `review_id`, `reviewer`, `review_timestamp`, `title`,
 *   `content`, `review_url`, `reviewer_images`, `ratings`, `products`, `is_verified_purchase`, `is_incentivized_review`,
 *   `collection_method`.
 * - Sin datos personales: el autor como se publica en la tienda («Ana R.», o «Cliente» anónimo), sin `reviewer_id` ni
 *   `transaction_id`, y el título y el texto sin correos ni teléfonos (`PiiScrubber`). Fotos solo si son públicas (las
 *   de una reseña publicada se sirven en /r/m/…, o la URL de origen de una importada); los videos no van.
 * - `content` es obligatorio: una reseña sin texto ni título no va. `review_url` es la ficha del producto (`group`).
 * - Identificadores para emparejar: `gtin` (si la tienda lo tiene, v15), `sku` y `brand`.
 * - `is_incentivized_review` es `true` si la reseña ganó puntos (`RewardReview`, libro de puntos); si no, no se dice.
 * - `collection_method`: `post_fulfillment` si llegó por la solicitud después del pedido, `unsolicited` si la escribió
 *   sola («Escribir reseña»); las importadas y las de WooCommerce no lo dicen.
 */
final class GoogleReviewsFeedXml
{
    public const SCHEMA_URL = 'http://www.google.com/shopping/reviews/schema/product/2.4/product_reviews.xsd';

    public const CHUNK = 500;

    /** Reseñas publicadas de productos publicados con texto y ficha (lo que va en el feed). */
    public static function base(string $workspaceId): Builder
    {
        return DB::table('reviews as r')
            ->join('products as p', function (JoinClause $j): void {
                $j->on('p.site_id', '=', 'r.site_id')->on('p.external_id', '=', 'r.external_product_id');
            })
            ->where('r.workspace_id', $workspaceId)->where('p.workspace_id', $workspaceId)
            ->where('r.status', 'published')->whereNotNull('r.external_product_id')
            ->whereNull('p.deleted_at')->where('p.status', 'publish')
            ->where('p.permalink', 'like', 'http%')
            ->where(fn (Builder $q) => $q->where('r.body', '!=', '')->orWhere('r.title', '!=', ''));
    }

    /**
     * Escribe el feed por partes en `$out` (la respuesta lo manda mientras lo escribe).
     *
     * @param  callable(string): void  $out
     */
    public function write(Workspace $workspace, callable $out): void
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttribute('xmlns:vc', 'http://www.w3.org/2007/XMLSchema-versioning');
        $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $xml->writeAttribute('xsi:noNamespaceSchemaLocation', self::SCHEMA_URL);
        $xml->writeElement('version', '2.4');
        $xml->startElement('publisher');
        $xml->writeElement('name', self::text(trim(BusinessProfile::for($workspace)['name']) ?: (string) $workspace->name) ?: 'Tienda');
        $xml->endElement();
        $out(self::flush($xml));

        $open = false;
        self::base($workspace->id)
            ->select(['r.id', 'r.rating', 'r.title', 'r.body', 'r.author_name', 'r.verified_buyer', 'r.source', 'r.media', 'r.published_at', 'r.created_at',
                'p.name as product_name', 'p.permalink', 'p.sku', 'p.brand', 'p.gtin'])
            ->chunkById(self::CHUNK, function ($rows) use ($xml, $out, $workspace, &$open): void {
                $incentivized = DB::table('loyalty_ledger')->where('workspace_id', $workspace->id)->where('ref_type', RewardReview::REF_TYPE)
                    ->whereIn('ref_id', $rows->map(fn ($r) => Review::ID_PREFIX.'_'.$r->id)->all())
                    ->where('delta', '>', 0)->where('status', '!=', 'reversed')->pluck('ref_id')->flip();
                foreach ($rows as $row) {
                    if (! $open) {
                        // `<reviews>` solo con al menos una reseña: el XSD pide una o más dentro.
                        $xml->startElement('reviews');
                        $open = true;
                    }
                    $this->review($xml, $row, $incentivized->has(Review::ID_PREFIX.'_'.$row->id));
                }
                $out(self::flush($xml));
            }, 'r.id', 'id');

        if ($open) {
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endDocument();
        $out(self::flush($xml));
    }

    private function review(XMLWriter $xml, stdClass $row, bool $incentivized): void
    {
        $title = self::text(PiiScrubber::scrub((string) ($row->title ?? '')));
        $body = self::text(PiiScrubber::scrub((string) ($row->body ?? '')));
        $content = $body !== '' ? $body : $title;
        if ($content === '') {
            return;
        }
        $url = (string) $row->permalink;
        $at = CarbonImmutable::parse((string) ($row->published_at ?? $row->created_at), 'UTC');
        $author = self::text((string) ($row->author_name ?? ''));

        $xml->startElement('review');
        $xml->writeElement('review_id', Review::ID_PREFIX.'_'.$row->id);
        $xml->startElement('reviewer');
        $xml->startElement('name');
        if ($author === '') {
            $xml->writeAttribute('is_anonymous', 'true');
        }
        $xml->text($author !== '' ? $author : __('Cliente'));
        $xml->endElement();
        $xml->endElement();
        $xml->writeElement('review_timestamp', $at->toIso8601ZuluString());
        if ($title !== '' && $body !== '') {
            $xml->writeElement('title', $title);
        }
        $xml->writeElement('content', $content);
        $xml->startElement('review_url');
        $xml->writeAttribute('type', 'group');
        $xml->text($url);
        $xml->endElement();
        $images = self::images($row);
        if ($images !== []) {
            $xml->startElement('reviewer_images');
            foreach ($images as $image) {
                $xml->startElement('reviewer_image');
                $xml->writeElement('url', $image);
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->startElement('ratings');
        $xml->startElement('overall');
        $xml->writeAttribute('min', '1');
        $xml->writeAttribute('max', '5');
        $xml->text((string) max(1, min(5, (int) $row->rating)));
        $xml->endElement();
        $xml->endElement();
        $this->product($xml, $row, $url);
        $xml->writeElement('is_verified_purchase', (bool) $row->verified_buyer ? 'true' : 'false');
        if ($incentivized) {
            $xml->writeElement('is_incentivized_review', 'true');
        }
        $method = match ((string) $row->source) {
            'request' => 'post_fulfillment',
            'widget' => 'unsolicited',
            default => null,
        };
        if ($method !== null) {
            $xml->writeElement('collection_method', $method);
        }
        $xml->endElement();
    }

    private function product(XMLWriter $xml, stdClass $row, string $url): void
    {
        $gtin = is_string($row->gtin ?? null) && preg_match('/^[0-9]{8,14}$/', $row->gtin) === 1 ? $row->gtin : null;
        $sku = self::text((string) ($row->sku ?? ''));
        $brand = self::text((string) ($row->brand ?? ''));
        $xml->startElement('products');
        $xml->startElement('product');
        if ($gtin !== null || $sku !== '' || $brand !== '') {
            $xml->startElement('product_ids');
            foreach (['gtins' => ['gtin', $gtin ?? ''], 'skus' => ['sku', $sku], 'brands' => ['brand', $brand]] as $group => [$item, $value]) {
                if ($value !== '') {
                    $xml->startElement($group);
                    $xml->writeElement($item, $value);
                    $xml->endElement();
                }
            }
            $xml->endElement();
        }
        $name = self::text((string) ($row->product_name ?? ''));
        if ($name !== '') {
            $xml->writeElement('product_name', $name);
        }
        $xml->writeElement('product_url', $url);
        $xml->endElement();
        $xml->endElement();
    }

    /**
     * Las fotos públicas de la reseña (no los videos): las propias por /r/m/… y las de origen de una importada.
     *
     * @return list<string>
     */
    private static function images(stdClass $row): array
    {
        $media = is_string($row->media ?? null) ? json_decode($row->media, true) : null;
        if (! is_array($media) || $media === []) {
            return [];
        }
        $review = (new Review)->forceFill(['id' => (string) $row->id, 'media' => $media]);
        $out = [];
        foreach (ReviewMediaStore::present($review) as $m) {
            if ($m['type'] === 'image' && preg_match('#^https?://\S+\.\S+$#i', $m['url']) === 1) {
                $out[] = $m['url'];
            }
        }

        return array_slice($out, 0, 10);
    }

    /** Lo escrito desde la última vez (en memoria, `flush` siempre da texto). */
    private static function flush(XMLWriter $xml): string
    {
        $chunk = $xml->flush();

        return is_string($chunk) ? $chunk : '';
    }

    /** Texto apto para XML: sin caracteres de control y sin espacios de sobra. */
    private static function text(mixed $value): string
    {
        $value = is_string($value) ? $value : '';
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        return trim(mb_check_encoding($clean, 'UTF-8') ? $clean : mb_convert_encoding($clean, 'UTF-8', 'UTF-8'));
    }
}
