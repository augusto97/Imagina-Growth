import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { AgentPart, AgentSaveBar, AgentSelector, useAgentEditor } from './AgentParts';
import { type AgentLookup, type AgentRow, type AgentsResponse, agentUpdateBase, agentUpdatePayload, draftOfAgent, emptyConditions, normalizeAgents } from './agents';
import { AgentsSection } from './Agents';
import { ConflictDialog } from './ConflictDialog';
import { RoutingCard } from './Routing';
import type { AgentSettings } from './types';

/* Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md §4 «SPA»): el selector, la herencia, crear desde una
 * plantilla con el tope del plan, las reglas y «Probar una situación», con la API simulada. */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    slug: 'envios',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false };

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function row(patch: Partial<AgentRow> = {}): AgentRow {
    return {
        key: 'soporte',
        name: 'Soporte',
        role: 'support',
        avatar: '🧰',
        description: 'Pedidos, envíos y cambios.',
        status: 'active',
        is_new: false,
        pending_delete: false,
        own: { persona_name: null, personality: null, scope: null, instruction_sections: null, skills: null, actions: null, discount_rules: null, follow_up: null, max_steps: null },
        transfer: { enabled: true, to: null, when: null },
        handoff_assignees: [],
        stats_30d: { chats: 12, resolved: 9, handoffs: 2, cases: 0, transfers_out: 1, transfers_in: 0, avg_score: 4.4, revenue: '420000', orders: 3 },
        ...patch,
    };
}

function agentsResponse(patch: Partial<AgentsResponse> = {}): AgentsResponse {
    return {
        agents: [],
        routing: [],
        limits: { max: 2, used: 0, upgrade_plan: 'Crecer' },
        templates: [
            { role: 'sales', name: 'Ventas', avatar: '🛍️', description: 'Responde precios y cierra la venta.', available: true, reason: null },
            { role: 'support', name: 'Soporte', avatar: '🧰', description: 'Pedidos, envíos y cambios.', available: true, reason: null },
        ],
        topics: [],
        accounts: [{ id: 'cha_1', channel: 'whatsapp', name: 'Ventas Bogotá' }],
        ...patch,
    };
}

const lookup: AgentLookup = { main: { key: 'main', name: 'Principal', avatar: '🤖' }, agents: [{ key: 'soporte', name: 'Soporte', avatar: '🧰' }], accounts: [] };

const principal = {
    enabled: true,
    default_mode: 'auto',
    persona_name: 'Sofía',
    avatar: '🤖',
    scope: null,
    tone: null,
    personality: { style: 'warm', address: 'tu', emojis: 'few', length: 'short', greeting: null },
    instruction_sections: [],
    skills: { products: true, cart: true, orders: true, loyalty: false, booking: false, qualification: false, quotes: false, knowledge: true, files: true, reviews: true },
    discount_rules: { enabled: false, coupon_code: null, min_subtotal: null, description: null },
    follow_up: { enabled: false },
    max_steps: 6,
} as unknown as AgentSettings;

function toastTitles() {
    return useToasts.getState().toasts.map((t) => t.title);
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el selector de agente del estudio', () => {
    it('muestra el principal y los agentes con su estado; elegir uno o «Ver todos» avisa', async () => {
        const onChange = vi.fn();
        const onManage = vi.fn();
        const user = userEvent.setup();
        render(wrap(<AgentSelector value="main" main={lookup.main} agents={[row(), row({ key: 'cobranza', name: 'Cobranza', avatar: '💳', is_new: true })]} onChange={onChange} onManage={onManage} />));

        await user.click(screen.getByRole('button', { name: 'Agente: 🤖 Principal. Cambiar de agente' }));
        expect(screen.getByText('¿A qué agente le cambias esto?')).toBeTruthy();
        const nuevo = screen.getByRole('menuitem', { name: /Cobranza/ });
        expect(within(nuevo).getByText('Nuevo, sin publicar')).toBeTruthy();
        await user.click(screen.getByRole('menuitem', { name: 'Soporte' }));
        expect(onChange).toHaveBeenCalledWith('soporte');

        await user.click(screen.getByRole('button', { name: 'Agente: 🤖 Principal. Cambiar de agente' }));
        await user.click(screen.getByRole('menuitem', { name: 'Ver todos los agentes' }));
        expect(onManage).toHaveBeenCalled();
    });
});

function Editor() {
    const editor = useAgentEditor('soporte');
    return (
        <>
            <AgentPart editor={editor} part="personalidad" ctx={{ principal, store: true, services: false, bookings: false }} />
            <ConflictDialog fields={editor.conflict ? [editor.name] : null} whole saving={editor.saving} onClose={editor.closeConflict} onKeepMine={() => editor.save(true)} onTakeTheirs={editor.takeTheirs} />
            <AgentSaveBar editor={editor} raised={false} />
        </>
    );
}

describe('lo que hereda un agente y lo que personaliza', () => {
    it('hereda el nombre con el que se presenta; «Personalizar» lo deja cambiar y guarda solo eso', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/agent/agents/soporte') ? { agent: row(), effective: {} } : {}));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ agent: row({ own: { ...row().own, persona_name: 'Tomás' } }) });
        const user = userEvent.setup();
        render(wrap(<Editor />));

        const block = await screen.findByRole('region', { name: 'Nombre con el que se presenta (opcional)' });
        expect(within(block).getByText('Usa lo del principal')).toBeTruthy();
        const input = within(block).getByRole('textbox');
        expect((input as HTMLInputElement).value).toBe('Sofía');
        // Lo heredado se ve, pero no se cambia aquí (el campo va dentro de un fieldset deshabilitado).
        expect(input.closest('fieldset')?.disabled).toBe(true);

        await user.click(within(block).getByRole('button', { name: 'Personalizar' }));
        expect(within(block).getByText('Propio')).toBeTruthy();
        await user.clear(within(block).getByRole('textbox'));
        await user.type(within(block).getByRole('textbox'), 'Tomás');
        expect(screen.getByText('Tienes cambios sin guardar en 🧰 Soporte')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/agents/soporte', { own: { persona_name: 'Tomás' }, base: { own: { persona_name: null } } }));
        await waitFor(() => expect(toastTitles()).toContain('Se guardaron los cambios de 🧰 Soporte en el borrador'));
    });

    it('«Volver a usar lo del principal» manda null', async () => {
        const custom = row({ own: { ...row().own, persona_name: 'Tomás' } });
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/agent/agents/soporte') ? { agent: custom, effective: {} } : {}));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ agent: row() });
        const user = userEvent.setup();
        render(wrap(<Editor />));

        const block = await screen.findByRole('region', { name: 'Nombre con el que se presenta (opcional)' });
        expect(within(block).getByRole<HTMLInputElement>('textbox').value).toBe('Tomás');
        await user.click(within(block).getByRole('button', { name: 'Volver a usar lo del principal' }));
        expect(within(block).getByRole<HTMLInputElement>('textbox').value).toBe('Sofía');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/agents/soporte', { own: { persona_name: null }, base: { own: { persona_name: 'Tomás' } } }));
    });
});

describe('dos personas en el mismo agente', () => {
    it('lo que la otra guardó entre tanto no se devuelve a como estaba', () => {
        const loaded = row();
        const draft = { ...draftOfAgent(loaded), name: 'Soporte técnico' };
        // Solo va el nombre, con el de antes: la descripción que la otra persona cambió no se toca.
        const payload = agentUpdatePayload(loaded, draft);
        expect(payload).toEqual({ name: 'Soporte técnico' });
        expect(agentUpdateBase(loaded, payload)).toEqual({ name: 'Soporte' });
    });

    it('si cambió lo mismo, el guardado queda esperando con cuál quedarse', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/agent/agents/soporte') ? { agent: row(), effective: {} } : {}));
        const put = vi
            .spyOn(api, 'put')
            .mockRejectedValueOnce(new ApiError(409, 'draft_conflict', 'Alguien más cambió lo mismo mientras lo editabas.', {}, { conflicts: ['own.persona_name'] }))
            .mockResolvedValue({ agent: row({ own: { ...row().own, persona_name: 'Laura' } }) });
        const user = userEvent.setup();
        render(wrap(<Editor />));

        const block = await screen.findByRole('region', { name: 'Nombre con el que se presenta (opcional)' });
        await user.click(within(block).getByRole('button', { name: 'Personalizar' }));
        await user.clear(within(block).getByRole('textbox'));
        await user.type(within(block).getByRole('textbox'), 'Laura');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        const ask = await screen.findByRole('alertdialog');
        await user.click(within(ask).getByRole('button', { name: 'Dejar lo mío' }));
        await waitFor(() => expect(put.mock.calls[1]?.[1]).toMatchObject({ own: { persona_name: 'Laura' }, overwrite: true }));
        await waitFor(() => expect(toastTitles()).toContain('Se guardaron los cambios de 🧰 Soporte en el borrador'));
    });
});

describe('la sección «Agentes»', () => {
    it('sin agentes vende la idea y crea uno desde una plantilla', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(agentsResponse());
        const post = vi.spyOn(api, 'post').mockResolvedValue({ agent: row({ is_new: true }) });
        const onConfigure = vi.fn();
        const user = userEvent.setup();
        render(wrap(<AgentsSection lookup={lookup} onConfigure={onConfigure} />));

        expect(await screen.findByText('Un agente para cada cosa: ventas, soporte, cobranza')).toBeTruthy();
        expect(screen.getByText(/Mientras no crees uno, todo sigue igual/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Nuevo agente' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText('Queda en el borrador: no atiende a nadie hasta que publiques.')).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: /Soporte/ }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/agents', { template: 'support' }));
        await waitFor(() => expect(onConfigure).toHaveBeenCalledWith('soporte'));
        expect(toastTitles()).toContain('Listo: 🧰 Soporte quedó en el borrador');
    });

    it('en el tope del plan, el 422 dice qué plan da más', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(agentsResponse());
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Tu plan incluye 2 agentes.', {}, { message: 'Tu plan incluye 2 agentes.', code: 'limit', upgrade_plan: 'Escalar' }));
        const user = userEvent.setup();
        render(wrap(<AgentsSection lookup={lookup} onConfigure={vi.fn()} />));

        await user.click(await screen.findByRole('button', { name: 'Nuevo agente' }));
        const dialog = await screen.findByRole('dialog');
        await user.click(within(dialog).getByRole('button', { name: /Ventas/ }));
        expect(await within(dialog).findByRole('link', { name: 'Pasar al plan Escalar' })).toBeTruthy();
        expect(within(dialog).getAllByText('Tu plan incluye 2 agentes.').length).toBeGreaterThan(0);
    });

    it('sin agentes en el plan, lo explica y lleva a los planes', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(agentsResponse({ limits: { max: 0, used: 0, upgrade_plan: 'Crecer' } }));
        render(wrap(<AgentsSection lookup={lookup} onConfigure={vi.fn()} />));
        expect(await screen.findByText('Varios agentes vienen en un plan superior')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Pasar al plan Crecer' }).getAttribute('href')).toBe('/w/ws_1/facturacion');
    });

    it('con agentes: la lista con sus cifras y pausar con «Deshacer»', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            ...agentsResponse({ agents: [row()], limits: { max: 2, used: 1, upgrade_plan: null } }),
            main_stats_30d: { chats: 8, resolved: 4, handoffs: 1, transfers_out: 0, transfers_in: 0, avg_score: null, revenue: '0', orders: 0 },
        });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        render(wrap(<AgentsSection lookup={lookup} onConfigure={vi.fn()} />));

        expect(await screen.findByText('1 de 2 agentes además del principal')).toBeTruthy();
        expect(screen.getByText(/^75\s?%$/)).toBeTruthy();
        // La tarjeta del principal también dice cómo le fue.
        expect(screen.getByText(/^50\s?%$/)).toBeTruthy();
        expect(screen.getAllByRole('definition').map((d) => d.textContent)).toContain('8');
        expect(screen.getByText('$420.000')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Pausar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/agents/soporte/pause'));
        await waitFor(() => expect(toastTitles()).toContain('🧰 Soporte quedó en pausa: sus chats los atiende el principal'));
        useToasts.getState().toasts[0]?.action?.onClick();
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/agents/soporte/resume'));
    });
});

describe('«A quién va cada chat»', () => {
    const data = agentsResponse({ agents: [row(), row({ key: 'cobranza', name: 'Cobranza', avatar: '💳' })], limits: { max: 2, used: 2, upgrade_plan: null } });
    const fullLookup: AgentLookup = { ...lookup, agents: data.agents, accounts: data.accounts };

    it('una regla nueva se arma en la hoja, se lee como frase y se guarda la lista entera', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ routing: [] });
        const user = userEvent.setup();
        render(wrap(<RoutingCard data={data} lookup={fullLookup} />));

        expect(screen.getByText(/Sin reglas, el principal atiende todos los chats/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Agregar regla' }));
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByText('Nueva regla')).toBeTruthy();
        expect(within(sheet).getByText(/Sin condiciones, esta regla toma todos los chats/)).toBeTruthy();
        await user.selectOptions(within(sheet).getByLabelText('Va a'), 'cobranza');
        await user.click(within(sheet).getByRole('checkbox', { name: 'WhatsApp' }));
        await user.selectOptions(within(sheet).getByLabelText('Si habla de'), 'payment');
        const preview = within(sheet).getByText('Así se lee').parentElement as HTMLElement;
        expect(preview.textContent).toContain('Si llega por WhatsApp y habla de pagos o cobros');
        expect(preview.textContent).toContain('💳 Cobranza');
        await user.click(within(sheet).getByRole('button', { name: 'Guardar la regla' }));
        await waitFor(() =>
            expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/routing', {
                rules: [{ agent: 'cobranza', conditions: { ...emptyConditions(), channels: ['whatsapp'], topic: 'payment' } }],
                base: [],
            }),
        );
        await waitFor(() => expect(toastTitles()).toContain('Se guardaron las reglas en el borrador'));
    });

    it('un tema propio pide el texto antes de guardar', async () => {
        const user = userEvent.setup();
        render(wrap(<RoutingCard data={data} lookup={fullLookup} />));
        await user.click(screen.getByRole('button', { name: 'Agregar regla' }));
        const sheet = await screen.findByRole('dialog');
        await user.selectOptions(within(sheet).getByLabelText('Si habla de'), 'custom');
        expect(within(sheet).getByRole<HTMLButtonElement>('button', { name: 'Guardar la regla' }).disabled).toBe(true);
        expect(within(sheet).getByText('Escribe de qué habla el cliente.')).toBeTruthy();
        await user.type(within(sheet).getByLabelText('¿De qué habla?'), 'devoluciones');
        expect(within(sheet).getByRole<HTMLButtonElement>('button', { name: 'Guardar la regla' }).disabled).toBe(false);
    });

    it('ordenar y quitar reglas guarda la lista; quitar trae «Deshacer»', async () => {
        const rules = [
            { agent: 'soporte', conditions: { ...emptyConditions(), topic: 'order' as const } },
            { agent: 'cobranza', conditions: { ...emptyConditions(), topic: 'payment' as const } },
        ];
        const put = vi.spyOn(api, 'put').mockResolvedValue({ routing: [] });
        const user = userEvent.setup();
        render(wrap(<RoutingCard data={{ ...data, routing: rules }} lookup={fullLookup} />));

        const list = screen.getByRole('list', { name: 'A quién va cada chat' });
        expect(within(list).getAllByRole('listitem')).toHaveLength(2);
        await user.click(screen.getByRole('button', { name: 'Bajar la regla 1' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/agent/routing', { rules: [rules[1], rules[0]], base: rules }));
        await user.click(screen.getByRole('button', { name: 'Quitar la regla 2' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/agent/routing', { rules: [rules[0]], base: rules }));
        await waitFor(() => expect(toastTitles()).toContain('Se quitó la regla'));
    });

    it('«Probar una situación» dice qué agente lo atendería y por qué regla', async () => {
        const rules = [{ agent: 'cobranza', conditions: { ...emptyConditions(), topic: 'payment' as const } }];
        const post = vi.spyOn(api, 'post').mockResolvedValue({ agent: 'cobranza', rule: 0, topic: 'payment', confidence: 0.92, why: 'Se cumple la regla 1: Si habla de pagos o cobros → Cobranza.' });
        const user = userEvent.setup();
        render(wrap(<RoutingCard data={{ ...data, routing: rules }} lookup={fullLookup} />));

        await user.click(screen.getByRole('button', { name: 'Probar una situación' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Probar' }).disabled).toBe(true);
        await user.selectOptions(within(dialog).getByLabelText('¿Es cliente?'), 'returning');
        await user.type(within(dialog).getByLabelText('El primer mensaje'), '¿Cómo pago la cuota de este mes?');
        await user.click(within(dialog).getByRole('button', { name: 'Probar' }));
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/routing/simulate', {
                view: 'draft',
                channel: 'whatsapp',
                account_id: null,
                source: 'any',
                customer: 'returning',
                hours: 'open',
                text: '¿Cómo pago la cuota de este mes?',
            }),
        );
        expect(await within(dialog).findByText('Lo atendería 💳 Cobranza por la regla 1')).toBeTruthy();
        // El porqué del hub repite la regla que ya se ve debajo: solo el tema.
        expect(within(dialog).getByText('Tema: pagos o cobros')).toBeTruthy();
        expect(within(dialog).queryByText(/Se cumple la regla/)).toBeNull();
        expect(within(dialog).getByText('Regla 1')).toBeTruthy();
    });
});

describe('la respuesta de la API en su forma', () => {
    it('un hub sin la 0.23.0 se ve «sin agentes» y no se cae', () => {
        expect(normalizeAgents({ message: 'Not found' }).agents).toEqual([]);
    });
});
