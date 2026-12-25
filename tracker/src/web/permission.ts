/*
 * El permiso de las cookies en una web sin nuestro plugin (0.95.0, docs/cumplimiento.md §3.3). Se le pregunta a quien lo pidió: la API de Shopify,
 * la de Wix o la de Webflow (nunca sus cookies), y si no, el aviso que lo guardó en su cookie. Mientras no se sepa, `state.wait`: no se guarda nada
 * ni se mide a nadie, y lo que pasó sale después con la respuesta (`index.ts`). Sin nadie a quien preguntarle, lo que se eligió en la app.
 */
import { detectConsent } from '../consent';
import type { Config, Consent } from '../types';
import { BANNERS } from './banners';

/** Lo que contesta la plataforma: medir, anuncios y si lo dijo la persona o es lo de fábrica. */
type Answer = [analytics: boolean, marketing: boolean, said: boolean];
type Policy = { analytics?: boolean; advertising?: boolean };

interface PermissionWindow {
    Shopify?: {
        loadFeatures?: (list: { name: string; version: string }[], done: (error?: unknown) => void) => void;
        customerPrivacy: { analyticsProcessingAllowed: () => boolean; marketingAllowed: () => boolean; currentVisitorConsent: () => { analytics?: string } };
    };
    consentPolicyManager?: { getCurrentConsentPolicy: () => { defaultPolicy?: boolean; policy: Policy }; onConsentPolicyChanged?: (fn: () => void) => void };
    wf?: { ready: (fn: () => void) => void; getUserTrackingChoice: () => string };
    Cookiebot?: { hasResponse?: boolean; consent?: { statistics?: boolean; marketing?: boolean } };
    wp_has_consent?: (category: string) => boolean;
}
const W = window as unknown as PermissionWindow;

/** Los avisos que se cargan desde la página de quien los hace. */
const HOSTS = /\/\/[\w.-]*\b(cookiebot|cookieyes|cookielaw|iubenda)\.\w+\//;
/** Lo que se espera a que la plataforma cargue lo suyo. Si no llega, no hay a quién preguntarle. */
const LATE = 6000;
const NONE: Consent = { analytics: false, marketing: false, source: 'none' };
const says = (analytics: unknown, marketing: unknown, source: string): Consent => ({ analytics: !!analytics, marketing: !!marketing, source });

export const state = { wait: false };
/** Lo último que la persona respondió en esta página, o lo que dijo la web por su cuenta: no se vuelve a preguntar. */
let said: Consent | undefined;
let who = '';
let read: (() => Answer | undefined) | undefined;

export function answered(c: Consent): void {
    said = c;
}

/** Lo que se sabe ahora. `banner` muestra nuestro aviso: solo si nadie más le está preguntando a la persona. */
export function permission(cfg: Config, banner: () => void): Consent {
    const { consentMode: mode, banner: own } = cfg;
    const strict = mode === 'strict';
    const p = read && read();
    state.wait = false;
    if (said) return said;
    if (p && p[2]) return says(p[0], p[1], who);
    const c = detectConsent(NONE, BANNERS);
    if (c !== NONE) return c;
    const bot = W.Cookiebot;
    if (bot && bot.hasResponse && bot.consent) return says(bot.consent.statistics, bot.consent.marketing, 'cookiebot');
    // Un WordPress con la línea en vez del plugin. Va después de los avisos: dice «sí» a todo cuando el aviso no la usa.
    const wp = W.wp_has_consent;
    if (wp) return says(wp('statistics'), wp('marketing'), 'wp-consent-api');
    // En ese país la tienda no pide permiso. Aun así, en estricto o con nuestro aviso prendido hace falta que la persona responda. Va como `none`: es
    // lo que la tienda configuró, no una respuesta, y el hub guarda como consentimiento lo que diga alguien (`ProjectConsents::projectBanner`).
    if (p && p[0] && !strict && !own) return says(1, p[1], 'none');
    // La plataforma todavía no llega, o le está preguntando ahora mismo.
    if (p ? !p[0] : who && !read) return hold(who);
    const other = Array.from(document.scripts, (s) => HOSTS.exec(s.src)).find(Boolean);
    const source = other ? (other[1] as string).replace('cookielaw', 'onetrust') : own ? 'igr-banner' : 'none';
    if (own && !other) banner();
    return strict || (mode !== 'informed' && (other || own)) ? hold(source) : says(1, 0, source);
}

function hold(source: string): Consent {
    state.wait = true;
    return says(0, 0, source);
}

/** Busca la API de la plataforma, que puede llegar después que nosotros, y avisa con `tell` cada vez que hay algo nuevo que leer. */
export function listen(cfg: Config, tell: () => void): void {
    const until = Date.now() + LATE;
    const find = (): void => {
        const { consentPolicyManager: wix, Shopify: shop, wf } = W;
        who = '';
        if (wix && wix.getCurrentConsentPolicy) {
            who = 'wix';
            read = () => {
                const { defaultPolicy, policy } = wix.getCurrentConsentPolicy();
                // La de fábrica concede todo: sin una respuesta, nada de anuncios.
                return [!!policy.analytics, !defaultPolicy && !!policy.advertising, !defaultPolicy];
            };
            if (wix.onConsentPolicyChanged) wix.onConsentPolicyChanged(tell);
        } else if (shop && shop.loadFeatures) {
            who = 'shopify';
            // Con un error, o si nunca responde, no se sabría quién dijo que no: no se mide a nadie.
            shop.loadFeatures([{ name: 'consent-tracking-api', version: '1.0' }], (error) => {
                if (error) return;
                const api = shop.customerPrivacy;
                read = () => [api.analyticsProcessingAllowed(), api.marketingAllowed(), !!api.currentVisitorConsent().analytics];
                tell();
            });
        } else if (wf && wf.ready) {
            who = 'webflow';
            wf.ready(() => {
                read = () => {
                    const choice = wf.getUserTrackingChoice();
                    return choice === 'none' ? undefined : [choice === 'allow', false, true];
                };
                tell();
            });
        } else if ((shop || /shopify|wix/.test(cfg.web || '')) && Date.now() < until) {
            who = cfg.web as string;
            setTimeout(find, 300);
        }
        tell();
    };
    addEventListener('consentPolicyManagerReady', find, { once: true });
    document.addEventListener('consentPolicyChanged', tell);
    // No sale al cargar, solo cuando la persona responde o cambia su respuesta. Los nombres no son los de los métodos.
    document.addEventListener('visitorConsentCollected', (e) => {
        const d = ((e as CustomEvent).detail || {}) as { analyticsAllowed?: boolean; marketingAllowed?: boolean };
        answered(says(d.analyticsAllowed, d.marketingAllowed, 'shopify'));
        tell();
    });
    find();
}
