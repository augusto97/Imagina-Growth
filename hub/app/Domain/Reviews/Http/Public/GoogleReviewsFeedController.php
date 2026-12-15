<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Http\Public;

use App\Domain\Reviews\Support\GoogleReviewsFeed;
use App\Domain\Reviews\Support\GoogleReviewsFeedXml;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /feeds/google-reviews/{token}.xml` (0.56.0, modulos.md M15): el feed de reseñas que descarga Merchant Center.
 * Sin sesión; lo protege el token aleatorio del espacio de trabajo. Token inválido, rotado o apagado: 404. Se escribe
 * mientras se manda (por lotes) y se puede guardar una hora en caché pública.
 */
final class GoogleReviewsFeedController
{
    public function __invoke(string $token, GoogleReviewsFeedXml $xml): Response|StreamedResponse
    {
        $workspace = GoogleReviewsFeed::resolve($token);
        if ($workspace === null) {
            return response('', 404, ['Cache-Control' => 'no-store']);
        }

        return response()->stream(function () use ($xml, $workspace): void {
            $xml->write($workspace, function (string $chunk): void {
                echo $chunk;
            });
        }, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age='.GoogleReviewsFeed::CACHE_SECONDS,
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
