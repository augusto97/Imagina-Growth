import type { TFunction } from 'i18next';
import { quickReplyQuery } from './lib';
import type { InboxUpload, QuickReply, QuickReplyPlace, QuickReplyUse } from './types';

/**
 * Respuestas rápidas completas (0.32.0, revisión de módulos C6): lógica pura. El texto puede llevar datos del contacto
 * del chat (`{{ contacto.nombre }}`…), un archivo guardado (el PDF del catálogo, el QR de pago) y la ubicación del
 * local. **La** regla de las variables y de cómo sale cada cosa está en el hub (`QuickReplyContent`, `UseQuickReply`):
 * aquí solo se decide cuándo hace falta preguntarle y se arma lo que se ve.
 */

/** Los tipos que se pueden guardar en una respuesta (los mismos que se envían desde la bandeja). */
export const QUICK_REPLY_KINDS: readonly InboxUpload['kind'][] = ['image', 'document', 'video', 'audio'];

/** Las variables que se ofrecen si el servidor aún no dijo cuáles (las mismas de `QuickReplyContent::VARIABLES`). */
export const DEFAULT_VARIABLES = [
    'contacto.nombre',
    'contacto.apellido',
    'contacto.nombre_completo',
    'contacto.ciudad',
    'contacto.pedidos',
    'contacto.puntos',
    'contacto.nivel',
    'tienda.nombre',
    'tienda.url',
    'tienda.direccion',
    'tienda.whatsapp_url',
] as const;

/** Lo que se muestra en la vista previa de Ajustes (nunca datos reales de nadie). */
export const SAMPLE_VALUES: Record<string, string> = {
    'contacto.nombre': 'Laura',
    'contacto.apellido': 'Gómez',
    'contacto.nombre_completo': 'Laura Gómez',
    'contacto.ciudad': 'Manizales',
    'contacto.pedidos': '3',
    'contacto.puntos': '1.250',
    'contacto.nivel': 'Oro',
    'tienda.nombre': 'Tu negocio',
    'tienda.url': 'https://tunegocio.com',
    'tienda.direccion': 'Cra. 23 # 45-10',
    'tienda.whatsapp_url': 'https://wa.me/573001234567',
};

/** La clave i18n del nombre de una variable: `contacto.nombre` → `inbox.quickReplies.vars.contacto_nombre`. */
export function variableLabelKey(variable: string): string {
    return `inbox.quickReplies.vars.${variable.replace('.', '_')}`;
}

/** Cómo se escribe una variable en el texto. */
export function variableTag(variable: string): string {
    return `{{ ${variable} }}`;
}

/** Pone la variable donde está el cursor (o al final) y dice dónde queda el cursor después. */
export function insertVariable(text: string, variable: string, start: number | null, end: number | null): { text: string; caret: number } {
    const tag = variableTag(variable);
    const from = start ?? text.length;
    const to = end ?? from;
    const before = text.slice(0, from);
    const after = text.slice(to);
    const pad = before !== '' && !/\s$/.test(before) ? ' ' : '';
    const next = `${before}${pad}${tag}${after}`;
    return { text: next, caret: before.length + pad.length + tag.length };
}

/** ¿Hay que pedirle al hub la respuesta para este chat? (datos de la persona, archivo o ubicación). */
export function needsServer(reply: QuickReply): boolean {
    return reply.body.includes('{{') || reply.attachment != null || reply.location != null;
}

/**
 * Pone el texto de la respuesta en el editor: reemplaza el `/atajo` final si lo hay; si no, lo agrega después de lo que
 * ya estaba escrito.
 */
export function placeReplyText(current: string, body: string): string {
    if (quickReplyQuery(current) !== null) {
        return current.replace(/(^|\s)\/[a-z0-9_-]*$/, (_m, space: string) => `${space}${body}`);
    }
    if (current.trim() === '') return body;
    if (body === '') return current;
    return `${current.trimEnd()} ${body}`;
}

/**
 * La vista previa con datos de ejemplo: cada `{{ raíz.dato }}` con su valor y, si está vacío, el `default` del filtro
 * (`{{ contacto.nombre | default: "amigo" }}`). Lo que no se conoce queda vacío, como en el hub.
 */
export function previewBody(body: string, sample: Record<string, string> = SAMPLE_VALUES): string {
    return body.replace(/\{\{\s*([a-z_]+(?:\.[a-z_]+)*)\s*((?:\|[^}]*)?)\}\}/g, (_m, path: string, filters: string) => {
        const value = sample[path] ?? '';
        if (value !== '') return value;
        const fallback = /default:\s*(?:"([^"]*)"|'([^']*)')/.exec(filters);
        return fallback ? (fallback[1] ?? fallback[2] ?? '') : '';
    });
}

/** El texto para leerlo en una lista, con el nombre de cada dato: «Hola [Nombre], tu pedido…» (0.88.0). */
export function namedBody(body: string, t: TFunction): string {
    return body.replace(/\{\{\s*([a-z_]+(?:\.[a-z_]+)*)\s*(?:\|[^}]*)?\}\}/g, (_m, path: string) => `[${t(variableLabelKey(path), { defaultValue: path.split('.').pop() ?? path })}]`);
}

/** ¿El texto usa datos de la persona? (para el aviso «Cada cliente ve su nombre»). */
export function usesVariables(body: string): boolean {
    return /\{\{\s*[a-z_]+\.[a-z_]+/.test(body);
}

function validPlace(lat: number, lng: number): { lat: number; lng: number } | null {
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
    if (lat < -90 || lat > 90 || lng < -180 || lng > 180) return null;
    return { lat: Math.round(lat * 1e7) / 1e7, lng: Math.round(lng * 1e7) / 1e7 };
}

/**
 * Las coordenadas de un enlace de Google Maps o de un texto «5.0689, -75.5174». Acepta `@lat,lng`, `?q=`, `query=`,
 * `ll=`, `destination=` y `!3dlat!4dlng` (el punto exacto del lugar, que gana sobre la vista del mapa). Los enlaces
 * cortos (`maps.app.goo.gl`) no traen coordenadas: null.
 */
export function parseMapsLink(input: string): { lat: number; lng: number } | null {
    const text = input.trim();
    if (text === '') return null;
    const num = '(-?\\d{1,3}(?:\\.\\d+)?)';
    const patterns = [
        new RegExp(`!3d${num}!4d${num}`),
        new RegExp(`[?&](?:q|query|ll|destination)=${num}(?:,|%2C)\\s*${num}`, 'i'),
        new RegExp(`@${num},${num}`),
        new RegExp(`^${num}\\s*,\\s*${num}$`),
    ];
    for (const pattern of patterns) {
        const match = pattern.exec(text);
        if (match) return validPlace(Number(match[1]), Number(match[2]));
    }
    return null;
}

/** El nombre corto de una ubicación: el nombre, la dirección o las coordenadas. */
export function placeLabel(place: QuickReplyPlace): string {
    const name = place.name?.trim() ?? '';
    if (name !== '') return name;
    const address = place.address?.trim() ?? '';
    return address !== '' ? address : `${place.lat}, ${place.lng}`;
}

/** Lo que se guarda: sin nombre ni dirección vacíos. */
export function placeBody(place: { lat: number; lng: number; name?: string | null; address?: string | null } | null): QuickReplyPlace | null {
    if (!place) return null;
    const name = place.name?.trim() ?? '';
    const address = place.address?.trim() ?? '';
    return { lat: place.lat, lng: place.lng, ...(name !== '' ? { name } : {}), ...(address !== '' ? { address } : {}) };
}

/**
 * ¿Se puede guardar? Un atajo y algo que mandar: texto, archivo (el que ya tiene o el elegido) o ubicación. Desde la 0.88.0 puede no mandar
 * nada, si hace algo con el chat.
 */
export function canSaveReply(form: { shortcut: string; body: string }, hasFile: boolean, hasPlace: boolean, hasSteps = false): boolean {
    return form.shortcut.trim() !== '' && (form.body.trim() !== '' || hasFile || hasPlace || hasSteps);
}

/** El aviso cuando el archivo de la respuesta no salió en este chat (null si salió o no tenía). */
export function blockedKey(use: Pick<QuickReplyUse, 'attachment_blocked'>): string | null {
    return use.attachment_blocked ? `inbox.quickReplies.blocked.${use.attachment_blocked}` : null;
}
