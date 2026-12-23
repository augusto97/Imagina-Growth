import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { aiUnavailableNotice } from '@/features/agent/aiUnavailable';
import { askOffNotice } from '@/features/intelligence/logic';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { AiConsumption, AiPart, Consumption } from '@/features/consumption/api';
import { AiSettingsPage } from './AiSettingsPage';
import {
    type AiSettingsData,
    accessState,
    budgetPct,
    choiceValue,
    draftFrom,
    effortsOf,
    featureOverrides,
    keyLooksWrong,
    keyProblem,
    modelsBody,
    parseChoiceValue,
    sameDraft,
    statusNotice,
    tierMissing,
    withValue,
} from './logic';
import type { AiPricesData } from './usage';

/* Ajustes → IA (0.70.0): lo que incluye la plataforma, la clave propia del negocio y el modelo de cada cosa. */

function wrap(node: ReactNode, abilities: string[] = ['viewWorkspace', 'viewDashboards', 'manageWorkspace']) {
    const workspace = {
        id: 'ws_1',
        name: 'Tienda Café',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities,
    } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/ia']}>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const provider = (key: 'anthropic' | 'openai' | 'gemini' | 'openrouter', patch: Partial<AiSettingsData['providers'][number]> = {}): AiSettingsData['providers'][number] => ({
    key,
    label: { anthropic: 'Anthropic (Claude)', openai: 'OpenAI', gemini: 'Google Gemini', openrouter: 'OpenRouter' }[key],
    connected: false,
    hint: null,
    status: null,
    error: null,
    checked_at: null,
    models: [],
    efforts: [],
    ...patch,
});

function sample(patch: Partial<AiSettingsData> = {}): AiSettingsData {
    return {
        access: { enabled: true, billing: 'mixed', platform_pays: true, own_keys: true },
        platform: { main: { model: 'claude-haiku-5-5', effort: 'low' }, fast: { model: 'claude-haiku-5-5', effort: 'low' }, budget_usd: 20, spent_usd: 5 },
        own_spent_usd: 0,
        own_budget_usd: null,
        reason: null,
        providers: [provider('anthropic'), provider('openai'), provider('gemini'), provider('openrouter')],
        choices: { main: null, fast: null, features: {} },
        features: [
            {
                key: 'sales_agent',
                tier: 'main',
                platform: { model: 'claude-haiku-5-5', effort: 'low' },
                effective: { provider: 'platform', model: 'claude-haiku-5-5', effort: 'low', own: false },
            },
            {
                key: 'inbound_classifier',
                tier: 'fast',
                platform: { model: 'claude-haiku-5-5', effort: 'low' },
                effective: { provider: 'platform', model: 'claude-haiku-5-5', effort: 'low', own: false },
            },
        ],
        claude_models: [
            { id: 'claude-sonnet-5-5', efforts: ['low', 'medium', 'high', 'xhigh', 'max'], input_usd: 3, output_usd: 15 },
            { id: 'claude-haiku-5-5', efforts: ['low', 'medium', 'high'], input_usd: 1, output_usd: 5 },
        ],
        can_manage: true,
        mcp: { in_plan: true, url: 'https://growth.imagina.cloud/api/mcp', can_connect: true },
        ...patch,
    };
}

/** Las consultas de la pantalla: los ajustes, los precios (0.71.0) y el consumo del mes. */
function mockGet(settings: AiSettingsData, extra: { prices?: AiPricesData; consumption?: Consumption } = {}) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/ai/prices')) return Promise.resolve(extra.prices ?? pricesSample());
        if (path.includes('/consumption')) return Promise.resolve(extra.consumption ?? consumptionSample());
        return Promise.resolve(settings);
    });
}

const aiPart = (patch: Partial<AiPart> = {}): AiPart => ({ requests: 0, tokens_in: 0, tokens_out: 0, cache_read: 0, cache_write: 0, cost_usd: 0, ...patch });

function pricesSample(patch: Partial<AiPricesData> = {}): AiPricesData {
    return {
        catalog: [
            { provider: 'anthropic', model: 'claude-haiku-5-5', input: 1, output: 5, cache_read: 0.1, source: 'platform' },
            { provider: 'anthropic', model: 'claude-sonnet-5-5', input: 3, output: 15, cache_read: 0.3, source: 'platform' },
            { provider: 'openai', model: 'gpt-5-mini', input: 0.25, output: 2, cache_read: 0.025, source: 'list' },
        ],
        own: [],
        connected: [],
        estimated: [],
        synced_at: null,
        can_manage: true,
        ...patch,
    };
}

function consumptionSample(ai: Partial<AiConsumption> = {}): Consumption {
    return {
        month: '2026-12',
        months: ['2026-12'],
        current: true,
        days: { elapsed: 10, total: 31 },
        currency: 'COP',
        ai: {
            spent_usd: 0,
            spent_local: 0,
            budget_usd: 20,
            pct: 0,
            configured: true,
            available: true,
            projected_usd: null,
            projected_local: null,
            budget_day: null,
            requests: 0,
            tokens_in: 0,
            tokens_out: 0,
            cache_read: 0,
            cache_write: 0,
            features: [],
            models: [],
            by_day: [],
            you: null,
            others: null,
            automatic: aiPart(),
            people: null,
            ...ai,
        },
        whatsapp: { connected: false, official: false, unofficial: false, free_service: 1000, by_kind: [], numbers: [] },
        channels: [],
        calls: null,
        history: [],
        meta: { currency: 'COP', estimated: true, fx: { rate: 4000, date: '2026-12-01', source: null, manual: false, stale: false }, attribution_url: null },
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica de Ajustes → IA', () => {
    it('dice quién paga según la plataforma', () => {
        expect(accessState({ enabled: false, billing: 'mixed', platform_pays: false, own_keys: false })).toBe('off');
        expect(accessState({ enabled: true, billing: 'platform', platform_pays: true, own_keys: false })).toBe('platform_only');
        expect(accessState({ enabled: true, billing: 'mixed', platform_pays: true, own_keys: true })).toBe('mixed');
        expect(accessState({ enabled: true, billing: 'own', platform_pays: false, own_keys: true })).toBe('own_only');
    });

    it('avisa por qué no responde y qué hacer', () => {
        expect(statusNotice(sample())).toBeNull();
        expect(statusNotice(sample({ reason: 'own_key' }))?.key).toBe('ownKey');
        expect(statusNotice(sample({ reason: 'own_models' }))?.key).toBe('ownModels');
        expect(statusNotice(sample({ reason: 'own_error' }))?.key).toBe('ownError');
        expect(statusNotice(sample({ reason: 'own_budget' }))?.key).toBe('ownBudget');
        expect(i18n.exists('aiSettings.status.ownError.title')).toBe(true);
        expect(statusNotice(sample({ reason: 'budget' }))?.key).toBe('budgetOwn');
        expect(statusNotice(sample({ reason: 'budget', access: { enabled: true, billing: 'platform', platform_pays: true, own_keys: false } }))?.key).toBe('budget');
        expect(statusNotice(sample({ access: { enabled: false, billing: 'mixed', platform_pays: false, own_keys: false }, reason: 'disabled' }))?.key).toBe('off');
        // La plataforma sin clave pero con claves propias permitidas: conectar la del negocio lo arregla.
        expect(statusNotice(sample({ reason: 'disabled', access: { enabled: true, billing: 'mixed', platform_pays: false, own_keys: true } }))?.key).toBe('ownKey');
    });

    it('codifica y lee la elección de un desplegable', () => {
        expect(choiceValue(null)).toBe('');
        expect(choiceValue({ provider: 'platform', model: '', effort: null })).toBe('platform');
        expect(choiceValue({ provider: 'openrouter', model: 'openai/gpt-5', effort: 'high' })).toBe('openrouter::openai/gpt-5');
        expect(parseChoiceValue('openrouter::meta-llama/llama-4:free')).toEqual({ provider: 'openrouter', model: 'meta-llama/llama-4:free' });
        expect(parseChoiceValue('platform')).toEqual({ provider: 'platform', model: '' });
        expect(parseChoiceValue('')).toBeNull();
        expect(parseChoiceValue('otro::x')).toBeNull();
        expect(parseChoiceValue('openai::')).toBeNull();
    });

    it('ofrece los esfuerzos de cada modelo', () => {
        const data = sample();
        expect(effortsOf(data, 'anthropic', 'claude-sonnet-5-5')).toContain('max');
        expect(effortsOf(data, 'anthropic', 'claude-haiku-5-5')).not.toContain('max');
        expect(effortsOf(data, 'openai', 'gpt-5')).toEqual(['low', 'medium', 'high']);
        expect(effortsOf(data, 'platform', '')).toEqual([]);
        // Cambiar a un modelo que no admite ese esfuerzo lo quita.
        expect(withValue(data, { value: 'anthropic::claude-sonnet-5-5', effort: 'max' }, 'anthropic::claude-haiku-5-5')).toEqual({ value: 'anthropic::claude-haiku-5-5', effort: '' });
        expect(withValue(data, { value: 'anthropic::claude-sonnet-5-5', effort: 'high' }, 'openai::gpt-5')).toEqual({ value: 'openai::gpt-5', effort: 'high' });
    });

    it('arma lo que se guarda', () => {
        const data = sample({
            choices: { main: { provider: 'openai', model: 'gpt-5', effort: 'high' }, fast: null, features: { sales_agent: { provider: 'anthropic', model: 'claude-sonnet-5-5', effort: null } } },
        });
        const draft = draftFrom(data);
        expect(featureOverrides(draft)).toBe(1);
        expect(modelsBody(draft)).toEqual({
            main: { provider: 'openai', model: 'gpt-5', effort: 'high' },
            fast: null,
            features: { sales_agent: { provider: 'anthropic', model: 'claude-sonnet-5-5', effort: null } },
        });
        expect(sameDraft(draft, draftFrom(data))).toBe(true);
        expect(sameDraft(draft, { ...draft, fast: { value: 'platform', effort: '' } })).toBe(false);
        expect(modelsBody({ ...draft, fast: { value: 'platform', effort: '' } }).fast).toEqual({ provider: 'platform' });
        expect(tierMissing(draft, 'fast', false)).toBe(true);
        expect(tierMissing(draft, 'fast', true)).toBe(false);
    });

    it('revisa la clave antes de enviarla', () => {
        expect(keyProblem('')).toBe('empty');
        expect(keyProblem('sk-ant abc')).toBe('spaces');
        expect(keyProblem('sk-1')).toBe('short');
        expect(keyProblem('x'.repeat(301))).toBe('long');
        expect(keyProblem('  sk-ant-api03-abcdef  ')).toBeNull();
        expect(keyLooksWrong('anthropic', 'sk-proj-123456')).toBe(true);
        expect(keyLooksWrong('openai', 'sk-proj-123456')).toBe(false);
        expect(keyLooksWrong('gemini', 'AIzaSy123456')).toBe(false);
        expect(keyLooksWrong('openrouter', 'sk-or-v1-123')).toBe(false);
        expect(budgetPct(5, 20)).toBe(25);
        expect(budgetPct(5, 0)).toBeNull();
        expect(budgetPct(50, 20)).toBe(100);
    });

    it('los avisos de IA no disponible llevan a Ajustes → IA con la clave propia', () => {
        expect(aiUnavailableNotice('own_key', false)).toEqual({ body: 'agent.aiUnavailable.own_key', action: { to: 'ia', label: 'agent.aiUnavailable.connectKey' } });
        // Quien no administra el negocio no puede ponerla: se le dice a quién pedírsela (0.81.0).
        expect(aiUnavailableNotice('own_key', false, false)).toEqual({ body: 'agent.aiUnavailable.own_key', action: null, ask: 'agent.aiUnavailable.askOwner' });
        expect(askOffNotice({ available: false, reason: 'own_key' }, false, false)).toMatchObject({ action: null, ask: 'agent.aiUnavailable.askOwner' });
        expect(i18n.exists('agent.aiUnavailable.askOwner')).toBe(true);
        expect(aiUnavailableNotice('own_models', true).action?.to).toBe('ia');
        expect(askOffNotice({ available: false, reason: 'own_key' }, false)?.action?.to).toBe('ia');
        expect(aiUnavailableNotice('own_error', false).action?.to).toBe('ia');
        for (const key of ['own_key', 'own_models', 'own_error', 'own_budget']) {
            expect(i18n.exists(`agent.aiUnavailable.${key}`)).toBe(true);
            expect(i18n.exists(`intelligence.ask.off.title_${key}`)).toBe(true);
            expect(i18n.exists(`intelligence.ask.off.body_${key}`)).toBe(true);
            expect(i18n.exists(`comments.ai.unavailable.${key}`)).toBe(true);
            expect(i18n.exists(`agency.signals.ai_unavailable_${key}`)).toBe(true);
        }
    });
});

describe('pantalla Ajustes → IA', () => {
    it('muestra lo que incluye el plan y los proveedores para conectar', async () => {
        mockGet(sample());
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Lo que incluye tu plan')).toBeTruthy();
        expect(screen.getByText('Tu propia clave de IA')).toBeTruthy();
        // Un proveedor por fila, con su nombre en el botón; la guía de los cuatro ya no sale abierta encima (0.84.0).
        expect(screen.getAllByRole('button', { name: /^Conectar / }).map((b) => b.getAttribute('aria-label'))).toEqual(['Conectar Anthropic (Claude)', 'Conectar OpenAI', 'Conectar Google Gemini', 'Conectar OpenRouter']);
        expect(screen.queryByText('Lo que suele fallar')).toBeNull();
        expect(screen.queryByRole('link', { name: /Claves de API/ })).toBeNull();
        // Sin clave conectada no se elige modelo.
        expect(screen.queryByText('Qué modelo usa cada cosa')).toBeNull();
        expect(screen.getByText('Ajusta tu cuenta desde Claude u otro asistente')).toBeTruthy();
    });

    it('con solo la plataforma no ofrece claves propias', async () => {
        mockGet(sample({ access: { enabled: true, billing: 'platform', platform_pays: true, own_keys: false } }));
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Lo que incluye tu plan')).toBeTruthy();
        expect(screen.queryByText('Tu propia clave de IA')).toBeNull();
    });

    it('sin IA de la plataforma pide conectar la clave', async () => {
        mockGet(sample({ access: { enabled: true, billing: 'own', platform_pays: false, own_keys: true }, reason: 'own_key' }));
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Conecta tu clave de IA para usarla')).toBeTruthy();
        expect(screen.queryByText('Lo que incluye tu plan')).toBeNull();
        // Que la plataforma no la incluye se dice una vez, arriba.
        expect(screen.getAllByText(/La plataforma no incluye IA/)).toHaveLength(1);
    });

    it('conecta una clave y muestra el error del proveedor en el campo', async () => {
        mockGet(sample());
        const post = vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'x', { key: 'OpenAI no reconoce la clave.' }));
        render(wrap(<AiSettingsPage />));
        fireEvent.click(await screen.findByRole('button', { name: 'Conectar OpenAI' }));
        const input = await screen.findByLabelText('Clave de la API');
        // La ayuda es la de ese proveedor y de ninguno más, cada enlace una vez; lo que suele fallar, solo si falla.
        const links = () => within(screen.getByRole('dialog')).getAllByRole('link', { hidden: true }).map((a) => a.getAttribute('href'));
        expect(links()).toEqual(['https://platform.openai.com/api-keys', 'https://platform.openai.com/settings/organization/billing/overview']);
        expect(screen.queryByText('Lo que suele fallar')).toBeNull();
        fireEvent.change(input, { target: { value: 'sk-proj-abcdefgh' } });
        fireEvent.click(screen.getByRole('button', { name: 'Probar y conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/ai/keys', { provider: 'openai', key: 'sk-proj-abcdefgh' }));
        expect(await screen.findByText('OpenAI no reconoce la clave.')).toBeTruthy();
        expect(screen.getByText('Lo que suele fallar').closest('details')).not.toHaveAttribute('open');
        expect(screen.getByText(/Edita la clave en OpenAI/)).toBeTruthy();
        expect(screen.queryByText('La clave de OpenRouter tiene su propio límite')).toBeNull();
        expect(links()).toHaveLength(2);
    });

    it('con una clave conectada deja elegir el modelo de cada grupo y lo guarda', async () => {
        const data = sample({
            providers: [provider('anthropic'), provider('openai', { connected: true, hint: 'abcd', status: 'active', models: ['gpt-5', 'gpt-5-mini'] }), provider('gemini'), provider('openrouter')],
        });
        mockGet(data);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ...data, choices: { main: { provider: 'openai', model: 'gpt-5', effort: null }, fast: null, features: {} } });
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Qué modelo usa cada cosa')).toBeTruthy();
        expect(screen.getByText('Conectada ···abcd')).toBeTruthy();
        // «Guardar» solo sale con cambios, y «Descartar» los quita.
        const main = screen.getByLabelText('Modelo principal');
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        fireEvent.change(main, { target: { value: 'openai::gpt-5-mini' } });
        fireEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect((main as HTMLSelectElement).value).toBe('');
        fireEvent.change(main, { target: { value: 'openai::gpt-5' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/ai/models', { main: { provider: 'openai', model: 'gpt-5', effort: null }, fast: null, features: {} }));
    });

    it('el tope de la clave propia nace sin poner, se escribe en dólares y se puede quitar (0.78.0)', async () => {
        const data = sample({
            own_spent_usd: 12,
            providers: [provider('anthropic'), provider('openai', { connected: true, hint: 'abcd', status: 'active', models: ['gpt-5'] }), provider('gemini'), provider('openrouter')],
        });
        mockGet(data);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ...data, own_budget_usd: 1500 });
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Sin tope: la IA sigue contestando sin importar cuánto gaste tu clave.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Poner un tope' }));
        const input = screen.getByLabelText('Tope al mes (dólares)');
        fireEvent.change(input, { target: { value: '0' } });
        fireEvent.submit(input);
        expect(await screen.findByText('Escribe un valor entre 1 y 100.000 dólares.')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
        fireEvent.change(input, { target: { value: '1.500' } });
        fireEvent.submit(input);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/ai/budget', { monthly_usd: 1500 }));
        fireEvent.click(await screen.findByRole('button', { name: 'Quitar el tope' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/ai/budget', { monthly_usd: null }));
    });

    it('quien no administra ve los modelos sin poder cambiarlos', async () => {
        mockGet(
            sample({ can_manage: false, providers: [provider('anthropic', { connected: true, hint: 'wxyz', status: 'active', models: ['claude-sonnet-5-5'] }), provider('openai'), provider('gemini'), provider('openrouter')] }),
        );
        render(wrap(<AiSettingsPage />, ['viewWorkspace', 'viewDashboards']));
        expect(await screen.findByText('Solo quien administra el negocio puede cambiar los modelos.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /^Conectar / })).toBeNull();
        for (const name of ['Modelo principal', 'Modelo rápido']) expect(screen.getByLabelText(name)).toBeDisabled();
    });

    it('muestra en palabras el error guardado de una clave', async () => {
        mockGet(
            sample({
                providers: [
                    provider('anthropic'),
                    provider('openai'),
                    provider('gemini'),
                    provider('openrouter', { connected: true, hint: '9f3a', status: 'error', models: ['openai/gpt-5'], error: { code: 'billing', message: 'Tu cuenta de OpenRouter no tiene saldo.', detail: '402 · Insufficient credits' } }),
                ],
            }),
        );
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Tu cuenta de OpenRouter no tiene saldo.')).toBeTruthy();
        expect(screen.getByText('402 · Insufficient credits')).toBeTruthy();
        expect(screen.getByText('Con problemas')).toBeTruthy();
        // Al lado del error, a dónde ir a arreglarlo (0.81.0); lo demás que suele fallar, cerrado y con ese problema marcado.
        const row = screen.getByText('Tu cuenta de OpenRouter no tiene saldo.').closest('li') as HTMLElement;
        expect(within(row).getAllByRole('link', { hidden: true }).map((a) => a.getAttribute('href'))).toEqual(['https://openrouter.ai/settings/keys', 'https://openrouter.ai/settings/credits']);
        expect(screen.getAllByText('Lo que suele fallar')).toHaveLength(1);
        expect(row.querySelector('details')).not.toHaveAttribute('open');
        expect(row.querySelector('[data-focused]')).toHaveTextContent('no hay saldo');
    });

    it('muestra lo que va del mes con la clave por modelo y pide el precio que falta (0.71.0)', async () => {
        const openai = provider('openai', { connected: true, hint: 'abcd', status: 'active', models: ['gpt-5-mini'] });
        const part = aiPart({ requests: 12, tokens_in: 1_000_000, tokens_out: 500_000, cost_usd: 1.25 });
        const consumption = consumptionSample({
            spent_usd: 3.25,
            own: {
                usd: 1.25,
                estimated: true,
                unpriced: [{ provider: 'openai', model: 'gpt-propio' }],
                projected_usd: 3.88,
                providers: [
                    {
                        provider: 'openai',
                        label: 'OpenAI',
                        estimated: true,
                        ...part,
                        models: [
                            { model: 'gpt-5-mini', price: { input: 0.25, output: 2, cache_read: 0.025, source: 'list' }, ...part },
                            { model: 'gpt-propio', price: null, ...aiPart({ requests: 3, tokens_in: 1000 }) },
                        ],
                    },
                ],
            },
        });
        mockGet(sample({ providers: [provider('anthropic'), openai, provider('gemini'), provider('openrouter')] }), { consumption });
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Lo que va del mes con tu clave')).toBeTruthy();
        expect(await screen.findByText('Hay modelos sin precio')).toBeTruthy();
        expect(screen.getByText('Precio de lista')).toBeTruthy();
        expect(screen.getAllByText('Sin precio')).toHaveLength(1);
        expect(screen.getByText(/^Unos/)).toHaveTextContent('1,25');
        expect(screen.getByText(/cerrarías el mes en unos/)).toBeTruthy();
        // Poner el precio que falta abre el formulario con ese modelo.
        fireEvent.click(screen.getByRole('button', { name: 'Poner precio a gpt-propio' }));
        expect(await screen.findByText('Precio de gpt-propio')).toBeTruthy();
    });

    it('guarda el precio propio de un modelo y avisa cuántos días recalculó', async () => {
        const openai = provider('openai', { connected: true, hint: 'abcd', status: 'active', models: ['gpt-5', 'gpt-5-mini'] });
        mockGet(sample({ providers: [provider('anthropic'), openai, provider('gemini'), provider('openrouter')] }));
        const put = vi.spyOn(api, 'put').mockResolvedValue(pricesSample({ own: [{ provider: 'openai', model: 'gpt-5', input: 1, output: 8, cache_read: null, list: null }], recalculated: 2 }));
        render(wrap(<AiSettingsPage />));
        fireEvent.click(await screen.findByRole('button', { name: 'Agregar un precio' }));
        const dialog = within(await screen.findByRole('dialog'));
        fireEvent.change(dialog.getByLabelText('Modelo'), { target: { value: 'gpt 5' } });
        fireEvent.change(dialog.getByLabelText('Entrada'), { target: { value: '1' } });
        fireEvent.change(dialog.getByLabelText('Salida'), { target: { value: '8' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Guardar el precio' }));
        expect(await dialog.findByText('Escribe el nombre del modelo tal como lo usa tu proveedor (sin espacios).')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
        fireEvent.change(dialog.getByLabelText('Modelo'), { target: { value: 'gpt-5' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Guardar el precio' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/ai/prices', { provider: 'openai', model: 'gpt-5', input: 1, output: 8, cache_read: null }));
    });

    it('la calculadora dice cuánto costarían unos tokens con otro modelo', async () => {
        mockGet(sample({ providers: [provider('anthropic'), provider('openai', { connected: true, hint: 'abcd', status: 'active', models: ['gpt-5-mini'] }), provider('gemini'), provider('openrouter')] }));
        render(wrap(<AiSettingsPage />));
        // Sin uso este mes empieza escribiendo los tokens, con un Sonnet.
        fireEvent.change(await screen.findByLabelText('Millones de tokens de entrada al mes'), { target: { value: '2' } });
        fireEvent.change(screen.getByLabelText('Millones de tokens de salida al mes'), { target: { value: '0,5' } });
        // Sonnet: 2 × 3 + 0,5 × 15 = 13,5; Haiku, para comparar: 2 × 1 + 0,5 × 5 = 4,5.
        expect((await screen.findAllByText(/13,50/)).length).toBeGreaterThan(0);
        expect(screen.getByText('Lo mismo con otros modelos')).toBeTruthy();
        expect(screen.getAllByText(/4,50/).length).toBeGreaterThan(0);
    });

    it('con solo la plataforma no muestra la clave, los precios ni la calculadora', async () => {
        mockGet(sample({ access: { enabled: true, billing: 'platform', platform_pays: true, own_keys: false } }));
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Lo que incluye tu plan')).toBeTruthy();
        expect(screen.queryByText('¿Cuánto costaría con otro modelo?')).toBeNull();
        expect(screen.queryByText('Precios de tus modelos')).toBeNull();
    });
});
