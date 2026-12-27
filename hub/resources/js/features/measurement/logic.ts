import type { Destination, LinkedInRule, LinkedInSlot, WhatsAppAds } from './api';

/*
 * Lógica pura de Anuncios y conversiones (probada con Vitest): el estado de cada destino en palabras y el interruptor de
 * los «clics que valen» (cta.clicked → Contact, apagado por defecto; modulos.md M06).
 */

/** El evento de los clics en WhatsApp, llamar o escribir. */
export const CTA_EVENT = 'cta.clicked';

export type DestinationState = 'paused' | 'error' | 'missing' | 'spend' | 'test' | 'sending' | 'waiting';

/** ¿Trae el gasto pero no envía ventas? Una cuenta publicitaria sin píxel (0.77.0): es una elección, no una falla. */
export function onlySpend(d: Pick<Destination, 'endpoints' | 'spend_import'>): boolean {
    return d.spend_import && !Object.values(d.endpoints).some(Boolean);
}

/** El ID de la cuenta de anuncios de cada plataforma: de ahí salen el gasto y las audiencias. */
const AD_ACCOUNT: Partial<Record<Destination['platform'], string>> = { meta: 'ad_account_id', google: 'ads_customer_id', tiktok: 'advertiser_id' };

/** Lo que falta elegir: las ventas de la web (`sales`), el gasto y las audiencias (`spend`) o nada. */
export function missingHalf(d: Pick<Destination, 'platform' | 'status' | 'endpoints' | 'spend_import' | 'credentials'>): 'sales' | 'spend' | null {
    const account = AD_ACCOUNT[d.platform];
    if (d.status !== 'active' || account === undefined) return null;
    if (onlySpend(d)) return 'sales';
    return Object.values(d.endpoints).some(Boolean) && !d.credentials[account] ? 'spend' : null;
}

/** Lo que falla, con la parte si se sabe (0.77.0); un error de antes de la actualización no la trae. */
export function destinationErrors(d: Pick<Destination, 'last_error' | 'parts'>): { part: string | null; message: string }[] {
    const parts = d.parts.flatMap((p) => (p.error !== null ? [{ part: p.key, message: p.error }] : []));
    return parts.length > 0 || d.last_error === null ? parts : [{ part: null, message: d.last_error }];
}

/** ¿Hace falta el detalle por envío? Con más de una parte, o si algo falla y se sabe qué. En pausa no se envía nada. */
export function showsParts(d: Pick<Destination, 'status' | 'last_error' | 'parts'>): boolean {
    return d.status === 'active' && (d.parts.length > 1 || destinationErrors(d).some((e) => e.part !== null));
}

/**
 * El estado de un destino, de lo que más urge a lo que menos: pausado, con error, sin datos, solo con el gasto, en prueba,
 * enviando o esperando.
 */
export function destinationState(d: Pick<Destination, 'status' | 'last_error' | 'endpoints' | 'spend_import' | 'test_event_code' | 'last_delivered_at'>): DestinationState {
    if (d.status === 'paused') {
        return 'paused';
    }
    if (d.last_error) {
        return 'error';
    }
    if (!Object.values(d.endpoints).some(Boolean)) {
        return onlySpend(d) ? 'spend' : 'missing';
    }
    if (d.test_event_code) {
        return 'test';
    }
    return d.last_delivered_at ? 'sending' : 'waiting';
}

/** Los eventos con los clics que valen prendidos o apagados (sin repetir ni tocar los demás). */
export function withCta(events: readonly string[], on: boolean): string[] {
    const rest = events.filter((e) => e !== CTA_EVENT);
    return on ? [...rest, CTA_EVENT] : rest;
}

/**
 * Lo que se manda al editar las claves de un destino (0.80.0): lo escrito, y en `clear` los datos públicos que la persona
 * dejó vacíos. Un secreto vacío se conserva: nunca se vuelve a mostrar.
 */
export function credentialChanges(
    fields: readonly { key: string; secret: boolean }[],
    saved: Record<string, string | null>,
    typed: Record<string, string>,
): { credentials: Record<string, string>; clear: string[] } {
    const credentials: Record<string, string> = {};
    const clear: string[] = [];
    for (const { key, secret } of fields) {
        const value = typed[key]?.trim();
        if (value === undefined) continue;
        if (value !== '') credentials[key] = value;
        if (value === '' && !secret && saved[key]) clear.push(key);
    }
    return { credentials, clear };
}

/** Los datos que son de una cuenta de Google Ads: con otra cuenta no sirven. */
const OF_ADS_ACCOUNT = ['ads_login_customer_id', 'conversion_action_purchase', 'conversion_action_lead', 'conversion_action_lead_qualified', 'conversion_action_lead_won', 'conversion_action_contact'];

/** Escribir otra cuenta de Google Ads vacía lo de la anterior (0.80.0); volver a la guardada lo recupera. */
export function typeCredential(typed: Record<string, string>, saved: Record<string, string | null>, key: string, value: string): Record<string, string> {
    const next = { ...typed, [key]: value };
    const account = saved.ads_customer_id;
    if (key !== 'ads_customer_id' || !account) return next;
    for (const field of OF_ADS_ACCOUNT) {
        const before = saved[field] ?? '';
        if (value === account && next[field] === '') next[field] = before;
        else if (value !== account && next[field] === before) next[field] = '';
    }
    return next;
}

/** Las pestañas de Anuncios y conversiones, en orden. */
export const MEASUREMENT_TABS = ['ventas', 'destinos', 'entregas', 'calidad', 'audiencias', 'gasto'] as const;
export type MeasurementTab = (typeof MEASUREMENT_TABS)[number];

/**
 * Las pestañas que tienen algo que mostrar (0.33.0, R13: sin pestañas vacías). «Plataformas» y «Audiencias» siempre
 * (ahí se conecta y se crea); «Chats y ventas» si llegaron chats de anuncios en el periodo (o aún no se sabe), Meta trae
 * el gasto o, en un negocio con agenda, se agendaron citas (0.94.0, `visits`); «Envíos» y «Calidad de los datos» cuando
 * alguna plataforma ya envió algo (o falló al hacerlo); «Gasto en anuncios» si alguna importa el gasto.
 */
export function visibleMeasurementTabs(
    destinations: readonly (Pick<Destination, 'platform' | 'last_delivered_at' | 'last_error' | 'spend_import'> & Partial<Pick<Destination, 'parts'>>)[],
    adChats: number | undefined,
    visits = false,
): MeasurementTab[] {
    const metaSpend = destinations.some((d) => d.platform === 'meta' && d.spend_import);
    const sent = destinations.some((d) => d.last_delivered_at !== null || d.last_error !== null || d.parts?.some((p) => p.sent_at) === true);
    const spend = destinations.some((d) => d.spend_import);
    return MEASUREMENT_TABS.filter((tab) => {
        switch (tab) {
            case 'ventas':
                return adChats === undefined || adChats > 0 || metaSpend || visits;
            case 'entregas':
            case 'calidad':
                return sent;
            case 'gasto':
                return spend;
            default:
                return true;
        }
    });
}

/** La pestaña que se abre: la de la URL si se puede ver; si no, la primera que tiene algo. */
export function measurementTab(raw: string | null, visible: readonly MeasurementTab[]): MeasurementTab {
    const asked = visible.find((tab) => tab === raw);
    return asked ?? visible[0] ?? 'destinos';
}

/**
 * LinkedIn (0.66.0): los eventos de LinkedIn que importan en este destino (los que envía algún evento prendido, más
 * compra y lead siempre), con la regla elegida y si falta. Sin regla, ese evento no se envía.
 */
export function linkedinRows(slots: readonly LinkedInSlot[], enabled: readonly string[]): (LinkedInSlot & { sends: string[]; missing: boolean })[] {
    return slots
        .map((slot) => ({ ...slot, sends: slot.events.filter((e) => enabled.includes(e)) }))
        .filter((slot) => slot.sends.length > 0 || slot.key === 'purchase' || slot.key === 'lead')
        .map((slot) => ({ ...slot, missing: slot.rule === null && slot.sends.length > 0 }));
}

/** Las reglas que sirven para un evento: primero las de su mismo tipo, las prendidas antes que las apagadas. */
export function rulesFor(rules: readonly LinkedInRule[], type: string): LinkedInRule[] {
    const rank = (r: LinkedInRule) => (r.type === type ? 0 : 2) + (r.enabled ? 0 : 1);
    return [...rules].sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
}

/** El nombre de una regla en la lista: solo el nombre, y su número si otra regla se llama igual. */
export function ruleLabel(rule: LinkedInRule, rules: readonly LinkedInRule[]): string {
    const twin = rules.some((r) => r.id !== rule.id && r.name.trim().toLowerCase() === rule.name.trim().toLowerCase());
    return twin ? `${rule.name} (${rule.id})` : rule.name;
}

export type WhatsAppAdsState = 'off' | 'permission' | 'error' | 'unknown' | 'sending' | 'waiting';

/** En qué van los avisos a Meta de los chats de anuncios de WhatsApp; primero lo que hay que arreglar. */
export function whatsAppAdsState(d: Pick<WhatsAppAds, 'enabled' | 'missing_permission' | 'log' | 'last_delivered_at' | 'last_error'>): WhatsAppAdsState {
    if (!d.enabled) return 'off';
    if (d.missing_permission) return 'permission';
    if (d.last_error !== null) return 'error';
    if (!d.log) return 'unknown';
    return d.last_delivered_at !== null ? 'sending' : 'waiting';
}
