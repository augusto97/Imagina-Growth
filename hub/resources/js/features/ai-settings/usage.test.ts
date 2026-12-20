import { describe, expect, it } from 'vitest';
import type { OwnAiUsage } from '@/features/consumption/api';
import {
    ALL_SCOPE,
    type CatalogPrice,
    MAX_OWN,
    type OwnPrice,
    calcScopes,
    calculate,
    canAddPrice,
    catalogGroups,
    compareModels,
    defaultModel,
    effectivePrice,
    hasOwnUsage,
    isPriced,
    manualTokens,
    modelSuggestions,
    parseAmount,
    parsePriceId,
    priceBody,
    priceCost,
    priceDraft,
    priceProblem,
    priceState,
    usdDigits,
    usedModels,
} from './usage';

const zero = { tokens_in: 0, tokens_out: 0, cache_read: 0, cache_write: 0 };

const catalog: CatalogPrice[] = [
    { provider: 'anthropic', model: 'claude-haiku-4-5', input: 1, output: 5, cache_read: 0.1, source: 'platform' },
    { provider: 'anthropic', model: 'claude-sonnet-4-6', input: 3, output: 15, cache_read: 0.3, source: 'platform' },
    { provider: 'openai', model: 'gpt-5-mini', input: 0.25, output: 2, cache_read: 0.025, source: 'list' },
    { provider: 'gemini', model: 'gemini-2.5-flash', input: 0.3, output: 2.5, cache_read: null, source: 'list' },
];

function own(partial: Partial<OwnAiUsage> = {}): OwnAiUsage {
    return { usd: 0, estimated: false, unpriced: [], providers: [], projected_usd: null, ...partial };
}

describe('priceCost (igual que AiPrices::cost en el hub)', () => {
    it('suma entrada, escritura en caché, salida y lectura de caché por millón', () => {
        // 1M de entrada a 3 + 0,5M de salida a 15 + 2M leídos a 0,3 + 0,1M escritos a 3 = 3 + 7,5 + 0,6 + 0,3
        expect(priceCost({ input: 3, output: 15, cache_read: 0.3 }, { tokens_in: 1_000_000, tokens_out: 500_000, cache_read: 2_000_000, cache_write: 100_000 })).toBe(11.4);
    });

    it('cobra lo leído de la caché al precio de entrada si no tiene precio propio', () => {
        expect(priceCost({ input: 2, output: 8, cache_read: null }, { ...zero, cache_read: 1_000_000 })).toBe(2);
    });

    it('redondea a seis decimales como el hub', () => {
        // 1.300 × 0,25 + 1.300 × 2 = 2.925 millonésimas
        expect(priceCost({ input: 0.25, output: 2, cache_read: null }, { ...zero, tokens_in: 1300, tokens_out: 1300 })).toBe(0.002925);
        expect(priceCost({ input: 0.3333333, output: 0, cache_read: null }, { ...zero, tokens_in: 1 })).toBe(0);
    });
});

describe('usdDigits', () => {
    it('muestra los centavos de IA sin redondearlos a cero', () => {
        expect(usdDigits(0)).toBe(2);
        expect(usdDigits(12.5)).toBe(2);
        expect(usdDigits(0.25)).toBe(3);
        expect(usdDigits(0.0031)).toBe(4);
        expect(usdDigits(-0.004)).toBe(4);
    });
});

describe('estado del precio de un modelo de la clave', () => {
    it('OpenRouter dice el costo real; sin precio es «none»', () => {
        expect(priceState('openrouter', null)).toBe('real');
        expect(priceState('openai', null)).toBe('none');
        expect(priceState('openai', { source: 'yours' })).toBe('yours');
        expect(priceState('anthropic', { source: 'platform' })).toBe('platform');
    });

    it('solo OpenAI y Gemini dejan poner precio', () => {
        expect(isPriced('openai')).toBe(true);
        expect(isPriced('gemini')).toBe(true);
        expect(isPriced('anthropic')).toBe(false);
        expect(isPriced('openrouter')).toBe(false);
    });

    it('hay uso de la clave solo con llamadas o costo', () => {
        expect(hasOwnUsage(undefined)).toBe(false);
        expect(hasOwnUsage(own())).toBe(false);
        const part = { requests: 2, tokens_in: 10, tokens_out: 5, cache_read: 0, cache_write: 0, cost_usd: 0 };
        expect(hasOwnUsage(own({ providers: [{ provider: 'gemini', label: 'Google Gemini', estimated: true, models: [], ...part }] }))).toBe(true);
    });
});

describe('calculadora', () => {
    const ai = {
        requests: 10,
        tokens_in: 2_000_000,
        tokens_out: 400_000,
        cache_read: 0,
        cache_write: 0,
        spent_usd: 4,
        features: [
            { feature: 'agent', requests: 8, tokens_in: 1_500_000, tokens_out: 300_000, cache_read: 0, cache_write: 0, cost_usd: 3 },
            { feature: 'copilot', requests: 0, tokens_in: 0, tokens_out: 0, cache_read: 0, cache_write: 0, cost_usd: 0 },
        ],
    };

    it('ofrece todo el mes y solo las funciones con tokens', () => {
        const scopes = calcScopes(ai);
        expect(scopes.map((s) => s.key)).toEqual([ALL_SCOPE, 'agent']);
        expect(scopes[0]?.part.cost_usd).toBe(4);
        expect(calcScopes({ ...ai, tokens_in: 0, tokens_out: 0, features: [] })).toEqual([]);
    });

    it('calcula el mes, el cierre al ritmo que va y la diferencia con lo que costó', () => {
        const tokens = { ...zero, tokens_in: 2_000_000, tokens_out: 400_000 };
        // Haiku: 2 × 1 + 0,4 × 5 = 4
        expect(calculate(tokens, { input: 1, output: 5, cache_read: 0.1 }, 3, 4)).toEqual({ month: 4, projected: 12, diff: 0 });
        // GPT-5 mini: 2 × 0,25 + 0,4 × 2 = 1,3
        expect(calculate(tokens, { input: 0.25, output: 2, cache_read: null }, null, 4)).toEqual({ month: 1.3, projected: null, diff: -2.7 });
        expect(calculate(tokens, { input: 0.25, output: 2, cache_read: null }, 31 / 10, null).projected).toBe(4.03);
    });

    it('lee los millones escritos con coma o punto', () => {
        expect(parseAmount('1,5')).toBe(1.5);
        expect(parseAmount(' 2.25 ')).toBe(2.25);
        expect(parseAmount('3')).toBe(3);
        expect(parseAmount('')).toBeNull();
        expect(parseAmount('-1')).toBeNull();
        expect(parseAmount('1e3')).toBeNull();
        expect(parseAmount('1.000,5')).toBeNull();
        expect(manualTokens('1,5', '0.2')).toEqual({ tokens_in: 1_500_000, tokens_out: 200_000, cache_read: 0, cache_write: 0 });
        expect(manualTokens('0', '0')).toBeNull();
        expect(manualTokens('1', 'x')).toBeNull();
    });

    it('agrupa la lista por proveedor con Claude primero', () => {
        expect(catalogGroups(catalog).map((g) => g.provider)).toEqual(['anthropic', 'openai', 'gemini']);
        expect(parsePriceId('openai:gpt-5-mini')).toEqual({ provider: 'openai', model: 'gpt-5-mini' });
        expect(parsePriceId('openrouter:openai/gpt-5:free')).toEqual({ provider: 'openrouter', model: 'openai/gpt-5:free' });
        expect(parsePriceId('otro:x')).toBeNull();
        expect(parsePriceId('sin-proveedor')).toBeNull();
    });

    it('usa el precio propio por encima del de la lista', () => {
        const mine: OwnPrice[] = [{ provider: 'openai', model: 'gpt-5-mini', input: 0.2, output: 1.6, cache_read: null, list: null }];
        expect(effectivePrice(catalog, mine, 'openai', 'gpt-5-mini')).toEqual({ input: 0.2, output: 1.6, cache_read: null, source: 'yours' });
        expect(effectivePrice(catalog, [], 'openai', 'gpt-5-mini')?.source).toBe('list');
        expect(effectivePrice(catalog, [], 'openai', 'no-existe')).toBeNull();
    });

    it('compara Claude, lo usado y el elegido, del más barato al más caro', () => {
        const tokens = { ...zero, tokens_in: 1_000_000, tokens_out: 1_000_000 };
        const rows = compareModels(tokens, catalog, [], [{ provider: 'gemini', model: 'gemini-2.5-flash' }], 'openai:gpt-5-mini');
        expect(rows.map((r) => [r.id, r.cost])).toEqual([
            ['openai:gpt-5-mini', 2.25],
            ['gemini:gemini-2.5-flash', 2.8],
            ['anthropic:claude-haiku-4-5', 6],
            ['anthropic:claude-sonnet-4-6', 18],
        ]);
        expect(rows.find((r) => r.selected)?.id).toBe('openai:gpt-5-mini');
        // Lo usado sin precio no aparece.
        expect(compareModels(tokens, catalog, [], [{ provider: 'gemini', model: 'sin-precio' }], null).map((r) => r.id)).not.toContain('gemini:sin-precio');
    });

    it('con el tope deja el elegido aunque sea de los más caros', () => {
        const tokens = { ...zero, tokens_in: 1_000_000 };
        const rows = compareModels(tokens, catalog, [], [{ provider: 'openai', model: 'gpt-5-mini' }, { provider: 'gemini', model: 'gemini-2.5-flash' }], 'anthropic:claude-sonnet-4-6', 2);
        expect(rows.map((r) => r.id)).toEqual(['openai:gpt-5-mini', 'anthropic:claude-sonnet-4-6']);
    });

    it('empieza con el modelo de la clave que tiene precio, si no con un Sonnet de la lista', () => {
        const part = { requests: 1, tokens_in: 1, tokens_out: 1, cache_read: 0, cache_write: 0, cost_usd: 0 };
        const used = own({
            providers: [
                { provider: 'gemini', label: 'Google Gemini', estimated: true, ...part, models: [{ model: 'sin-precio', price: null, ...part }, { model: 'gemini-2.5-flash', price: null, ...part }] },
            ],
        });
        expect(defaultModel(catalog, used)).toBe('gemini:gemini-2.5-flash');
        expect(defaultModel(catalog, undefined)).toBe('anthropic:claude-sonnet-4-6');
        expect(defaultModel([], undefined)).toBeNull();
        expect(usedModels(used)).toEqual([
            { provider: 'gemini', model: 'sin-precio' },
            { provider: 'gemini', model: 'gemini-2.5-flash' },
        ]);
    });
});

describe('precio propio', () => {
    it('el formulario parte del precio guardado, si no del de la lista', () => {
        const list = { input: 0.25, output: 2, cache_read: 0.025 };
        expect(priceDraft('openai', 'gpt-5-mini', null, list)).toEqual({ provider: 'openai', model: 'gpt-5-mini', input: '0.25', output: '2', cache_read: '0.025' });
        expect(priceDraft('openai', 'gpt-5-mini', { provider: 'openai', model: 'gpt-5-mini', input: 0.2, output: 1.5, cache_read: null, list }, list).cache_read).toBe('');
        expect(priceDraft('gemini', 'x').input).toBe('');
    });

    it('dice el primer campo con un problema', () => {
        const ok = { provider: 'openai' as const, model: 'gpt-5-mini', input: '0,25', output: '2', cache_read: '' };
        expect(priceProblem(ok)).toBeNull();
        expect(priceProblem({ ...ok, model: 'gpt 5' })).toBe('model');
        expect(priceProblem({ ...ok, model: '' })).toBe('model');
        expect(priceProblem({ ...ok, model: 'a'.repeat(161) })).toBe('model');
        expect(priceProblem({ ...ok, input: '' })).toBe('input');
        expect(priceProblem({ ...ok, output: '1001' })).toBe('output');
        expect(priceProblem({ ...ok, cache_read: 'x' })).toBe('cache_read');
        expect(priceProblem({ ...ok, model: 'models/gemini-2.5-flash:001' })).toBeNull();
    });

    it('arma el cuerpo con números y sin espacios', () => {
        expect(priceBody({ provider: 'gemini', model: ' gemini-2.5-flash ', input: '0,3', output: '2.5', cache_read: '' })).toEqual({
            provider: 'gemini',
            model: 'gemini-2.5-flash',
            input: 0.3,
            output: 2.5,
            cache_read: null,
        });
    });

    it('sugiere los modelos de la clave y los de la lista de ese proveedor, sin repetir', () => {
        expect(modelSuggestions('openai', [{ key: 'openai', models: ['gpt-5', 'gpt-5-mini'] }], catalog)).toEqual(['gpt-5', 'gpt-5-mini']);
        expect(modelSuggestions('gemini', [], catalog)).toEqual(['gemini-2.5-flash']);
    });

    it('con el tope solo deja reemplazar uno que ya existe', () => {
        const full: OwnPrice[] = Array.from({ length: MAX_OWN }, (_, i) => ({ provider: 'openai', model: `m${i}`, input: 1, output: 1, cache_read: null, list: null }));
        expect(canAddPrice(full, 'openai', 'nuevo')).toBe(false);
        expect(canAddPrice(full, 'openai', ' m3 ')).toBe(true);
        expect(canAddPrice([], 'gemini', 'x')).toBe(true);
    });
});
