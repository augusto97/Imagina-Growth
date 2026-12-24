import type { TFunction } from 'i18next';
import { datesLast } from '@/features/gallery/order';
import type { GalleryEntry } from '@/features/gallery/types';
import type { TemplateSummary } from '@/features/templates/api';
import type { CampaignPatch } from './api';
import { couponBody, couponDraft } from './coupon';
import { hasMessage, type WizardStep } from './wizard';
import type { AbConfig, CampaignChannel, CampaignDetail, CampaignMessage, CouponBody, MessageKey, Variant, VariantKey } from './types';

/*
 * El mensaje de cada versión de una campaña (0.62.0): es de la campaña, se elige en una galería («¿Qué les dices?») y
 * se edita como un paso más del asistente («Tu mensaje»). Lógica pura con pruebas.
 */

export const VARIANT_KEYS: VariantKey[] = ['A', 'B', 'C', 'D'];

/** Cuántas de «Tus plantillas» se ven antes de «Mostrar más». */
export const LIBRARY_PAGE = 12;

/** Las versiones de la campaña: con prueba A/B, las suyas; sin ella, una sola «A» con el mensaje de la campaña. */
export function variantsOf(c: Pick<CampaignDetail, 'template_id' | 'variants'>): Variant[] {
    if (c.variants.length > 1) return c.variants;
    return [{ key: 'A', template_id: c.template_id ?? c.variants[0]?.template_id ?? null, weight: 1 }];
}

/** El mensaje de una versión, o null si todavía no tiene. */
export function messageOf(c: Pick<CampaignDetail, 'messages'>, key: MessageKey): CampaignMessage | null {
    return (c.messages ?? []).find((m) => m.variant === key) ?? null;
}

/** La siguiente letra libre para «Probar otra versión», o null si ya están las cuatro. */
export function nextVariantKey(variants: Pick<Variant, 'key'>[]): VariantKey | null {
    return VARIANT_KEYS.find((k) => !variants.some((v) => v.key === k)) ?? null;
}

/** La versión de la dirección (`?variante=B`): una que existe o, si no, la «A». */
export function variantFromParam(value: string | null, variants: Pick<Variant, 'key'>[]): VariantKey {
    return variants.find((v) => v.key === value)?.key ?? 'A';
}

/** Cómo se escribe en la dirección el mensaje sin cupón (0.94.0). */
const PLAIN_PARAM = 'sin-cupon';

/** El mensaje de la dirección o de un aviso del hub: el que va sin cupón, si la campaña lo tiene, o el de una versión. */
export function messageKeyFrom(value: string | null, c: Pick<CampaignDetail, 'template_id' | 'variants' | 'coupon_need'>): MessageKey {
    if (c.coupon_need && (value === PLAIN_PARAM || value === 'plain')) return 'plain';
    return variantFromParam(value, variantsOf(c));
}

/** «Variante B» o «Sin cupón». */
export function messageLabel(t: TFunction, key: string): string {
    return key === 'plain' ? t('couponNeed.version.plain') : t('campaigns.content.variant', { key });
}

/** La dirección de un paso del asistente (la «A» no se escribe). */
export function wizardParams(step: WizardStep, variant?: MessageKey | null): Record<string, string> {
    if (step === 'audience') return {};
    return variant && variant !== 'A' ? { paso: step, variante: variant === 'plain' ? PLAIN_PARAM : variant } : { paso: step };
}

/** Para buscar sin mayúsculas ni tildes: «Campaña» y «campana» son lo mismo. */
export function fold(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLocaleLowerCase('es');
}

/** ¿Se puede mandar tal cual? Correo y SMS siempre; WhatsApp, aprobada por Meta (o con texto si solo hay número no oficial). */
export function libraryUsable(tpl: Pick<TemplateSummary, 'channel' | 'wa_status' | 'preview' | 'excerpt'>, textOnly = false): boolean {
    if (tpl.channel !== 'whatsapp') return true;
    if (textOnly) return (tpl.preview ?? tpl.excerpt ?? '').trim() !== '';
    return tpl.wa_status === 'APPROVED';
}

function forCampaigns(tpl: TemplateSummary, channel: CampaignChannel): boolean {
    return tpl.channel === channel && tpl.category === 'marketing' && tpl.status !== 'archived' && !tpl.campaign_id;
}

/** Habla de un carrito, un pedido o una cita, con un respaldo para cuando no lo hay: sirve, pero va al final. */
function aboutOther(tpl: TemplateSummary): boolean {
    return (tpl.about ?? []).some((d) => d !== 'cupon');
}

/** Cuántas del canal son solo para automatizaciones, para decir por qué no salen en la galería. */
export function automationOnlyCount(templates: TemplateSummary[], channel: CampaignChannel): number {
    return templates.filter((tpl) => forCampaigns(tpl, channel) && tpl.automation_only).length;
}

/**
 * «Tus plantillas» en la galería: las de Plantillas del canal, de marketing y sin archivar (los mensajes de otras
 * campañas no salen), con la búsqueda en el nombre, el asunto y el texto. Las que son solo para automatizaciones (necesitan
 * un carrito, un pedido o una cita, 0.84.0) no salen: a todas las personas les llegaría vacío. En WhatsApp, primero las que
 * se pueden mandar ya; después, las que no hablan de esos datos y, entre ellas, las más recientes.
 */
export function libraryChoices(templates: TemplateSummary[], { channel, textOnly = false, q = '' }: { channel: CampaignChannel; textOnly?: boolean; q?: string }): TemplateSummary[] {
    const needle = fold(q.trim());
    return templates
        .filter((tpl) => forCampaigns(tpl, channel) && !tpl.automation_only)
        .filter((tpl) => needle === '' || fold([tpl.name, tpl.subject, tpl.excerpt, tpl.preview].filter((s) => s).join(' ')).includes(needle))
        .map((tpl, i) => ({ tpl, i, usable: libraryUsable(tpl, textOnly) }))
        .sort((a, b) => Number(b.usable) - Number(a.usable) || Number(aboutOther(a.tpl)) - Number(aboutOther(b.tpl)) || (b.tpl.updated_at ?? '').localeCompare(a.tpl.updated_at ?? '') || a.i - b.i)
        .map((row) => row.tpl);
}

/** «Diseños listos»: los de la galería del canal hechos para campañas (los de las automatizaciones no salen) y al final los de cada fecha. SMS no tiene. */
export function designChoices(entries: GalleryEntry[], channel: CampaignChannel, q = ''): GalleryEntry[] {
    if (channel === 'sms') return [];
    const needle = fold(q.trim());
    return entries
        .filter((e) => e.flow === null && e.channel === channel && e.category === 'marketing' && (needle === '' || fold(`${e.name} ${e.description}`).includes(needle)))
        .sort(datesLast);
}

/** Elegir otro mensaje para la versión: `own` borra el suyo; `library` deja de usar la plantilla de Plantillas (no se borra). */
export function replaceKind(current: Pick<CampaignMessage, 'owned'> | null): 'own' | 'library' | null {
    if (current === null) return null;
    return current.owned ? 'own' : 'library';
}

/** ¿Cambiar de canal quita el mensaje? Solo si ya tiene uno y el canal es otro. */
export function channelChangeLoses(c: Pick<CampaignDetail, 'channel' | 'template_id' | 'variants'>, next: CampaignChannel): boolean {
    return next !== c.channel && hasMessage(c);
}

/** El nombre del mensaje para los resúmenes: el de la versión A (o el primero que haya). */
export function messageSummaryName(c: Pick<CampaignDetail, 'messages'>): string | null {
    const messages = c.messages ?? [];
    return (messages.find((m) => m.variant === 'A') ?? messages[0])?.name ?? null;
}

/** `{{ cupon.codigo }}` con o sin espacios y filtros (la misma regla de la revisión del hub). */
export function mentionsCouponCode(text: string | null | undefined): boolean {
    return /\{\{-?\s*cupon\.codigo\b/.test(text ?? '');
}

/**
 * Las pistas del cupón para los mensajes de la campaña: lo que dice el hub de cada uno y, para el que se está editando,
 * lo que tiene el editor ahora (aunque no se haya guardado).
 */
export function messageCouponHints(messages: CampaignMessage[], live?: { id: string; shows_coupon: boolean } | null): { id: string; shows_coupon?: boolean }[] {
    return messages.map((m) => {
        if (live && live.id === m.id) return { id: m.id, shows_coupon: live.shows_coupon };
        return m.shows_coupon === undefined ? { id: m.id } : { id: m.id, shows_coupon: m.shows_coupon };
    });
}

/** Lo que se configura debajo del mensaje: el cupón, la prueba A/B (null sin ella) y el grupo de control. */
export interface MessageExtras {
    coupon: CouponBody | null;
    ab: AbConfig | null;
    holdout: number;
}

/**
 * Lo que cambió del cupón, la prueba A/B y el grupo de control para «Guardar y seguir», o null si nada cambió (así no
 * se toca la campaña de balde: guardarla invalida la revisión y deja de esperar a Meta).
 */
export function extrasPatch(c: Pick<CampaignDetail, 'coupon' | 'ab_config' | 'holdout_pct'>, next: MessageExtras): CampaignPatch | null {
    const patch: CampaignPatch = {};
    if (JSON.stringify(couponBody(couponDraft(c.coupon))) !== JSON.stringify(next.coupon)) patch.coupon = next.coupon;
    const ab = c.ab_config ? { sample_pct: c.ab_config.sample_pct, metric: c.ab_config.metric, wait_hours: c.ab_config.wait_hours } : null;
    const nextAb = next.ab ? { sample_pct: next.ab.sample_pct, metric: next.ab.metric, wait_hours: next.ab.wait_hours } : null;
    if (JSON.stringify(ab) !== JSON.stringify(nextAb)) patch.ab_config = next.ab;
    if (c.holdout_pct !== next.holdout) patch.holdout_pct = next.holdout;
    return Object.keys(patch).length > 0 ? patch : null;
}
