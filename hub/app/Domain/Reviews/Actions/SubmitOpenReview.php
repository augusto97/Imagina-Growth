<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Actions;

use App\Domain\Reviews\Contracts\ReviewClassifier;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\InvalidReviewMedia;
use App\Domain\Reviews\Support\ReviewMediaStore;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Guarda la reseña que alguien dejó con «Escribir reseña» desde la ficha (0.34.0, revisión de módulos W10;
 * `/r/escribir/{clave}`). No hay token ni pedido: es de alguien sin verificar, así que:
 *
 * - `source = widget` y `verified_buyer = false` (sin «Compra verificada»), sin contacto ni pedido: no se pide ni se
 *   guarda ningún dato para contactar a la persona, solo el nombre que quiere mostrar.
 * - **Siempre** queda pendiente en la cola de moderación, también con la moderación automática: así nadie publica
 *   reseñas falsas sin que la tienda las vea. El filtro (`ReviewClassifier`) deja sus banderas para la cola.
 * - Sin puntos (la recompensa es solo para compradores verificados que llegaron por una solicitud).
 * - Las fotos y el video pasan por `ReviewMediaStore` (sin metadatos), como en el formulario del pedido.
 * - Emite `review.collected` con `source: widget` (sin el texto).
 */
final class SubmitOpenReview
{
    public function __construct(
        private readonly ReviewMediaStore $media,
        private readonly ReviewClassifier $classifier,
        private readonly HubEvents $hubEvents,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     *
     * @throws ValidationException
     */
    public function handle(Workspace $workspace, Site $site, ?string $productId, int $rating, ?string $title, ?string $body, string $authorName, array $files = []): Review
    {
        $reviewId = strtoupper((string) Str::ulid());
        try {
            $media = $this->media->storeAll($files, $workspace->id, $reviewId);
        } catch (InvalidReviewMedia $e) {
            throw ValidationException::withMessages(['media' => $e->getMessage()]);
        }
        $flags = $this->classifier->classify($title, $body, $authorName);
        $internalProduct = $productId !== null
            ? DB::table('products')->where('workspace_id', $workspace->id)->where('site_id', $site->id)->where('external_id', $productId)->value('id')
            : null;

        try {
            $review = new Review;
            $review->forceFill([
                'id' => $reviewId,
                'workspace_id' => $workspace->id,
                'site_id' => $site->id,
                'product_id' => is_string($internalProduct) ? $internalProduct : null,
                'external_product_id' => $productId,
                'contact_id' => null,
                'order_id' => null,
                'request_id' => null,
                'rating' => $rating,
                'title' => $title,
                'body' => $body,
                'author_name' => $authorName,
                'media' => $media === [] ? null : $media,
                'status' => 'pending',
                'published_at' => null,
                'verified_buyer' => false,
                'source' => 'widget',
                'ai_flags' => $flags,
            ])->save();
        } catch (Throwable $e) {
            $this->media->disk()->deleteDirectory(ReviewMediaStore::dir($workspace->id, $reviewId));

            throw $e;
        }

        $this->hubEvents->emit($workspace, 'review.collected', [
            'review_id' => $review->publicId(),
            'product_id' => $productId,
            'order_id' => null,
            'rating' => $rating,
            'has_media' => $media !== [],
            'media_count' => count($media),
            'source' => 'widget',
            'status' => 'pending',
        ], null, $site);

        return $review;
    }
}
