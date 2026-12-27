import type { BannerRow, Consent } from './types';

/** Eventos de los banners que avisan un cambio de consentimiento (tracker/CLAUDE.md §7). */
export const CONSENT_EVENTS = [
    'wp_listen_for_consent_change',
    'cmplz_status_change',
    'cmplz_fire_categories',
    'cookieyes_consent_update',
    'CookiebotOnConsentReady',
    'CookiebotOnAccept',
    'CookiebotOnDecline',
    'igr:consent',
];

interface ConsentWindow {
    wp_has_consent?: (category: string) => boolean;
    Cookiebot?: { hasResponse?: boolean; consent?: { statistics?: boolean; marketing?: boolean } };
}

const KNOWN: BannerRow[] = [
    ['complianz', 'cmplz_(statistics|marketing)=', 'cmplz_statistics=allow', 'cmplz_marketing=allow'],
    ['cookieyes', 'cookieyes-consent=', 'cookieyes-consent=[^;]*analytics:yes', 'cookieyes-consent=[^;]*advertisement:yes'],
];
const OWN: BannerRow[] = [['igr-banner', '_igr_consent=', '_igr_consent=\\w*a1', '_igr_consent=\\w*m1']];

/**
 * Estado de consentimiento del visitante. Si el plugin reconoció un aviso que se lee por su cookie
 * (`igrConfig.consentCookies`, 0.84.0), solo vale ese: la WP Consent API dice «sí» a todo cuando el aviso no la usa. Si no,
 * en este orden: WP Consent API, Complianz, CookieYes, Cookiebot y el banner ligero propio. Sin respuesta, el valor por
 * defecto que calcula el connector.
 */
export function detectConsent(fallback: Consent, rows: BannerRow[] = []): Consent {
    const w = window as unknown as ConsentWindow;
    // `unescape` y no `decodeURIComponent`: una cookie ajena mal escrita no puede impedir leer la respuesta.
    const c = unescape(document.cookie);
    const has = (p: string): boolean => RegExp(p).test(c);
    const read = (list: BannerRow[]): Consent | undefined => {
        for (const [source, seen, a, m] of list) if (has(seen)) return { analytics: has(a), marketing: has(m), source };
        return undefined;
    };
    // En una web sin nuestro plugin las filas son la lista completa y lo demás lo mira `web/permission.ts` (0.95.0).
    if (__WEB__ || rows[0]) return read(rows) || fallback;
    try {
        if (typeof w.wp_has_consent === 'function') {
            return { analytics: !!w.wp_has_consent('statistics'), marketing: !!w.wp_has_consent('marketing'), source: 'wp-consent-api' };
        }
    } catch {
        /* la API del banner falló: se sigue con las cookies */
    }
    const cb = w.Cookiebot;
    return (
        read(__WEB__ ? [] : KNOWN) ||
        (cb && cb.hasResponse && cb.consent && { analytics: !!cb.consent.statistics, marketing: !!cb.consent.marketing, source: 'cookiebot' }) ||
        read(__WEB__ ? [] : OWN) ||
        fallback
    );
}
