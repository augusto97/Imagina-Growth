import type { BannerRow } from '../types';

/**
 * Los avisos de cookies que se leen por su cookie: `[nombre, respondió, aceptó analítica, aceptó marketing]`. Es la lista del plugin
 * (`connector/src/Consent/Banners.php`), que en WordPress manda solo la fila del aviso activo; aquí nadie dice cuál es, así que van todas.
 * `test/web/permission.test.ts` compara las dos: un aviso nuevo se agrega allá y aquí. Las tres últimas no están allá: Complianz y el nuestro los
 * lee cada lado por su cuenta, y OneTrust no es un plugin de WordPress.
 */
export const BANNERS: BannerRow[] = [
    [
        'cookieyes',
        'cookieyes-consent=|viewed_cookie_policy=',
        'cookieyes-consent=[^;]*analytics:yes|^(?=.*viewed_cookie_policy=yes).*checkbox-(analytics|non-necessary)=yes',
        'cookieyes-consent=[^;]*advertisement:yes|^(?=.*viewed_cookie_policy=yes).*checkbox-advertisement=yes',
    ],
    ['cookie-notice', 'cookie_notice_accepted=|hu-consent=', 'cookie_notice_accepted=true|hu-consent=[^;]*"3":true', 'cookie_notice_accepted=true|hu-consent=[^;]*"4":true'],
    ['moove', 'moove_gdpr_popup=', 'moove_gdpr_popup=[^;]*"thirdparty":"?1', 'moove_gdpr_popup=[^;]*"advanced":"?1'],
    ['borlabs', 'borlabs-cookie=', 'borlabs-cookie=[^;]*"statistics":\\["', 'borlabs-cookie=[^;]*"marketing":\\["'],
    [
        'iubenda',
        '_iub_cs-\\d+=',
        '_iub_cs-\\d+=(?:[^;]*"4":true|(?![^;]*"purposes")[^;]*"consent":true)',
        '_iub_cs-\\d+=(?:[^;]*"5":true|(?![^;]*"purposes")[^;]*"consent":true)',
    ],
    ['wp-cookie-consent', 'wpl_viewed_cookie=|wpl_user_preference=', 'wpl_user_preference=[^;]*"analytics":"yes"', 'wpl_user_preference=[^;]*"marketing":"yes"'],
    // Sus grupos de fábrica: C0002 es medición y C0004, publicidad. A veces queda codificado dos veces.
    ['onetrust', 'OptanonAlertBoxClosed=', 'OptanonConsent=[^;]*C0002(:|%3A)1', 'OptanonConsent=[^;]*C0004(:|%3A)1'],
    ['complianz', 'cmplz_(statistics|marketing)=', 'cmplz_statistics=allow', 'cmplz_marketing=allow'],
    ['igr-banner', '_igr_consent=', '_igr_consent=\\w*a1', '_igr_consent=\\w*m1'],
];
