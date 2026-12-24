import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { AgentPage } from './AgentPage';
import { agentKeys } from './api';
import type { AgentLookup } from './agents';
import { changeSideText } from './changeText';
import { draftConflict, draftPatch, rebase, same } from './draftForm';
import { savedText, SETTING_PARTS, settingsPayload } from './logic';
import { defaultReview } from './reviewer';
import type { AgentSettings, AgentSettingsResponse } from './types';

/* El borrador del agente por partes (0.77.0, docs/inteligencia.md §6.14): guardar una sección no se lleva lo de otra. */

const PUBLISHED: AgentSettings = {
    enabled: true,
    default_mode: 'auto',
    scope: null,
    tone: null,
    persona_name: 'Sofía',
    policies: { shipping: '', returns: '', payment_methods: '', hours: '', other: '' },
    handoff_rules: { keywords: ['asesor'], intents: [], on_sale: true, on_booking: true, notify_sale: true, unreadable_media: 'ask', unknown_answer: 'ask_team', team_wait_minutes: 15 },
    attention: { when: 'always', wait_minutes: 5, instant_out_of_hours: true, who: 'everyone', resume_hours: null },
    personality: { style: 'warm', address: 'tu', emojis: 'few', length: 'short', greeting: null },
    avatar: null,
    instructions: null,
    instruction_sections: [],
    skills: { products: true, cart: true, orders: true, loyalty: true, booking: true, qualification: true, quotes: true, knowledge: true, files: true, reviews: true, actions: true },
    follow_up: { enabled: false, steps: [4], team: true, best_hour: true, ask_permission: false, other_channels: true, paid_templates: false },
    learning: { mode: 'auto', memory: true, ask: true, organize: true },
    discount_rules: { enabled: false, coupon_code: null, min_subtotal: null, description: null },
    max_steps: 6,
    review: defaultReview('Déjame revisarlo con el equipo y ya te respondo.'),
    updated_at: null,
} as unknown as AgentSettings;

type Rec = Record<string, unknown>;
const isRec = (v: unknown): v is Rec => typeof v === 'object' && v !== null && !Array.isArray(v);

/** Junta lo que llega con el borrador, opción por opción, como el hub. */
function merge<T extends object>(target: T, patch: Rec): T {
    const out = { ...(target as Rec) };
    for (const [k, v] of Object.entries(patch)) out[k] = isRec(v) && isRec(out[k]) ? { ...out[k], ...v } : v;
    return out as T;
}

const INSTANT = ['enabled', 'default_mode', 'learning'];

/** Un hub de mentira con lo publicado y su borrador: `?view=draft` es la única forma de ver el borrador. */
function fakeHub() {
    const hub = { published: structuredClone(PUBLISHED), draft: structuredClone(PUBLISHED), puts: [] as Rec[], conflictOn: null as string | null, canManage: true };
    const pending = () => Object.keys(hub.draft).filter((k) => !same((hub.draft as unknown as Rec)[k], (hub.published as unknown as Rec)[k])).length;
    const summary = () => ({ pending: pending(), updated_at: null, published_at: null, version: 3 });
    const response = (view: 'draft' | 'published'): AgentSettingsResponse =>
        ({ settings: structuredClone(hub[view]), live: { attention: hub.published.attention }, can_manage: hub.canManage, ai_available: true, mcp: { url: 'https://hub.test/api/mcp', in_plan: true }, whatsapp: { connected: true, name: 'Tienda' }, channels: ['whatsapp'], services: { qualification: { sets: 1, active: 1 }, booking: { module: true, services: 2 } }, draft: summary() }) as unknown as AgentSettingsResponse;
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/agent/settings')) return Promise.resolve(response(path.includes('view=draft') ? 'draft' : 'published'));
        if (path.includes('/agent/config')) return Promise.resolve({ changes: [], draft: summary(), versions: [] });
        if (path.includes('/agent/agents')) return Promise.resolve({ agents: [], routing: [] });
        // Lo demás de la pantalla (lo de hoy, lo que espera respuesta) no hace falta aquí.
        return new Promise(() => undefined);
    });
    const put = vi.spyOn(api, 'put').mockImplementation((_path: string, body?: unknown) => {
        const { overwrite } = body as Rec;
        const changes = Object.fromEntries(Object.entries(body as Rec).filter(([k]) => !['base', 'draft', 'overwrite'].includes(k)));
        hub.puts.push(body as Rec);
        if (hub.conflictOn !== null && overwrite !== true) {
            return Promise.reject(new ApiError(409, 'draft_conflict', 'Alguien más cambió lo mismo mientras lo editabas.', {}, { conflicts: [hub.conflictOn], settings: structuredClone(hub.draft), draft: summary() }));
        }
        hub.draft = merge(hub.draft, changes);
        hub.published = merge(hub.published, Object.fromEntries(Object.entries(changes).filter(([k]) => INSTANT.includes(k))));
        return Promise.resolve({ settings: structuredClone(hub.draft), draft: summary() });
    });
    return { hub, put };
}

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', slug: 'sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: true, services: true }, requires_two_factor: false,
} as unknown as Workspace;
const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@example.com', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function open(query: string) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/bandeja/agente?${query}`]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <AgentPage />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return client;
}

const save = () => userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
const toasts = () => useToasts.getState().toasts.map((t) => (t as { message?: string; title?: string }).message ?? (t as { title?: string }).title);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    window.scrollTo = vi.fn();
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Claude y ChatGPT» en el estudio', () => {
    it('trae la dirección del conector y sus pasos', async () => {
        fakeHub();
        open('seccion=conectar');
        expect(await screen.findByLabelText('Dirección para conectarlo')).toHaveValue('https://hub.test/api/mcp');
        expect(screen.getByRole('button', { name: 'Claude y ChatGPT' })).toHaveAttribute('aria-current', 'page');
    });

    it('un asesor también la ve: conecta el suyo', async () => {
        const { hub } = fakeHub();
        hub.canManage = false;
        open('seccion=conectar');
        expect(await screen.findByLabelText('Dirección para conectarlo')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Cómo atiende' })).toBeNull();
    });
});

describe('la pantalla del agente con cambios sin publicar', () => {
    it('después de guardar y al recargar muestra el borrador, y guardar otra sección no se lo lleva', async () => {
        const { hub } = fakeHub();
        open('seccion=atiende&parte=avisos');
        await userEvent.click(await screen.findByRole('radio', { name: /Te avisa y sigue atendiendo/ }));
        await userEvent.click(screen.getByRole('radio', { name: /Agenda sola/ }));
        await save();
        await waitFor(() => expect(hub.puts).toHaveLength(1));
        // Solo lo que cambió y cómo estaba.
        expect(hub.puts[0]).toEqual({ draft: true, handoff_rules: { on_sale: false, on_booking: false }, base: { handoff_rules: { on_sale: true, on_booking: true } } });
        expect(screen.getByRole('radio', { name: /Te avisa y sigue atendiendo/ })).toBeChecked();
        expect(screen.getByRole('radio', { name: /Agenda sola/ })).toBeChecked();
        await waitFor(() => expect(toasts()).toContain('Guardado en el borrador. Tu agente lo usa cuando publiques.'));

        // Recargar: otra vez el borrador, no lo publicado.
        cleanup();
        open('seccion=atiende&parte=avisos');
        expect(await screen.findByRole('radio', { name: /Te avisa y sigue atendiendo/ })).toBeChecked();
        expect(screen.getByRole('radio', { name: /Agenda sola/ })).toBeChecked();

        // «Cómo aprende» → «Te pide aprobar»: dice que se aplica al guardar y no toca lo pendiente.
        cleanup();
        open('seccion=aprendizaje');
        expect(await screen.findByText('Lo que cambies aquí se aplica al guardar: no pasa por «Publicar».')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('radio', { name: /Te pide aprobar/ }));
        expect(screen.getByText('Tienes cambios sin guardar. Se aplican al guardar, sin publicar.')).toBeInTheDocument();
        await save();
        await waitFor(() => expect(hub.puts).toHaveLength(2));
        expect(hub.puts[1]).toEqual({ draft: true, learning: { mode: 'review' }, base: { learning: { mode: 'auto' } } });
        expect(hub.draft.handoff_rules).toMatchObject({ on_sale: false, on_booking: false });
        await waitFor(() => expect(toasts()).toContain('Guardado. Tu agente ya funciona así.'));
    });

    it('si otra persona guarda mientras escribes, entra lo suyo y se conserva lo que no has guardado', async () => {
        const { hub } = fakeHub();
        const client = open('seccion=atiende&parte=avisos');
        await userEvent.click(await screen.findByRole('radio', { name: /Agenda sola/ }));
        hub.draft = merge(hub.draft, { handoff_rules: { unreadable_media: 'handoff' } });
        await client.invalidateQueries({ queryKey: agentKeys.studio('ws_1') });
        await waitFor(() => expect(screen.getAllByRole('radio', { name: /Te pasa el chat/ }).at(-1)).toBeChecked());
        expect(screen.getByRole('radio', { name: /Agenda sola/ })).toBeChecked();
        await save();
        await waitFor(() => expect(hub.puts).toHaveLength(1));
        expect(hub.puts[0]).toEqual({ draft: true, handoff_rules: { on_booking: false }, base: { handoff_rules: { on_booking: true } } });
    });

    it('si cambió lo mismo, pregunta con cuál quedarse', async () => {
        const { hub } = fakeHub();
        open('seccion=atiende&parte=avisos');
        await userEvent.click(await screen.findByRole('radio', { name: /Agenda sola/ }));
        hub.conflictOn = 'handoff_rules.on_booking';
        await save();
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).getByText(/guardó cambios en: Avisos y traspasos/)).toBeInTheDocument();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Dejar lo mío' }));
        await waitFor(() => expect(hub.puts).toHaveLength(2));
        expect(hub.puts[1]).toMatchObject({ overwrite: true, handoff_rules: { on_booking: false } });
        await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());

        await userEvent.click(screen.getAllByRole('radio', { name: /Te pasa el chat/ })[1] as HTMLElement);
        await save();
        await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Dejar lo de la otra persona' }));
        // Lo del hub (la cita sola) y nada por guardar.
        expect(screen.getByRole('radio', { name: /Agenda sola/ })).toBeChecked();
        expect(hub.puts).toHaveLength(3);
    });
});

describe('lo que sale al guardar', () => {
    const patch = (from: AgentSettings, to: AgentSettings) => draftPatch(from, to, settingsPayload, SETTING_PARTS);

    it('sin tocar nada no hay nada que guardar, y volver a como estaba tampoco es un cambio', () => {
        expect(patch(PUBLISHED, structuredClone(PUBLISHED)).fields).toEqual([]);
        expect(patch(PUBLISHED, { ...PUBLISHED, persona_name: 'Sofía ' }).fields).toEqual([]);
        expect(patch(PUBLISHED, { ...PUBLISHED, discount_rules: { enabled: false, coupon_code: '', min_subtotal: '', description: '' } }).fields).toEqual([]);
        expect(patch(PUBLISHED, { ...PUBLISHED, max_steps: 4 })).toEqual({ changes: { max_steps: 4 }, base: { max_steps: 6 }, fields: ['max_steps'] });
    });

    it('lo nuevo del servidor entra debajo de lo que se está cambiando', () => {
        const mine = { ...PUBLISHED, persona_name: 'Laura' };
        const theirs = { ...PUBLISHED, persona_name: 'Marta', max_steps: 3 };
        const next = rebase(PUBLISHED, mine, theirs, SETTING_PARTS);
        expect(next.form).toMatchObject({ persona_name: 'Laura', max_steps: 3 });
        // Conserva cómo estaba cuando lo empezó a cambiar: así el hub ve que alguien más lo cambió.
        expect(patch(next.base, next.form)).toEqual({ changes: { persona_name: 'Laura' }, base: { persona_name: 'Sofía' }, fields: ['persona_name'] });
        expect(rebase(PUBLISHED, mine, theirs, SETTING_PARTS, ['persona_name']).form.persona_name).toBe('Marta');
    });

    it('qué se dice al guardar y qué es un choque', () => {
        expect(savedText(['learning'], 2)).toBe('now');
        expect(savedText(['handoff_rules'], 2)).toBe('draft');
        expect(savedText(['learning', 'handoff_rules'], 2)).toBe('both');
        // Se devolvió a lo publicado: no queda nada por publicar.
        expect(savedText(['handoff_rules'], 0)).toBe('now');
        expect(draftConflict(new ApiError(500, 'server', 'x'), (b) => b.settings)).toBeNull();
    });
});

describe('«Ver cambios» con los nombres de la pantalla', () => {
    const lookup: AgentLookup = { agents: [], accounts: [], main: { key: 'main', name: 'Principal', avatar: null } };
    const side = (key: string, value: Rec, fields = Object.keys(value)) => changeSideText(i18n.t, { kind: 'setting', key, fields }, value, lookup);

    it('avisos y traspasos, revisión, personalidad, horario y seguimiento', () => {
        expect(side('handoff_rules', { on_sale: false, notify_sale: true, on_booking: false })).toBe('Cuando un cliente decide comprar: Te avisa y sigue atendiendo\nCuando agenda una cita: Agenda sola');
        expect(side('handoff_rules', { on_sale: true, notify_sale: true })).toBe('Cuando un cliente decide comprar: Te pasa el chat');
        // Cuando no sabe algo (0.87.0): si pasa el chat, cuánto espera no dice nada.
        expect(side('handoff_rules', { unknown_answer: 'ask_team', team_wait_minutes: 60 })).toBe('Cuando no sabe algo: Le pregunta a tu equipo y sigue atendiendo\nSi nadie contesta en: 1 hora');
        expect(side('handoff_rules', { unknown_answer: 'handoff', team_wait_minutes: 60 })).toBe('Cuando no sabe algo: Te pasa el chat');
        expect(side('review', { hold_text: null, enabled: true })).toContain('Déjame revisarlo con el equipo y ya te respondo.');
        expect(side('personality', { style: 'direct', emojis: 'none' })).toBe('Forma de hablar: Directo\nEmojis: Ninguno');
        expect(side('attention', { when: 'out_of_hours', resume_hours: null })).not.toMatch(/when|out_of_hours|resume/);
        expect(side('follow_up', { enabled: true, steps: [4, 24, 72] })).toContain('4 horas después, Al día siguiente, 3 días después');
    });

    it('ninguna opción muestra la clave con la que se guarda', () => {
        const all = PUBLISHED as unknown as Rec;
        for (const key of ['personality', 'attention', 'handoff_rules', 'skills', 'follow_up', 'discount_rules', 'review']) {
            const text = side(key, all[key] as Rec);
            expect(text, key).not.toMatch(/_|agent\.|\btrue\b|\bfalse\b|\bnull\b/);
            for (const k of Object.keys(all[key] as Rec)) expect(text, `${key}.${k}`).not.toContain(`${k}:`);
        }
    });
});
