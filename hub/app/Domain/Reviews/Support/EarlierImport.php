<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Reviews\Actions\ImportReviews;
use App\Domain\Reviews\Models\Review;
use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

/**
 * Las reseñas que importó una versión anterior a la 0.84.0 (S35), que podían quedar con las tildes rotas, el día y el mes al
 * revés o la fecha del día en que se subieron. Se reconocen por su huella de entonces, que se puede volver a armar con la
 * fila del archivo; al subirlo otra vez se corrigen en su sitio en vez de repetirse.
 */
final class EarlierImport
{
    /** @param  string  $written  la fecha como está escrita en el archivo */
    public static function find(Site $site, ?string $product, int $rating, string $body, string $author, string $written): ?Review
    {
        $bodies = array_values(array_unique([$body, self::broken($body)]));
        $authors = array_values(array_unique([$author, self::broken($author)]));
        $keys = function (string $day) use ($site, $product, $rating, $bodies, $authors): array {
            $out = [];
            foreach ($authors as $name) {
                foreach ($bodies as $text) {
                    $out[] = hash('sha256', implode('|', [$site->id, $product ?? '', Str::lower($name), $day, $rating, md5($text)]));
                }
            }

            return $out;
        };
        $query = Review::query()->where('site_id', $site->id)->where('source', 'import');
        $read = self::misread($written);
        if ($read !== null) {
            return $query->whereIn('import_key', $keys($read->toDateString()))->first();
        }

        // Sin una fecha que entendiera, la huella llevaba el día de la importación, que quedó como fecha de la reseña.
        return $query->where('external_product_id', $product)->where('rating', $rating)
            ->when($body === '', fn (Builder $q) => $q->whereNull('body'), fn (Builder $q) => $q->whereIn('body', $bodies))
            ->orderBy('id')->limit(200)->get()
            ->first(fn (Review $r): bool => $r->created_at !== null && in_array($r->import_key, $keys($r->created_at->copy()->utc()->toDateString()), true));
    }

    /**
     * @param  array{title: string, body: string, author_name: string, owner_reply: string}  $texts
     * @return bool si había algo que corregir
     */
    public static function repair(Review $review, string $key, ?CarbonImmutable $date, array $texts): bool
    {
        $changes = [];
        foreach ($texts as $column => $text) {
            // Solo lo que se dañó: lo que el negocio cambió después se queda como está.
            $was = $column === 'author_name' ? ImportReviews::shortName(self::broken($text)) : self::broken($text);
            $clean = $column === 'author_name' ? ImportReviews::shortName($text) : $text;
            if ($text !== '' && $was !== $clean && $review->getAttribute($column) === $was) {
                $changes[$column] = $clean;
            }
        }
        $before = $review->created_at;
        if ($date !== null && $before !== null && ! $date->equalTo($before)) {
            foreach (['created_at', 'published_at', 'replied_at'] as $column) {
                if ($review->getAttribute($column) !== null && $before->equalTo($review->getAttribute($column))) {
                    $changes[$column] = $date;
                }
            }
        }
        $review->forceFill($changes + ['import_key' => $key])->save();

        return $changes !== [];
    }

    /** El texto como quedaba al leer las tildes de Excel con la codificación equivocada: «atenci?n». */
    private static function broken(string $text): string
    {
        return mb_substr(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), 0);
    }

    /** La fecha como la leía una versión anterior (el mes primero), o null si no la entendía. */
    private static function misread(string $written): ?CarbonImmutable
    {
        try {
            $date = $written !== '' ? CarbonImmutable::parse($written)->utc() : null;

            return $date !== null && ! $date->isFuture() ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }
}
