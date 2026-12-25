<?php

declare(strict_types=1);

namespace App\Domain\Consent\Support;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * Nuestro aviso de cookies (cumplimiento.md §3.3) en una web con la línea de código (0.95.0). En WordPress se enciende y se pinta en el plugin
 * (Imagina Growth → Datos); aquí se enciende en Privacidad y lo pinta `igr-banner.js`, con los mismos textos. El navegador no lo muestra si la
 * plataforma o la web ya preguntan.
 */
final class OwnBanner
{
    /** En `sites.settings`. */
    public const SETTING = 'own_banner';

    public static function on(Site $site): bool
    {
        return $site->install === SiteCapabilities::SCRIPT && (bool) (($site->settings ?? [])[self::SETTING] ?? false);
    }

    /** En estricto va aunque nadie lo haya encendido: sin un aviso, nadie podría aceptar. */
    public static function shows(Site $site, string $mode): bool
    {
        return self::on($site) || ($site->install === SiteCapabilities::SCRIPT && $mode === ConsentMode::STRICT);
    }

    /** @return array{text: string, accept: string, reject: string, privacyUrl: string|null, privacyLabel: string} */
    public static function texts(?string $privacyUrl): array
    {
        return [
            'text' => __('Usamos cookies para medir las visitas y mostrarte ofertas que te interesen. Puedes aceptarlas o seguir solo con las necesarias.'),
            'accept' => __('Aceptar'),
            'reject' => __('Solo las necesarias'),
            'privacyUrl' => $privacyUrl !== '' ? $privacyUrl : null,
            'privacyLabel' => __('Política de privacidad'),
        ];
    }
}
