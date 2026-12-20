/*
 * Lo que va del mes con la clave del negocio y la calculadora (0.71.0, modulos.md M21). Las cifras las calcula el hub
 * (`ConsumptionReport::own`, `AiPrices`, `GET ai/prices`); aquí solo la lógica pura de la pantalla, con pruebas.
 *
 * El costo de unos tokens con un precio es **el mismo** de `AiPrices::cost` en el hub: lo de entrada y lo escrito en la
 * caché al precio de entrada, lo de salida al de salida y lo leído de la caché a su precio (o al de entrada si no tiene).
 */

import type { AiConsumption, AiPart, OwnAiUsage } from '@/features/consumption/api';
import type { AiProvider, AiProviderState } from './logic';
import { AI_PROVIDERS } from './logic';

/** Un precio en USD por millón de tokens. */
export interface Price {
    input: number;
    output: number;
    cache_read: number | null;
}

/** De dónde sale el precio de un modelo: el negocio, la plataforma (Claude) o la lista pública. */
export type PriceSource = 'yours' | 'platform' | 'list';

export interface CatalogPrice extends Price {
    provider: AiProvider;
    model: string;
    source: PriceSource;
}

/** Proveedores a los que el negocio les puede poner precio (`AiPrices::ESTIMATED`). */
export type PricedProvider = 'openai' | 'gemini';

export const PRICED_PROVIDERS: readonly PricedProvider[] = ['openai', 'gemini'];

export interface OwnPrice extends Price {
    provider: PricedProvider;
    model: string;
    /** El de la lista pública para comparar, si existe. */
    list: Price | null;
}

/** `GET ai/prices`. */
export interface AiPricesData {
    catalog: CatalogPrice[];
    own: OwnPrice[];
    connected: AiProvider[];
    estimated: AiProvider[];
    synced_at: string | null;
    can_manage: boolean;
    /** Filas del mes que se recalcularon al guardar o quitar un precio. */
    recalculated?: number;
}

/** Topes del hub (`AiPrices::MAX_PRICE`, `MAX_OWN`) y el formato del nombre del modelo (`AiPricesController`). */
export const MAX_PRICE = 1000;
export const MAX_OWN = 40;
export const MODEL_MAX = 160;
const MODEL_PATTERN = /^[\w.:/-]+$/;

export type Tokens = Pick<AiPart, 'tokens_in' | 'tokens_out' | 'cache_read' | 'cache_write'>;

/** USD de unos tokens con un precio por millón (igual que `AiPrices::cost`). */
export function priceCost(price: Price, tokens: Tokens): number {
    // Tokens × USD por millón = millonésimas de dólar: redondear eso es redondear el costo a 6 decimales, como el hub.
    const micro = tokens.tokens_in * price.input + tokens.cache_write * price.input + tokens.tokens_out * price.output + tokens.cache_read * (price.cache_read ?? price.input);
    return Math.round(micro) / 1_000_000;
}

export function tokenTotal(tokens: Tokens): number {
    return tokens.tokens_in + tokens.tokens_out + tokens.cache_read + tokens.cache_write;
}

/** Cuántos decimales mostrar de una cifra en dólares: los centavos de IA no se pueden redondear a $0,00. */
export function usdDigits(value: number): number {
    const v = Math.abs(value);
    if (v === 0 || v >= 1) return 2;
    if (v >= 0.01) return 3;
    return 4;
}

/* ── Lo que va del mes con la clave ─────────────────────────────────────────── */

/** El estado del precio de un modelo de la clave: el negocio, la plataforma, la lista, el costo real (OpenRouter) o sin precio. */
export type ModelPriceState = PriceSource | 'real' | 'none';

export function priceState(provider: AiProvider, price: { source: PriceSource } | null): ModelPriceState {
    if (provider === 'openrouter') return 'real';
    return price === null ? 'none' : price.source;
}

/** ¿Hay algo de la clave propia este mes? */
export function hasOwnUsage(own: OwnAiUsage | undefined): own is OwnAiUsage {
    return own !== undefined && own.providers.some((p) => p.requests > 0 || p.cost_usd > 0);
}

/** ¿El proveedor deja poner precio propio? */
export function isPriced(provider: string): provider is PricedProvider {
    return (PRICED_PROVIDERS as readonly string[]).includes(provider);
}

/* ── Calculadora ────────────────────────────────────────────────────────────── */

/** «Todo el mes» o una función, con sus tokens del mes (solo las que tienen tokens). */
export interface CalcScope {
    key: string;
    part: AiPart;
}

export const ALL_SCOPE = 'all';

export function calcScopes(ai: Pick<AiConsumption, 'requests' | 'tokens_in' | 'tokens_out' | 'cache_read' | 'cache_write' | 'spent_usd' | 'features'>): CalcScope[] {
    const all: AiPart = { requests: ai.requests, tokens_in: ai.tokens_in, tokens_out: ai.tokens_out, cache_read: ai.cache_read, cache_write: ai.cache_write, cost_usd: ai.spent_usd };
    if (tokenTotal(all) === 0) return [];
    return [{ key: ALL_SCOPE, part: all }, ...ai.features.filter((f) => tokenTotal(f) > 0).map((f) => ({ key: f.feature, part: f }))];
}

/** Lo que costarían esos tokens con ese precio en el mes y al cierre al ritmo que va, frente a lo que costaron. */
export function calculate(tokens: Tokens, price: Price, factor: number | null, actual: number | null): { month: number; projected: number | null; diff: number | null } {
    const month = priceCost(price, tokens);
    return {
        month,
        projected: factor === null ? null : Math.round(month * factor * 100) / 100,
        diff: actual === null ? null : Math.round((month - actual) * 1_000_000) / 1_000_000,
    };
}

/**
 * Un número escrito a mano (millones de tokens al mes): acepta coma o punto como decimal y nada más. Null si no es un
 * número de 0 en adelante.
 */
export function parseAmount(raw: string): number | null {
    const s = raw.trim().replace(/\s/g, '');
    if (s === '' || !/^\d+([.,]\d+)?$/.test(s)) return null;
    const n = Number(s.replace(',', '.'));
    return Number.isFinite(n) && n >= 0 ? n : null;
}

/** Los tokens del mes escritos a mano, en millones (entrada y salida), o null si falta alguno. */
export function manualTokens(input: string, output: string): Tokens | null {
    const i = parseAmount(input);
    const o = parseAmount(output);
    if (i === null || o === null || i + o === 0) return null;
    return { tokens_in: Math.round(i * 1_000_000), tokens_out: Math.round(o * 1_000_000), cache_read: 0, cache_write: 0 };
}

export const priceId = (provider: string, model: string) => `${provider}:${model}`;

export function parsePriceId(id: string): { provider: AiProvider; model: string } | null {
    const at = id.indexOf(':');
    if (at <= 0) return null;
    const provider = id.slice(0, at) as AiProvider;
    return AI_PROVIDERS.includes(provider) ? { provider, model: id.slice(at + 1) } : null;
}

/** La lista de modelos por proveedor, en el orden de siempre (Claude primero), para el selector. */
export function catalogGroups(catalog: CatalogPrice[]): { provider: AiProvider; models: CatalogPrice[] }[] {
    return AI_PROVIDERS.map((provider) => ({ provider, models: catalog.filter((c) => c.provider === provider) })).filter((g) => g.models.length > 0);
}

/** El precio de un modelo de la lista con el precio propio encima (como lo calcula el hub). */
export function effectivePrice(catalog: CatalogPrice[], own: OwnPrice[], provider: AiProvider, model: string): (Price & { source: PriceSource }) | null {
    const mine = own.find((o) => o.provider === provider && o.model === model);
    if (mine) return { input: mine.input, output: mine.output, cache_read: mine.cache_read, source: 'yours' };
    const item = catalog.find((c) => c.provider === provider && c.model === model);
    return item ? { input: item.input, output: item.output, cache_read: item.cache_read, source: item.source } : null;
}

/**
 * Con qué comparar en la calculadora: los modelos de Claude, los que el negocio usó con su clave y el elegido, cada uno
 * con lo que costarían los mismos tokens, del más barato al más caro (hasta `max`).
 */
export function compareModels(
    tokens: Tokens,
    catalog: CatalogPrice[],
    own: OwnPrice[],
    used: { provider: AiProvider; model: string }[],
    selected: string | null,
    max = 8,
): { id: string; provider: AiProvider; model: string; cost: number; source: PriceSource; selected: boolean }[] {
    const ids = new Set<string>([
        ...catalog.filter((c) => c.provider === 'anthropic').map((c) => priceId(c.provider, c.model)),
        ...used.map((u) => priceId(u.provider, u.model)),
        ...(selected ? [selected] : []),
    ]);
    const rows = [];
    for (const id of ids) {
        const p = parsePriceId(id);
        if (!p) continue;
        const price = effectivePrice(catalog, own, p.provider, p.model);
        if (!price) continue;
        rows.push({ id, provider: p.provider, model: p.model, cost: priceCost(price, tokens), source: price.source, selected: id === selected });
    }
    rows.sort((a, b) => a.cost - b.cost || a.id.localeCompare(b.id));
    if (rows.length <= max) return rows;
    const top = rows.slice(0, max);
    const chosen = rows.find((r) => r.selected);
    return chosen && !top.includes(chosen) ? [...top.slice(0, max - 1), chosen] : top;
}

/** El modelo para empezar la calculadora: el que más gastó de la clave con precio, si no un Claude de la lista. */
export function defaultModel(catalog: CatalogPrice[], own: OwnAiUsage | undefined): string | null {
    for (const provider of own?.providers ?? []) {
        for (const m of provider.models) {
            if (catalog.some((c) => c.provider === provider.provider && c.model === m.model)) return priceId(provider.provider, m.model);
        }
    }
    const claude = catalog.find((c) => c.provider === 'anthropic' && c.model.includes('sonnet')) ?? catalog[0];
    return claude ? priceId(claude.provider, claude.model) : null;
}

/** Los modelos que el negocio usó con su clave (para comparar). */
export function usedModels(own: OwnAiUsage | undefined): { provider: AiProvider; model: string }[] {
    return (own?.providers ?? []).flatMap((p) => p.models.map((m) => ({ provider: p.provider, model: m.model })));
}

/* ── Precio propio ──────────────────────────────────────────────────────────── */

export interface PriceDraft {
    provider: PricedProvider;
    model: string;
    input: string;
    output: string;
    cache_read: string;
}

const text = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v));

/** El formulario: el precio propio guardado, si no el de la lista (para partir de él), si no vacío. */
export function priceDraft(provider: PricedProvider, model: string, own?: OwnPrice | null, list?: Price | null): PriceDraft {
    const from = own ?? list ?? null;
    return { provider, model, input: text(from?.input), output: text(from?.output), cache_read: text(from?.cache_read) };
}

export type PriceProblem = 'model' | 'input' | 'output' | 'cache_read';

/** El primer campo con un problema, o null. */
export function priceProblem(d: PriceDraft): PriceProblem | null {
    const model = d.model.trim();
    if (model === '' || model.length > MODEL_MAX || !MODEL_PATTERN.test(model)) return 'model';
    const ok = (v: number | null) => v !== null && v <= MAX_PRICE;
    if (!ok(parseAmount(d.input))) return 'input';
    if (!ok(parseAmount(d.output))) return 'output';
    if (d.cache_read.trim() !== '' && !ok(parseAmount(d.cache_read))) return 'cache_read';
    return null;
}

export function priceBody(d: PriceDraft): { provider: PricedProvider; model: string; input: number; output: number; cache_read: number | null } {
    return {
        provider: d.provider,
        model: d.model.trim(),
        input: parseAmount(d.input) ?? 0,
        output: parseAmount(d.output) ?? 0,
        cache_read: d.cache_read.trim() === '' ? null : parseAmount(d.cache_read),
    };
}

/** Los modelos que se sugieren al poner un precio: los de la clave conectada y los de la lista de ese proveedor. */
export function modelSuggestions(provider: PricedProvider, providers: Pick<AiProviderState, 'key' | 'models'>[], catalog: CatalogPrice[]): string[] {
    const mine = providers.find((p) => p.key === provider)?.models ?? [];
    return [...new Set([...mine, ...catalog.filter((c) => c.provider === provider).map((c) => c.model)])];
}

/** ¿Se puede agregar otro precio? (`AiPrices::MAX_OWN`, reemplazar uno siempre se puede). */
export function canAddPrice(own: OwnPrice[], provider: PricedProvider, model: string): boolean {
    return own.length < MAX_OWN || own.some((o) => o.provider === provider && o.model === model.trim());
}
