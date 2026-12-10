<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\Branding\BrandAssets;
use App\Domain\Platform\Branding\BrandManifest;
use App\Domain\Platform\Branding\BrandMark;
use App\Domain\Platform\Branding\BrandResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Las imágenes de la marca, públicas y sin sesión (routes/public/brand.php):
 *
 * - `/marca/{archivo}`: lo subido en Plataforma → Marca. El nombre lleva el hash del contenido: caché de un año.
 *   Con `nosniff` y una CSP que no deja correr nada (un SVG abierto solo tampoco).
 * - `/marca/auto.svg?c=RRGGBB&l=A`: el ícono generado (la marca de fábrica o la inicial en el color).
 * - `/favicon.ico`: lleva al favicon de ahora (lo piden los navegadores y las notificaciones).
 * - `/inbox.webmanifest` y los de cada tema: el manifiesto de la app instalada con la marca del dominio.
 */
final class BrandAssetController
{
    private const IMMUTABLE = 'public, max-age=31536000, immutable';

    private const CSP = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox";

    public function asset(string $file): BinaryFileResponse
    {
        abort_unless(BrandAssets::exists($file), 404);

        return response()->file(BrandAssets::path($file), [
            'Content-Type' => BrandAssets::mimeOf($file),
            'Cache-Control' => self::IMMUTABLE,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CSP,
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    public function auto(Request $request): Response
    {
        $color = (string) $request->query('c', '');
        $letter = (string) $request->query('l', '');
        abort_unless(preg_match('/^[0-9A-Fa-f]{6}$/', $color) === 1, 404);
        abort_unless($letter === '' || BrandMark::validInitial($letter), 404);

        return response(BrandMark::svg('#'.$color, $letter !== '' ? $letter : null), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => self::IMMUTABLE,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CSP,
        ]);
    }

    public function favicon(Request $request, BrandResolver $resolver): Response
    {
        return response('', 302, [
            'Location' => $resolver->forHost($request)->faviconUrl(),
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function manifest(Request $request, BrandResolver $resolver, string $variant = 'system'): Response
    {
        abort_unless(in_array($variant, BrandManifest::VARIANTS, true), 404);
        $json = json_encode(BrandManifest::build($resolver->forHost($request), $variant), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return response($json, 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
