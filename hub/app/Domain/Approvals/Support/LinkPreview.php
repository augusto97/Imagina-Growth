<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Support\Net\BotSignals;
use Illuminate\Http\Request;

/**
 * ¿Abre el enlace un programa y no una persona (0.94.0)? WhatsApp, Facebook, Telegram o el antivirus del correo lo visitan para mostrar una
 * vista previa: ven una portada sin nada de la campaña. A una persona que se confunda con uno le basta tocar «Ver la campaña».
 */
final class LinkPreview
{
    private const PREVIEWS = '/bot\b|crawl|spider|preview|facebookexternalhit|facebookcatalog|meta-external|^whatsapp|embedly|vkshare|barracuda|proofpoint|mimecast|safelinks/i';

    public static function is(Request $request): bool
    {
        return BotSignals::automated($request) || preg_match(self::PREVIEWS, mb_substr((string) $request->userAgent(), 0, 512)) === 1;
    }
}
