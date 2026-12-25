<?php

declare(strict_types=1);

namespace App\Domain\Consent\Support;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * El aviso de cookies que el plugin encontró en un sitio (`capabilities.cookie_banner`, connector/CLAUDE.md §11; 0.84.0): su
 * nombre, si se puede leer lo que responden las personas y con qué modo se mide ahí.
 *
 * Es el mismo criterio de `Consent\ConsentState::mode()` en el plugin: con un aviso que no se puede leer, siempre estricto.
 */
final class CookieBanner
{
    /** El aviso propio de Imagina Growth. */
    public const OWN = 'igr_banner';

    /** Por la API de consentimiento de WordPress: lo lee aunque no se sepa qué aviso es. */
    public const API = 'wp-consent-api';

    private const NAMES = [
        self::API => 'WP Consent API', 'complianz' => 'Complianz', 'cookiebot' => 'Cookiebot', 'cookieyes' => 'CookieYes', 'cookie_notice' => 'Cookie Notice',
        'moove' => 'GDPR Cookie Compliance', 'borlabs' => 'Borlabs Cookie', 'iubenda' => 'iubenda', 'wp_cookie_consent' => 'WP Cookie Consent',
        'real_cookie_banner' => 'Real Cookie Banner',
    ];

    /** Guarda la respuesta con sus números internos: sin el plugin WP Consent API no se puede leer. */
    private const UNREADABLE = ['real_cookie_banner'];

    public static function key(Site $site): ?string
    {
        $banner = $site->capabilities['cookie_banner'] ?? null;

        return is_string($banner) && $banner !== '' ? $banner : null;
    }

    /** El nombre del aviso que no se puede leer, o null si se lee o no hay. */
    public static function unreadable(Site $site): ?string
    {
        $key = self::key($site);

        return in_array($key, self::UNREADABLE, true) ? self::NAMES[$key] : null;
    }

    /** A quién le pregunta la línea de código (0.95.0, `tracker/src/web/permission.ts`): estas plataformas tienen con qué responder. */
    private const ASKS = ['shopify' => 'Shopify', 'wix' => 'Wix', 'webflow' => 'Webflow'];

    /**
     * En una web con la línea de código (0.95.0) el aviso se busca en el navegador, no aquí: `asks` es que se espera la respuesta de la plataforma
     * (`banner`) o del aviso que tenga la web, y si nadie pregunta se mide como dice el modo.
     *
     * @param  string  $chosen  el modo del negocio (`ConsentMode::chosen`)
     * @return array{banner: string|null, reads: 'yes'|'no'|'own'|'none'|'asks', mode: 'strict'|'informed'}
     */
    public static function describe(Site $site, string $chosen): array
    {
        if ($site->install === SiteCapabilities::SCRIPT) {
            $own = OwnBanner::shows($site, $chosen);

            return [
                'banner' => $own ? null : (self::ASKS[$site->platform] ?? null),
                'reads' => $own ? 'own' : 'asks',
                'mode' => $chosen === ConsentMode::STRICT || ($own && $chosen === ConsentMode::AUTO) ? ConsentMode::STRICT : ConsentMode::INFORMED,
            ];
        }
        $key = self::key($site);
        if (self::unreadable($site) !== null) {
            return ['banner' => self::unreadable($site), 'reads' => 'no', 'mode' => ConsentMode::STRICT];
        }
        // En estricto y sin otro aviso, el plugin muestra el propio: si no, nadie podría aceptar.
        $own = $key === self::OWN || ($key === null && $chosen === ConsentMode::STRICT);
        $mode = $chosen !== ConsentMode::AUTO ? $chosen : ($key === null ? ConsentMode::INFORMED : ConsentMode::STRICT);

        return [
            'banner' => $own || $key === null ? null : (self::NAMES[$key] ?? mb_substr($key, 0, 40)),
            'reads' => $own ? 'own' : ($key === null ? 'none' : 'yes'),
            'mode' => $mode === ConsentMode::STRICT ? ConsentMode::STRICT : ConsentMode::INFORMED,
        ];
    }
}
