<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Actions;

use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\HeuristicReviewClassifier;
use App\Domain\Reviews\Support\PublicReviewCache;
use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Proyecta `review.submitted` y `review.updated` (reseñas nativas de WooCommerce, en
 * vivo y de la importación histórica) en `reviews` con `source = woocommerce`. Desde el plugin
 * 0.1.27 el evento trae el texto y quién la firmó (0.78.0, eventos.md §4.2) y los
 * widgets la muestran; sin ellos (un plugin anterior) solo cuenta para el promedio
 * y las insignias.
 *
 * Si en la tienda la dejan pendiente, la marcan como spam o la borran, sale de los
 * widgets y del promedio. No duplica las que publicó el hub: si el comentario ya es
 * de una reseña propia (`external_review_id`), solo sigue si está a la vista en la
 * tienda. Idempotente por (sitio, comentario).
 */
final class ProjectStoreReview
{
    public function __construct(private readonly HeuristicReviewClassifier $classifier, private readonly RewardReview $rewards) {}

    /** @param  array<string, mixed>  $envelope */
    public function handle(Site $site, array $envelope, ?string $contactId): ?Review
    {
        $p = is_array($envelope['properties'] ?? null) ? $envelope['properties'] : [];
        $commentId = isset($p['review_id']) ? (string) $p['review_id'] : '';
        $productId = isset($p['product_id']) ? (string) $p['product_id'] : '';
        $rating = (int) ($p['rating'] ?? 0);
        if ($commentId === '' || $productId === '' || $rating < 1 || $rating > 5) {
            return null;
        }
        $status = match ((string) ($p['status'] ?? 'approved')) {
            'approved' => 'published',
            'pending' => 'pending',
            default => 'rejected',
        };
        $at = self::date($p['created_at'] ?? null) ?? self::date($envelope['occurred_at'] ?? null) ?? CarbonImmutable::now();
        $reason = $status === 'rejected' ? ((string) ($p['status'] ?? '') === 'spam' ? 'spam' : 'other') : null;

        $existing = Review::query()->where('site_id', $site->id)->where('external_review_id', $commentId)->first();
        if ($existing === null && $status !== 'published') {
            return null; // nunca estuvo a la vista (spam que la tienda descarta): no hay nada que retirar
        }
        if ($existing !== null) {
            // Volver a importar trae el texto, pero no vuelve a mostrar la que se rechazó aquí.
            if ($existing->status === 'rejected' && $status === 'published' && ($envelope['source']['type'] ?? '') === 'import') {
                return $existing;
            }
            // Rechazada en el hub, la tienda la deja pendiente (`review.unpublish`) y lo avisa: sigue rechazada, con su motivo.
            if ($existing->status === 'rejected' && $status === 'pending') {
                return $existing;
            }
            if ($existing->source !== 'woocommerce') {
                return $this->own($existing, $status, $reason); // es una reseña del hub publicada en la tienda
            }
            $text = $this->text($p);
            if ($existing->contact_id === null && $existing->body !== null && $existing->author_name === null) {
                unset($text['author_name']); // de alguien que pidió borrar sus datos: su nombre no vuelve
            }
            $existing->forceFill([
                'rating' => $rating,
                'status' => $status,
                'reject_reason' => $reason,
                'published_at' => $status === 'published' ? ($existing->published_at ?? $at) : $existing->published_at,
                'verified_buyer' => (bool) ($p['verified_owner'] ?? $existing->verified_buyer),
                'contact_id' => $existing->contact_id ?? $contactId,
            ] + $text)->save();
            PublicReviewCache::bump($site->id);

            return $existing;
        }

        $internal = DB::table('products')->where('site_id', $site->id)->where('external_id', $productId)->value('id');
        try {
            $review = new Review;
            $review->forceFill([
                'workspace_id' => $site->workspace_id,
                'site_id' => $site->id,
                'product_id' => is_string($internal) ? $internal : null,
                'external_product_id' => $productId,
                'contact_id' => $contactId,
                'rating' => $rating,
                'status' => $status,
                'reject_reason' => $reason,
                'published_at' => $status === 'published' ? $at : null,
                'verified_buyer' => (bool) ($p['verified_owner'] ?? false),
                'source' => 'woocommerce',
                'external_review_id' => $commentId,
                'sync_status' => 'skipped',
                'created_at' => $at,
            ] + $this->text($p))->save();
            PublicReviewCache::bump($site->id);

            return $review;
        } catch (UniqueConstraintViolationException) {
            return Review::query()->where('site_id', $site->id)->where('external_review_id', $commentId)->first();
        }
    }

    /**
     * Una reseña del hub que la tienda retiró o volvió a mostrar desde WordPress (0.78.0). No se le manda nada de vuelta:
     * el cambio ya está hecho allá.
     */
    private function own(Review $review, string $status, ?string $reason): Review
    {
        if ($review->status === $status) {
            return $review;
        }
        $review->forceFill(['status' => $status, 'reject_reason' => $reason, 'moderated_at' => CarbonImmutable::now()])->save();
        if ($status === 'rejected') {
            $this->rewards->onRejected($review);
        } elseif ($status === 'published') {
            $this->rewards->onPublished($review);
        }
        PublicReviewCache::bump($review->site_id);

        return $review;
    }

    /**
     * El texto y quién la firmó, abreviado como en las demás («Ana R.»), con el filtro de reglas: si trae un teléfono o un
     * correo, en el panel solo lo ve quien puede ver datos personales.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function text(array $p): array
    {
        if (! is_string($p['body'] ?? null)) {
            return [];
        }
        $author = is_string($p['author_name'] ?? null) && ! str_contains($p['author_name'], '@') ? ImportReviews::shortName($p['author_name']) : '';

        return [
            'body' => trim($p['body']) !== '' ? mb_substr(trim($p['body']), 0, 5000) : null,
            'author_name' => $author !== '' ? mb_substr($author, 0, 40) : null,
            'ai_flags' => $this->classifier->classify(null, $p['body']),
        ];
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
