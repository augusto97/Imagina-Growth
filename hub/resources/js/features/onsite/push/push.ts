/*
 * Avisos del navegador a compradores (0.57.0, «Push web a compradores»; docs/modulos.md M07, M12 y M16). La lógica pura
 * que usan los ajustes de «En tu web» (`PushPage.tsx`), «Avísame» (los textos del aviso por tipo), el paso «Aviso del
 * navegador» de las automatizaciones (`send_push`) y el perfil del contacto. Las reglas de verdad son del hub
 * (`Messaging\Push\ShopperPush`, `PushPayload`, `SendPolicy`): aquí solo se valida lo que la pantalla puede decir antes
 * de guardar y se arma la vista previa con datos de ejemplo.
 */

import { parseApiDate } from '@/lib/format';

export type PushSource = 'cart' | 'watch' | 'prompt';
export type PushBrowser = 'chrome' | 'edge' | 'firefox' | 'samsung' | 'opera' | 'other';
export type PushPlatform = 'android' | 'windows' | 'mac' | 'linux' | 'other';
export type PushLink = 'cart' | 'product' | 'store' | 'url';

export interface PushPrompt {
    title: string;
    body: string;
    accept: string;
    dismiss: string;
}

/** Lo que se guarda (`PUT onsite/push`). */
export interface PushSettings {
    enabled: boolean;
    ask: { cart: boolean; watch: boolean };
    prompt: PushPrompt;
}

export interface PushLimits {
    title: number;
    body: number;
    button: number;
    per_day: number;
    per_week: number;
}

export interface PushStats {
    days: number;
    active: number;
    new: Record<PushSource, number>;
    unsubscribed: number;
    expired: number;
    sent: number;
    clicked: number;
    sales: { count: number; amount: string; currency: string };
    /** La última vez que el servicio de avisos de un navegador pidió esperar (429), o null. */
    rate_limited_at: string | null;
}

export interface PushOldSite {
    id: string;
    name: string;
    plugin_version: string | null;
}

/** `GET onsite/push` (y la respuesta de `PUT`). */
export interface PushOverview {
    settings: PushSettings;
    limits: PushLimits;
    available: boolean;
    unavailable_reason: 'no_store' | 'plan' | null;
    plugin: { min: string; old_sites: PushOldSite[] };
    stats: PushStats;
}

/** Los topes de fábrica de `ShopperPush::normalize()` y de `SendPolicy` (por si el hub no los manda). */
export const DEFAULT_LIMITS: PushLimits = { title: 60, body: 160, button: 24, per_day: 1, per_week: 3 };

/** Lo que cabe en el aviso que llega al navegador (`PushPayload::build`: título 60, texto 140). */
export const NOTIFICATION_LIMITS = { title: 60, body: 140 } as const;

/** El plugin que trae el service worker y la tarjeta (`PluginRelease::SHOPPER_PUSH`). */
export const PUSH_PLUGIN_MIN = '0.1.20';

/** Cuántos días se avisa de que un navegador frenó los envíos (un 429 viejo ya no dice nada). */
export const RATE_LIMIT_RECENT_DAYS = 7;

export const PROMPT_FIELDS = ['title', 'body', 'accept', 'dismiss'] as const;
export type PromptField = (typeof PROMPT_FIELDS)[number];

export const PUSH_LINKS: readonly PushLink[] = ['cart', 'product', 'store', 'url'];

const BROWSERS: readonly PushBrowser[] = ['chrome', 'edge', 'firefox', 'samsung', 'opera', 'other'];
const PLATFORMS: readonly PushPlatform[] = ['android', 'windows', 'mac', 'linux', 'other'];
const SOURCES: readonly PushSource[] = ['cart', 'watch', 'prompt'];

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const str = (v: unknown): string => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : '');
const num = (v: unknown): number => (typeof v === 'number' && Number.isFinite(v) ? v : 0);
const pos = (v: unknown, fallback: number): number => (typeof v === 'number' && Number.isFinite(v) && v > 0 ? v : fallback);

/** Los topes que mandó el hub sobre los de fábrica. */
export function limitsOf(limits: Partial<PushLimits> | null | undefined): PushLimits {
    const l = limits ?? {};
    return {
        title: pos(l.title, DEFAULT_LIMITS.title),
        body: pos(l.body, DEFAULT_LIMITS.body),
        button: pos(l.button, DEFAULT_LIMITS.button),
        per_day: pos(l.per_day, DEFAULT_LIMITS.per_day),
        per_week: pos(l.per_week, DEFAULT_LIMITS.per_week),
    };
}

/** El largo máximo de cada texto de la tarjeta: el título, el texto y los dos botones. */
export function promptLimit(field: PromptField, limits: PushLimits): number {
    return field === 'title' ? limits.title : field === 'body' ? limits.body : limits.button;
}

/** Los ajustes tal como llegan, completos (un hub de antes o un campo faltante no rompen la pantalla). */
export function settingsOf(raw: Partial<PushSettings> | null | undefined): PushSettings {
    const s = raw ?? {};
    const prompt: Partial<PushPrompt> = s.prompt ?? {};
    return {
        enabled: s.enabled === true,
        ask: { cart: s.ask?.cart !== false, watch: s.ask?.watch !== false },
        prompt: { title: str(prompt.title), body: str(prompt.body), accept: str(prompt.accept), dismiss: str(prompt.dismiss) },
    };
}

/** Las cifras de 30 días completas (en cero lo que falte). */
export function statsOf(raw: Partial<PushStats> | null | undefined, currency: string): PushStats {
    const s = raw ?? {};
    const fresh: Partial<Record<PushSource, number>> = s.new ?? {};
    return {
        days: pos(s.days, 30),
        active: num(s.active),
        new: { cart: num(fresh.cart), watch: num(fresh.watch), prompt: num(fresh.prompt) },
        unsubscribed: num(s.unsubscribed),
        expired: num(s.expired),
        sent: num(s.sent),
        clicked: num(s.clicked),
        sales: { count: num(s.sales?.count), amount: str(s.sales?.amount) || '0', currency: str(s.sales?.currency) || currency },
        rate_limited_at: typeof s.rate_limited_at === 'string' && s.rate_limited_at !== '' ? s.rate_limited_at : null,
    };
}

/** Los sitios con un plugin anterior al que trae los avisos (sin la lista, ninguno). */
export function pluginOf(raw: Partial<PushOverview['plugin']> | null | undefined): PushOverview['plugin'] {
    // Lo que llega se revisa como desconocido: un elemento sin ID no se muestra.
    const sites: unknown[] = Array.isArray(raw?.old_sites) ? raw.old_sites : [];
    return { min: str(raw?.min) || PUSH_PLUGIN_MIN, old_sites: sites.filter((s): s is PushOldSite => isRecord(s) && typeof s.id === 'string') };
}

/** Los suscritos nuevos del periodo, de todas las fuentes. */
export function newTotal(stats: Pick<PushStats, 'new'>): number {
    return SOURCES.reduce((acc, s) => acc + stats.new[s], 0);
}

/** Qué parte de los avisos enviados recibió un clic (null sin envíos: no se inventa una tasa). */
export function clickRate(stats: Pick<PushStats, 'sent' | 'clicked'>): number | null {
    return stats.sent > 0 ? Math.min(1, stats.clicked / stats.sent) : null;
}

/** ¿Un navegador frenó los envíos hace poco? (Chrome responde 429 a quien manda demasiados avisos.) */
export function rateLimitedRecently(at: string | null | undefined, now: number = Date.now(), days: number = RATE_LIMIT_RECENT_DAYS): boolean {
    if (!at) return false;
    const then = parseApiDate(at).getTime();
    if (Number.isNaN(then)) return false;
    return now - then <= days * 86_400_000 && then - now <= 86_400_000;
}

export type FieldProblem = { problem: 'required' | 'tooLong'; max: number };

/** Lo que falta o sobra en los textos de la tarjeta antes de guardar (el hub vuelve a revisar con sus topes). */
export function promptProblems(prompt: PushPrompt, limits: PushLimits): Partial<Record<PromptField, FieldProblem>> {
    const out: Partial<Record<PromptField, FieldProblem>> = {};
    for (const field of PROMPT_FIELDS) {
        const value = prompt[field].trim();
        const max = promptLimit(field, limits);
        if (value === '') {
            out[field] = { problem: 'required', max };
        } else if (value.length > max) {
            out[field] = { problem: 'tooLong', max };
        }
    }
    return out;
}

/** Lo que se manda al guardar: los textos sin espacios de más. */
export function settingsBody(s: PushSettings): PushSettings {
    return {
        enabled: s.enabled,
        ask: { cart: s.ask.cart, watch: s.ask.watch },
        prompt: { title: s.prompt.title.trim(), body: s.prompt.body.trim(), accept: s.prompt.accept.trim(), dismiss: s.prompt.dismiss.trim() },
    };
}

/** ¿Cambió algo frente a lo guardado? */
export function settingsDirty(draft: PushSettings, saved: PushSettings): boolean {
    return JSON.stringify(settingsBody(draft)) !== JSON.stringify(settingsBody(saved));
}

/** Los errores del hub (422 por campo: `prompt.title`, `ask.cart`…) por el campo de la pantalla. */
export function serverFieldErrors(fieldErrors: Record<string, string>): Partial<Record<PromptField | 'enabled' | 'ask', string>> {
    const out: Partial<Record<PromptField | 'enabled' | 'ask', string>> = {};
    for (const [key, message] of Object.entries(fieldErrors)) {
        const field = key.replace(/^settings\./, '');
        const prompt = /^prompt\.(title|body|accept|dismiss)$/.exec(field);
        if (prompt) {
            out[prompt[1] as PromptField] ??= message;
        } else if (field === 'enabled') {
            out.enabled ??= message;
        } else if (field.startsWith('ask')) {
            out.ask ??= message;
        }
    }
    return out;
}

/** Recorta como el hub: si no cabe, hasta el tope con «…» al final. */
export function clip(text: string, max: number): string {
    const clean = text.replace(/\s+/g, ' ').trim();
    if (clean.length <= max) return clean;
    return `${clean.slice(0, Math.max(0, max - 1)).trimEnd()}…`;
}

/** «producto.nombre» → «nombre»; lo que no conoce la vista previa se ve con su último nombre entre corchetes. */
function placeholder(path: string): string {
    const last = path.split('.').filter(Boolean).at(-1) ?? path;
    return `[${last.replace(/_/g, ' ')}]`;
}

/**
 * El texto con las variables Liquid llenas con datos de ejemplo (`{{ producto.nombre }}` → «Tenis urbanos»). Respeta
 * `| default: '…'` cuando la variable no tiene ejemplo y quita las etiquetas `{% %}`. Es solo para la vista previa: el
 * hub arma el texto real con `LiquidSandbox` y `TemplateContext`.
 */
export function fillSample(text: string, vars: Readonly<Record<string, string>>): string {
    return text
        .replace(/\{%-?[\s\S]*?-?%\}/g, '')
        .replace(/\{\{-?\s*([\s\S]*?)\s*-?\}\}/g, (_, expression: string) => {
            const [rawPath = '', ...filters] = expression.split('|');
            const path = rawPath.trim();
            const value = vars[path];
            if (value !== undefined && value !== '') return value;
            for (const filter of filters) {
                const m = /^\s*default\s*:\s*(['"])(.*)\1\s*$/.exec(filter);
                if (m) return m[2] ?? '';
            }
            return placeholder(path);
        })
        .replace(/\s+/g, ' ')
        .trim();
}

/** El aviso como llega al navegador: con los datos de ejemplo y recortado a lo que cabe. */
export function notificationSample(title: string, body: string, vars: Readonly<Record<string, string>>, limits: { title: number; body: number } = NOTIFICATION_LIMITS): { title: string; body: string } {
    return { title: clip(fillSample(title, vars), limits.title), body: clip(fillSample(body, vars), limits.body) };
}

/** El precio de ejemplo de un producto en la moneda del espacio de trabajo. */
export function samplePrice(currency: string): number {
    return ({ COP: 189_900, MXN: 1_299, USD: 59, VES: 2_150, VED: 2_150 } as Record<string, number>)[currency] ?? 100;
}

/* ---------- El paso «Aviso del navegador» (`send_push`) ---------- */

export interface PushNodeConfig {
    title: string;
    body: string;
    link: PushLink;
    url: string;
}

export const PUSH_NODE_DEFAULTS = (): Record<string, unknown> => ({ title: '', body: '', link: 'cart' });

export function isHttpsUrl(value: string): boolean {
    try {
        const url = new URL(value.trim());
        return url.protocol === 'https:' && url.hostname !== '';
    } catch {
        return false;
    }
}

/** La configuración del paso con lo que falte de fábrica. */
export function pushNodeConfig(c: Record<string, unknown>): PushNodeConfig {
    const link = str(c.link);
    return { title: str(c.title), body: str(c.body), link: (PUSH_LINKS as readonly string[]).includes(link) ? (link as PushLink) : 'cart', url: str(c.url) };
}

/** Los destinos que ofrece el hub (`flows/options` → `links`), solo los conocidos y en su orden; sin la lista, todos. */
export function nodeLinks(option: { links?: unknown } | undefined): PushLink[] {
    const list = Array.isArray(option?.links) ? option.links.map((x) => String(x)) : [];
    const known = PUSH_LINKS.filter((l) => list.includes(l));
    return known.length > 0 ? known : [...PUSH_LINKS];
}

/** Los topes del paso que manda el hub (`flows/options` → `limits`), o los del aviso. */
export function nodeLimits(option: { limits?: unknown } | undefined): { title: number; body: number } {
    const l = (option?.limits ?? {}) as { title?: unknown; body?: unknown };
    return { title: pos(l.title, NOTIFICATION_LIMITS.title), body: pos(l.body, NOTIFICATION_LIMITS.body) };
}

export type PushNodeProblem = 'title' | 'body' | 'url';

/** Lo que le falta al paso para enviar (lo mismo que exige `GraphValidator::pushConfig`). */
export function pushNodeProblems(c: Record<string, unknown>): PushNodeProblem[] {
    const cfg = pushNodeConfig(c);
    const out: PushNodeProblem[] = [];
    if (cfg.title.trim() === '') out.push('title');
    if (cfg.body.trim() === '') out.push('body');
    if (cfg.link === 'url' && !isHttpsUrl(cfg.url)) out.push('url');
    return out;
}

/* ---------- «Avísame» por el navegador ---------- */

/** El título y el texto de un aviso del navegador (`templates.{kind}.push` de «Avísame»). */
export interface PushText {
    title: string;
    body: string;
}

/** El texto `push` de un tipo de «Avísame»; vacío si el hub no lo manda (antes de la 0.57.0). */
export function pushTextOf(raw: unknown): PushText {
    const r = isRecord(raw) ? raw : {};
    return { title: typeof r.title === 'string' ? r.title : '', body: typeof r.body === 'string' ? r.body : '' };
}

/** Lo que falta o sobra en un título y un texto de aviso (60 y 140 por defecto). */
export function pushTextProblems(text: PushText, limits: { title: number; body: number } = NOTIFICATION_LIMITS): Partial<Record<keyof PushText, FieldProblem>> {
    const out: Partial<Record<keyof PushText, FieldProblem>> = {};
    for (const field of ['title', 'body'] as const) {
        const value = text[field].trim();
        const max = limits[field];
        if (value === '') {
            out[field] = { problem: 'required', max };
        } else if (value.length > max) {
            out[field] = { problem: 'tooLong', max };
        }
    }
    return out;
}

/**
 * Si «Avísame» puede ofrecer el navegador: el contrato pone `push_available` junto a los ajustes del resumen; se lee en
 * los dos lugares y, si no llega, se toma como apagado.
 */
export function watchPushAvailable(summary: { push_available?: unknown; settings?: { push_available?: unknown } | null }): boolean {
    return summary.settings?.push_available === true || summary.push_available === true;
}

/* ---------- El perfil del contacto ---------- */

export interface PushBrowserRow {
    browser: string;
    platform: string;
    source: string;
    /** Desde cuándo (fecha de la suscripción). */
    since: string | null;
}

/** `push` de `GET contacts/{id}`: cuántas suscripciones activas y de qué navegador. */
export interface ContactPush {
    active: number;
    browsers: PushBrowserRow[];
}

export function browserKey(value: string | null | undefined): PushBrowser {
    return (BROWSERS as readonly string[]).includes(value ?? '') ? (value as PushBrowser) : 'other';
}

export function platformKey(value: string | null | undefined): PushPlatform {
    return (PLATFORMS as readonly string[]).includes(value ?? '') ? (value as PushPlatform) : 'other';
}

export function sourceKey(value: string | null | undefined): PushSource | null {
    return (SOURCES as readonly string[]).includes(value ?? '') ? (value as PushSource) : null;
}

/** El `push` del perfil completo (un hub de antes no lo manda: sin suscripciones). */
export function contactPushOf(raw: Partial<ContactPush> | null | undefined): ContactPush {
    const rows: unknown[] = Array.isArray(raw?.browsers) ? raw.browsers : [];
    const browsers = rows.filter((b): b is PushBrowserRow => isRecord(b));
    return { active: Math.max(num(raw?.active), 0), browsers };
}

/** ¿Hay algo que contar en el periodo? Sin suscritos, envíos, clics ni ventas, la pantalla lo dice una vez (0.61.0). */
export function hasPushActivity(stats: PushStats): boolean {
    return stats.active + stats.sent + stats.clicked + stats.sales.count + stats.unsubscribed + stats.expired + newTotal(stats) > 0;
}

