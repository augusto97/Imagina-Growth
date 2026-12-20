import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { aiUnavailableNotice } from '@/features/agent/aiUnavailable';
import { askOffNotice } from '@/features/intelligence/logic';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import i18n from '@/lib/i18n';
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
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>{node}</WorkspaceContext.Provider>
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
        expect(aiUnavailableNotice('own_key', false)).toEqual({ body: 'agent.aiUnavailable.own_key', action: { to: 'ia', label: 'agent.aiUnavailable.goAiSettings' } });
        expect(aiUnavailableNotice('own_models', true).action?.to).toBe('ia');
        expect(askOffNotice({ available: false, reason: 'own_key' }, false)?.action?.to).toBe('ia');
        for (const key of ['own_key', 'own_models']) {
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
        vi.spyOn(api, 'get').mockResolvedValue(sample());
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Lo que incluye tu plan')).toBeTruthy();
        expect(screen.getByText('Tu propia clave de IA')).toBeTruthy();
        expect(screen.getAllByRole('button', { name: 'Conectar' })).toHaveLength(4);
        // Sin clave conectada no se elige modelo.
        expect(screen.queryByText('Qué modelo usa cada cosa')).toBeNull();
        expect(screen.getByText('Ajusta tu cuenta desde Claude u otro asistente')).toBeTruthy();
    });

    it('con solo la plataforma no ofrece claves propias', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(sample({ access: { enabled: true, billing: 'platform', platform_pays: true, own_keys: false } }));
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Lo que incluye tu plan')).toBeTruthy();
        expect(screen.queryByText('Tu propia clave de IA')).toBeNull();
    });

    it('sin IA de la plataforma pide conectar la clave', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(sample({ access: { enabled: true, billing: 'own', platform_pays: false, own_keys: true }, reason: 'own_key' }));
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Conecta tu clave de IA para usarla')).toBeTruthy();
        expect(screen.queryByText('Lo que incluye tu plan')).toBeNull();
    });

    it('conecta una clave y muestra el error del proveedor en el campo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(sample());
        const post = vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'x', { key: 'OpenAI no reconoce la clave.' }));
        render(wrap(<AiSettingsPage />));
        const buttons = await screen.findAllByRole('button', { name: 'Conectar' });
        const openai = buttons[1];
        if (!openai) throw new Error('falta el botón de OpenAI');
        fireEvent.click(openai);
        const input = await screen.findByLabelText('Clave de la API');
        fireEvent.change(input, { target: { value: 'sk-proj-abcdefgh' } });
        fireEvent.click(screen.getByRole('button', { name: 'Probar y conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/ai/keys', { provider: 'openai', key: 'sk-proj-abcdefgh' }));
        expect(await screen.findByText('OpenAI no reconoce la clave.')).toBeTruthy();
    });

    it('con una clave conectada deja elegir el modelo de cada grupo y lo guarda', async () => {
        const data = sample({
            providers: [provider('anthropic'), provider('openai', { connected: true, hint: 'abcd', status: 'active', models: ['gpt-5', 'gpt-5-mini'] }), provider('gemini'), provider('openrouter')],
        });
        vi.spyOn(api, 'get').mockResolvedValue(data);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ...data, choices: { main: { provider: 'openai', model: 'gpt-5', effort: null }, fast: null, features: {} } });
        render(wrap(<AiSettingsPage />));
        expect(await screen.findByText('Qué modelo usa cada cosa')).toBeTruthy();
        expect(screen.getByText('Conectada ···abcd')).toBeTruthy();
        const [main] = screen.getAllByRole('combobox', { name: 'Modelo' });
        if (!main) throw new Error('falta el modelo principal');
        fireEvent.change(main, { target: { value: 'openai::gpt-5' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/ai/models', { main: { provider: 'openai', model: 'gpt-5', effort: null }, fast: null, features: {} }));
    });

    it('quien no administra ve los modelos sin poder cambiarlos', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            sample({ can_manage: false, providers: [provider('anthropic', { connected: true, hint: 'wxyz', status: 'active', models: ['claude-sonnet-5-5'] }), provider('openai'), provider('gemini'), provider('openrouter')] }),
        );
        render(wrap(<AiSettingsPage />, ['viewWorkspace', 'viewDashboards']));
        expect(await screen.findByText('Solo quien administra el negocio puede cambiar los modelos.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Conectar' })).toBeNull();
        for (const select of screen.getAllByRole('combobox', { name: 'Modelo' })) {
            expect((select as HTMLSelectElement).disabled).toBe(true);
        }
    });

    it('muestra en palabras el error guardado de una clave', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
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
    });
});
