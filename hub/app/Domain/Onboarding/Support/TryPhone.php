<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Support;

use App\Domain\Capture\Support\QrImage;

/**
 * «Pruébalo desde tu celular» (0.20.0, docs/diseno/enfoque-v3.md §5): el enlace de wa.me al WhatsApp conectado con el
 * saludo ya escrito y su QR (SVG de `QrImage` en un data URI), para escanearlo desde otro celular en el escritorio.
 */
final class TryPhone
{
    /** Tamaño del QR en pantalla (px); el SVG escala sin perder nitidez. */
    public const QR_SIZE = 240;

    /** El enlace de wa.me con el saludo, o null sin un número de WhatsApp válido. */
    public static function link(?string $digits): ?string
    {
        $clean = preg_replace('/\D+/', '', (string) $digits) ?? '';
        if (strlen($clean) < 8) {
            return null;
        }
        $greeting = __('onboarding.try_greeting');

        return 'https://wa.me/'.$clean.'?text='.rawurlencode(is_string($greeting) ? $greeting : '');
    }

    /** El QR del enlace como `data:image/svg+xml;base64,…` (se pinta con un `<img>`, sin pedir nada más). */
    public static function qr(string $link): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode(QrImage::svg($link, self::QR_SIZE));
    }
}
