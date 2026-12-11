<?php

declare(strict_types=1);

namespace App\Domain\Capture\Support;

use App\Domain\Capture\Models\WidgetWaClaim;

/**
 * El código de «Recíbelo por WhatsApp» (0.30.0, W3): `W` y 7 caracteres del alfabeto de `WaCodes`, sin letras ni
 * números que se confunden. Lo arma el navegador al tocar el botón (`tracker/widgets/lib/popup.ts`) y viaja en el
 * mensaje prellenado como «(ref: W…)». Mide 8, así que nunca se confunde con un QR o una página (7) ni con un token del
 * sitio (4 a 6). Debe correr dentro del contexto del espacio de trabajo.
 */
final class WidgetClaimCode
{
    public const PATTERN = '/^W[ACDEFGHJKMNPQRTUVWXY34679]{7}$/';

    public static function valid(mixed $code): bool
    {
        return is_string($code) && preg_match(self::PATTERN, $code) === 1;
    }

    /** El código del mensaje (`ref: W…`), o null. */
    public static function in(?string $text): ?string
    {
        return $text !== null && preg_match('/\bref:\s*(W[ACDEFGHJKMNPQRTUVWXY34679]{7})\b/i', $text, $m) === 1 ? strtoupper($m[1]) : null;
    }

    /** El toque registrado del mensaje, si lo hay. */
    public static function claim(?string $text): ?WidgetWaClaim
    {
        $code = self::in($text);

        return $code !== null ? WidgetWaClaim::query()->where('code', $code)->first() : null;
    }
}
