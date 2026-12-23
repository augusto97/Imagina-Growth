import { beforeEach, describe, expect, it } from 'vitest';
import { detectConsent } from '../src/consent';
import { reset } from './helpers';

const def = { analytics: false, marketing: false, source: 'default' };
beforeEach(reset);

describe('consentimiento', () => {
    it('prefiere la WP Consent API', () => {
        (window as unknown as Record<string, unknown>)['wp_has_consent'] = (c: string) => c === 'statistics';
        document.cookie = 'cmplz_marketing=allow';
        expect(detectConsent(def)).toEqual({ analytics: true, marketing: false, source: 'wp-consent-api' });
    });

    it('lee Complianz, CookieYes y el banner propio', () => {
        document.cookie = 'cmplz_statistics=allow';
        document.cookie = 'cmplz_marketing=deny';
        expect(detectConsent(def)).toMatchObject({ analytics: true, marketing: false, source: 'complianz' });
        reset();
        document.cookie = 'cookieyes-consent=' + encodeURIComponent('consentid:x,consent:yes,analytics:yes,advertisement:no');
        expect(detectConsent(def)).toMatchObject({ analytics: true, marketing: false, source: 'cookieyes' });
        reset();
        document.cookie = '_igr_consent=a1m1';
        expect(detectConsent(def)).toMatchObject({ analytics: true, marketing: true, source: 'igr-banner' });
        reset();
        expect(detectConsent(def)).toBe(def);
        // Una cookie ajena mal escrita no daña la lectura.
        document.cookie = 'rara=%E0%A4%A';
        document.cookie = 'cmplz_statistics=deny';
        expect(detectConsent(def)).toMatchObject({ analytics: false, source: 'complianz' });
    });

    it('lee el aviso que el plugin reconoció, con los patrones que manda (0.84.0, S4)', () => {
        const row: [string, string, string, string] = ['cookie-notice', 'cookie_notice_accepted=|hu-consent=', 'cookie_notice_accepted=true|hu-consent=[^;]*"3":true', 'cookie_notice_accepted=true|hu-consent=[^;]*"4":true'];
        expect(detectConsent(def, [row])).toBe(def);
        document.cookie = 'cookie_notice_accepted=false';
        expect(detectConsent({ ...def, analytics: true }, [row])).toEqual({ analytics: false, marketing: false, source: 'cookie-notice' });
        document.cookie = 'cookie_notice_accepted=true';
        expect(detectConsent(def, [row])).toEqual({ analytics: true, marketing: true, source: 'cookie-notice' });
        reset();
        document.cookie = 'hu-consent=' + encodeURIComponent('{"consent":true,"categories":{"1":true,"2":true,"3":true,"4":false}}');
        expect(detectConsent(def, [row])).toEqual({ analytics: true, marketing: false, source: 'cookie-notice' });
        // Su «no» manda aunque la WP Consent API diga que sí porque el aviso no la usa.
        (window as unknown as Record<string, unknown>)['wp_has_consent'] = () => true;
        document.cookie = 'hu-consent=' + encodeURIComponent('{"consent":false,"categories":{"1":true,"2":false,"3":false,"4":false}}');
        expect(detectConsent(def, [row])).toMatchObject({ analytics: false, marketing: false });
    });
});
