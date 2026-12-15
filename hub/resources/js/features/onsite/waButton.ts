import { type BusinessHours, DEFAULT_HOURS, hoursSpan, normalizeHours } from '@/features/settings/hours';
import { readableOn } from '@/lib/brand';
import { hex, readableText } from './launcher';
import type { OnsiteOptions, WaContent, WidgetDesign } from './types';

/*
 * El botón de WhatsApp con contexto (0.30.0, revisión de módulos W9): lo que el editor y la vista previa calculan igual
 * que `PublicWidgetConfig::waContext` en el hub y `igr-w-wa.js` en la tienda.
 */

/** El verde de WhatsApp (`BrandKit::WHATSAPP_GREEN`) y el color de respaldo sin kit de marca (`BrandKit::FALLBACK`). */
export const WA_GREEN = '#13803A';
export const BRAND_FALLBACK = '#4F46E5';

/** Lo de fábrica de `WidgetSchema::waExtras()`: un texto vacío vuelve a esto. */
export const WA_DEFAULTS = {
    open_text: 'Te respondemos en minutos',
    closed_text: 'Te respondemos {cuando}',
    product_text: 'Hola, me interesa {producto}: {url}',
} as const;

type WaOptions = OnsiteOptions['wa_button'];

/**
 * Fondo y texto del botón: el verde de WhatsApp, el color de la marca (sin color guardado, el de respaldo) o, desde la
 * 0.59.0, otro color (`design.launcher_bg` y `launcher_fg`, como `LauncherStyle::customColors`), con el texto legible.
 */
export function waColors(wa: WaContent | undefined, options: WaOptions, design?: Pick<WidgetDesign, 'launcher_bg' | 'launcher_fg'>): { bg: string; fg: string } {
    const custom = wa?.color === 'custom' ? hex(design?.launcher_bg) : null;
    if (custom) return { bg: custom, fg: hex(design?.launcher_fg) ?? readableText(custom, '#FFFFFF') };
    const bg = wa?.color === 'brand' ? (options?.brand_color ?? BRAND_FALLBACK) : (options?.whatsapp_color ?? WA_GREEN);
    return { bg, fg: readableOn(bg) };
}

/**
 * El horario que usa el saludo: el único de Tu negocio (un horario por día desde la 0.34.0) o, sin guardar, el de
 * fábrica; `start` es la apertura más temprana, la que dice el saludo fuera de horario (como `PublicWidgetConfig::waHours`).
 */
export function waHours(options: WaOptions): { hours: BusinessHours; start: string; saved: boolean } {
    const saved = normalizeHours(options?.hours);
    const hours = saved ?? normalizeHours(options?.default_hours) ?? DEFAULT_HOURS;
    return { hours, start: hoursSpan(hours)?.start ?? '08:00', saved: saved !== null };
}

/** «08:00» → «8:00», como lo dice el saludo del hub. */
export function shortHour(hhmm: string): string {
    const [h = '0', m = '00'] = hhmm.split(':');
    return `${String(Number(h) || 0)}:${m.padStart(2, '0').slice(0, 2)}`;
}

const text = (wa: WaContent | undefined, key: keyof typeof WA_DEFAULTS): string => {
    const value = (wa?.[key] ?? '').trim();
    return value !== '' ? value : WA_DEFAULTS[key];
};

/**
 * Los dos saludos de ejemplo: dentro del horario y fuera de él (con `{cuando}` = «mañana a las 8:00»). `when` es la
 * frase traducida («mañana a las {{hour}}») ya con la hora.
 */
export function waGreetings(wa: WaContent | undefined, when: string): { open: string; closed: string } {
    return { open: text(wa, 'open_text'), closed: text(wa, 'closed_text').split('{cuando}').join(when) };
}

/** El texto que llega a WhatsApp desde una ficha de ejemplo (`{producto}` y `{url}`). */
export function waProductSample(wa: WaContent | undefined, product: string, url: string): string {
    return text(wa, 'product_text').split('{producto}').join(product).split('{url}').join(url);
}

/**
 * «Llamar por WhatsApp» (0.36.0): la opción se ve si algún número tiene las llamadas activas, o si ya estaba encendida
 * (para poder apagarla). El hub la saca de `widgets.json` si el número del botón no las tiene.
 */
export function callsOffered(options: OnsiteOptions | undefined, on: boolean | undefined): boolean {
    return options?.calls?.available === true || on === true;
}

/** Los sitios (o el del widget) con un plugin anterior al de «Llamar por WhatsApp». */
export function callOldSites(options: OnsiteOptions | undefined, siteId: string | null): { id: string; name: string; plugin_version: string | null }[] {
    return (options?.calls?.old_sites ?? []).filter((s) => siteId === null || s.id === siteId);
}

/** Los sitios que todavía muestran el botón de antes (sin color, saludo ni producto). Con un sitio elegido, solo ese. */
export function waOldSites(options: WaOptions, siteId: string | null): { id: string; name: string; plugin_version: string | null }[] {
    return (options?.old_sites ?? []).filter((s) => siteId === null || s.id === siteId);
}
