<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Capture\Support\QrImage;
use App\Domain\Platform\Branding\AppIcons;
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
 * - `/marca/auto.png?c=RRGGBB&l=A&s=192|512&m=1` y `/marca/adaptable/{icon-192|icon-512}`: los PNG de la app
 *   instalada (`AppIcons`; `m=1` y `adaptable` son los que Android recorta con su forma).
 * - `/favicon.ico`: lleva al favicon de ahora (lo piden los navegadores y las notificaciones).
 * - `/inbox.webmanifest` y los de cada tema: el manifiesto de la app instalada con la marca del dominio.
 * - `/marca/app-qr.svg`: el QR que abre «App en el celular» (0.85.0).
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

    /** El QR de `/celular` en el dominio por el que se entró (también el de una agencia): quien lo escanea sigue en su marca. */
    public function appQr(): Response
    {
        return response(QrImage::svg(url('/celular')), 200, [
            'Content-Type' => QrImage::mime('svg'),
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CSP,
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

    public function autoPng(Request $request): Response
    {
        $color = (string) $request->query('c', '');
        $letter = (string) $request->query('l', '');
        $size = (string) $request->query('s', '');
        $maskable = (string) $request->query('m', '');
        abort_unless(preg_match('/^[0-9A-Fa-f]{6}$/', $color) === 1, 404);
        abort_unless($letter === '' || BrandMark::validInitial($letter), 404);
        abort_unless(in_array($size, ['192', '512'], true) && in_array($maskable, ['', '1'], true), 404);

        return $this->png(AppIcons::markPng('#'.$color, $letter !== '' ? $letter : null, $size === '192' ? 192 : 512, $maskable === '1'));
    }

    public function maskable(string $file): Response
    {
        $png = AppIcons::maskablePng($file);
        abort_if($png === null, 404);

        return $this->png($png);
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
        $json = json_encode(BrandManifest::build($resolver->forHost($request)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return response($json, 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function png(string $bytes): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => self::IMMUTABLE,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CSP,
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }
}
