import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { detectConsent } from '../src/consent';
import type { BannerRow } from '../src/types';
import { beacons, boot, reset, setUrl, settle } from './helpers';

interface Case {
    banner: string;
    cookies: Record<string, string>;
    /** Null: todavía no responde. */
    analytics: boolean | null;
    marketing: boolean | null;
}
/** Los mismos casos que corre el plugin (`ConsentBannersTest`): el navegador y el servidor leen igual. */
const { rows, cases } = JSON.parse(readFileSync(resolve(process.cwd(), '../connector/tests/fixtures/consent-banners.json'), 'utf8')) as { rows: Record<string, BannerRow>; cases: Case[] };
const unknown = { analytics: false, marketing: false, source: 'sin-respuesta' };

beforeEach(reset);

describe('avisos de cookies que reconoce el plugin (0.84.0, S4)', () => {
    it.each(cases.map((c) => [c.banner + ' ' + JSON.stringify(c.cookies), c] as const))('%s', (_name, c) => {
        document.cookie = 'antes=1';
        for (const [name, value] of Object.entries(c.cookies)) document.cookie = name + '=' + encodeURIComponent(value);
        document.cookie = 'despues=1';
        const row = rows[c.banner];
        expect(row).toBeDefined();
        const got = detectConsent(unknown, [row as BannerRow]);
        expect(got).toEqual(c.analytics === null ? unknown : { analytics: c.analytics, marketing: c.marketing, source: row?.[0] });
    });

    it('mientras no responde, no vale el «sí» que da la WP Consent API cuando el aviso no la usa', () => {
        (window as unknown as Record<string, unknown>)['wp_has_consent'] = () => true;
        expect(detectConsent(unknown, [rows['moove'] as BannerRow])).toBe(unknown);
        expect(detectConsent(unknown)).toMatchObject({ analytics: true, source: 'wp-consent-api' });
    });

    it('al aceptar se mide desde esa misma página, con la publicidad que trajo la visita', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        setUrl('https://tienda.co/?utm_source=meta&utm_medium=cpc&utm_campaign=navidad');
        const sent = beacons();
        await boot({ consentMode: 'strict', consent: { analytics: false, marketing: false, source: 'cookie-notice' }, consentCookies: [rows['cookie_notice']] });
        expect(document.cookie).not.toContain('_igr_aid');
        document.cookie = 'cookie_notice_accepted=true';
        document.body.click();
        await vi.advanceTimersByTimeAsync(1000);
        vi.useRealTimers();
        expect(document.cookie).toContain('_igr_aid');
        expect(decodeURIComponent(document.cookie)).toContain('navidad');
        (window as unknown as { igr: { push: (c: unknown[]) => void } }).igr.push(['track', 'custom.prueba', {}]);
        await settle();
        expect(sent.events().at(-1)).toMatchObject({ event: 'custom.prueba', context: { consent: { analytics: true, source: 'cookie-notice' } } });
    });
});
