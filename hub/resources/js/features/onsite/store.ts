import type { OnsiteOptions, PopularityMetric, StoreBarMode, WidgetContent, WidgetKind } from './types';

/*
 * Conversión en la tienda (0.55.0, modulos.md M12): la barra de la tienda (envío gratis con progreso, «sale hoy» o cuenta
 * regresiva), el botón de compra fijo, los sugeridos al agregar al carrito y la popularidad de la ficha. Lógica pura del
 * editor (probada en `storeWidgets.test.tsx`), con las mismas reglas que `WidgetValidator` del hub; las piezas están en
 * `editors/StoreEditors.tsx` y la vista previa en `StorePreview.tsx`.
 */

/** Los tipos de conversión (`OnsiteWidget::CONVERSION_KINDS`): no piden datos ni dan cupón y su disparador es inmediato. */
export const CONVERSION_KINDS: readonly WidgetKind[] = ['store_bar', 'sticky_buy', 'cart_suggest', 'popularity'];

export function isConversion(kind: WidgetKind): boolean {
    return CONVERSION_KINDS.includes(kind);
}

/** Los que salen solo en la ficha del producto: el validador fuerza `page_types = ['product']`. */
export const PRODUCT_PAGE_KINDS: readonly WidgetKind[] = ['sticky_buy', 'popularity'];

export function onProductPage(kind: WidgetKind): boolean {
    return PRODUCT_PAGE_KINDS.includes(kind);
}

/** Los que no tienen límite de veces: son parte de la ficha (el botón fijo y la popularidad). */
export function hasFrequency(kind: WidgetKind): boolean {
    return !['embedded_form', 'wa_widget', 'web_chat', ...PRODUCT_PAGE_KINDS].includes(kind);
}

export const STORE_BAR_MODES: readonly StoreBarMode[] = ['free_shipping', 'ships_today', 'countdown'];
export const POPULARITY_METRICS: readonly PopularityMetric[] = ['sold_30d', 'sold_7d', 'views_30d'];
/** Días de despacho: 1 = lunes … 7 = domingo (ISO); de fábrica, de lunes a viernes. */
export const SHIP_DAYS = [1, 2, 3, 4, 5, 6, 7] as const;
export const DEFAULT_SHIP_DAYS = [1, 2, 3, 4, 5];
export const DEFAULT_CUTOFF = '14:00';
/** Límites de `WidgetValidator`: textos de la barra, botón, título de los sugeridos, productos y la cifra mínima. */
export const STORE_LIMITS = { barText: 160, barCta: 40, stickyCta: 40, suggestTitle: 80, suggestCta: 30, popularityText: 120, minFloor: 3, minMax: 1000, minDefault: 5, limitMax: 4, limitDefault: 3 } as const;
/** Por ciudad: hasta 30, cada una de hasta 80 caracteres. */
export const CITIES = { max: 30, length: 80 } as const;

/** Los textos de fábrica de la barra por modo (`WidgetSchema::storeBarTexts`), ya traducidos. */
export type StoreBarTexts = Record<StoreBarMode, { text: string; done_text: string }>;

export function storeBarMode(content: Pick<WidgetContent, 'mode'>): StoreBarMode {
    return content.mode && STORE_BAR_MODES.includes(content.mode) ? content.mode : 'free_shipping';
}

/**
 * Cambiar el modo de la barra: un texto que la persona no cambió (vacío o igual al de fábrica de cualquier modo) pasa
 * al del modo nuevo; uno escrito por ella se queda. Así se puede ir y volver entre modos sin perder lo escrito.
 */
export function switchStoreBarMode(content: WidgetContent, mode: StoreBarMode, defaults: StoreBarTexts): Partial<WidgetContent> {
    const untouched = (value: string | undefined, key: 'text' | 'done_text') => {
        const v = (value ?? '').trim();
        return v === '' || STORE_BAR_MODES.some((m) => defaults[m][key].trim() === v);
    };
    return {
        mode,
        text: untouched(content.text, 'text') ? defaults[mode].text : content.text,
        done_text: untouched(content.done_text, 'done_text') ? defaults[mode].done_text : content.done_text,
        cutoff: content.cutoff || DEFAULT_CUTOFF,
        ship_days: Array.isArray(content.ship_days) ? content.ship_days : DEFAULT_SHIP_DAYS,
    };
}

export function popularityMetric(content: Pick<WidgetContent, 'metric'>): PopularityMetric {
    return content.metric && POPULARITY_METRICS.includes(content.metric) ? content.metric : 'sold_30d';
}

/** Lo mismo para la popularidad (`WidgetSchema::popularityTexts`): el texto de fábrica sigue a la cifra si no se cambió. */
export function switchPopularityMetric(content: WidgetContent, metric: PopularityMetric, defaults: Record<PopularityMetric, string>): Partial<WidgetContent> {
    const v = (content.text ?? '').trim();
    const untouched = v === '' || POPULARITY_METRICS.some((m) => defaults[m].trim() === v);
    return { metric, text: untouched ? defaults[metric] : content.text };
}

/** Los días de despacho en orden y sin repetir (solo 1 a 7). */
export function toggleShipDay(days: readonly number[] | undefined, day: number, on: boolean): number[] {
    const set = new Set((days ?? DEFAULT_SHIP_DAYS).filter((d) => Number.isInteger(d) && d >= 1 && d <= 7));
    if (on) set.add(day);
    else set.delete(day);
    return [...set].sort((a, b) => a - b);
}

/** La cifra mínima válida de la popularidad: entera, de 3 a 1000 (vacía o rara, 5). */
export function popularityMin(value: unknown): number {
    const n = Math.round(Number(value));
    if (!Number.isFinite(n) || n <= 0) return STORE_LIMITS.minDefault;
    return Math.min(STORE_LIMITS.minMax, Math.max(STORE_LIMITS.minFloor, n));
}

/** Cuántos productos sugerir: 1 a 4 (de fábrica, 3). */
export function suggestLimit(value: unknown): number {
    const n = Math.round(Number(value));
    return Number.isFinite(n) && n >= 1 ? Math.min(STORE_LIMITS.limitMax, n) : STORE_LIMITS.limitDefault;
}

/** ¿Falta algo para activarla? (lo mismo que revisa el hub al activar). */
export type StoreBarProblem = 'amount' | 'days' | 'cutoff' | 'ends' | 'ended' | null;

export function storeBarProblem(content: WidgetContent, endsAt: string | null, now: number = Date.now()): StoreBarProblem {
    const mode = storeBarMode(content);
    if (mode === 'free_shipping') return Number(content.amount ?? 0) > 0 ? null : 'amount';
    if (mode === 'ships_today') {
        if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(content.cutoff ?? '')) return 'cutoff';
        return (content.ship_days ?? []).length > 0 ? null : 'days';
    }
    if (!endsAt) return 'ends';
    return new Date(endsAt).getTime() > now ? null : 'ended';
}

/** Quita tildes y pasa a minúsculas, como compara el navegador las ciudades. */
export function cityKey(city: string): string {
    return city
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .trim()
        .toLowerCase();
}

/** Las ciudades para guardar: recortadas a 80, sin vacías ni repetidas (sin importar mayúsculas ni tildes) y hasta 30. */
export function cleanCities(list: readonly string[], max: number = CITIES.max): string[] {
    const out: string[] = [];
    const seen = new Set<string>();
    for (const raw of list) {
        const city = raw.trim().slice(0, CITIES.length).trim();
        const key = cityKey(city);
        if (key === '' || seen.has(key)) continue;
        seen.add(key);
        out.push(city);
    }
    return out.slice(0, max);
}

/** Lo escrito en el campo (una por línea o separadas por comas) → la lista para guardar (`max`: sin tope, para contarlas). */
export function citiesFromText(text: string, max: number = CITIES.max): string[] {
    return cleanCities(text.split(/[\n,;]/), max);
}

/** Los sitios del widget con un plugin anterior al que trae estos widgets (`conversion_widgets`): ahí no se muestran. */
export function conversionOldSites(options: OnsiteOptions | undefined, siteId: string | null): { plugin: string; sites: { id: string; name: string; plugin_version: string | null }[] } | null {
    const info = options?.conversion_widgets;
    if (!info) return null;
    const sites = info.old_sites.filter((s) => siteId === null || s.id === siteId);
    return sites.length > 0 ? { plugin: info.plugin, sites } : null;
}

/** Llena {faltan}, {minimo}, {tiempo}, {dia} y {n} (llaves sencillas, como el navegador); lo demás queda como está. */
export function fillStoreText(text: string, vars: Partial<Record<'faltan' | 'minimo' | 'tiempo' | 'dia' | 'n', string>>): string {
    return text.replace(/\{(faltan|minimo|tiempo|dia|n)\}/g, (all, k: keyof typeof vars) => vars[k] ?? all);
}

/** La cuenta regresiva como la escribe el navegador: «2 d 03:15:20» o «03:15:20». */
export function countdownText(ms: number): string {
    const total = Math.max(0, Math.floor(ms / 1000));
    const days = Math.floor(total / 86_400);
    const pad = (n: number) => String(n).padStart(2, '0');
    const clock = `${pad(Math.floor((total % 86_400) / 3600))}:${pad(Math.floor((total % 3600) / 60))}:${pad(total % 60)}`;
    return days > 0 ? `${days} d ${clock}` : clock;
}

/** Montos de ejemplo de la vista previa en la moneda del espacio de trabajo (un producto y el mínimo de envío gratis). */
export function samplePrices(currency: string): { product: number; freeShipping: number } {
    switch (currency.toUpperCase()) {
        case 'COP':
            return { product: 89_900, freeShipping: 150_000 };
        case 'MXN':
            return { product: 499, freeShipping: 999 };
        default:
            return { product: 29, freeShipping: 50 };
    }
}

/** El botón de la barra: solo con texto y un enlace válido (https o una ruta del sitio), como el navegador. */
export function storeBarButton(content: { cta?: string; url?: string }): string | null {
    const cta = (content.cta ?? '').trim();
    const url = (content.url ?? '').trim();
    return cta !== '' && (/^https:\/\/\S+$/i.test(url) || /^\/\S*$/.test(url)) ? cta : null;
}
