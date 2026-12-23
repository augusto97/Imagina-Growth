import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ProceduresPart, SuggestionCard } from './Procedures';
import { ALWAYS, type AgentProcedure, type ProceduresResponse } from './procedures';
import { PublishBar } from './Publish';
import { SectionsEditor } from './Sections';
import type { AgentSettings } from './types';

/* Procedimientos, instrucciones por secciones y borrador que se publica (0.17.0): lo que ve y hace el dueño en el estudio. */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas La 14',
    slug: 'pinturas',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function procedure(patch: Partial<AgentProcedure> = {}): AgentProcedure {
    return {
        id: 'apr_1',
        key: 'devoluciones',
        name: 'Devoluciones',
        trigger: 'El cliente quiere devolver o cambiar un producto',
        steps: '1. Pide el número de pedido.\n2. Explica cómo devolverlo.',
        cautions: 'No prometas el reembolso.',
        handoff: 'El producto llegó dañado.',
        tools: ['get_order_status'],
        conditions: { ...ALWAYS },
        condition_text: '',
        status: 'active',
        origin: 'own',
        template_key: null,
        example: 'Quiero devolver la blusa',
        position: 0,
        uses_count: 3,
        last_used_at: null,
        reviewed: true,
        placeholders: [],
        published: true,
        live: true,
        pending: null,
        stats: { chats: 4, handoffs: 1, orders: 2, revenue: '180000.00' },
        updated_at: '2026-12-05T15:00:00Z',
        ...patch,
    };
}

function list(procedures: AgentProcedure[], patch: Partial<ProceduresResponse> = {}): ProceduresResponse {
    return {
        procedures,
        suggestions: 0,
        usage: { count: procedures.length, active: procedures.filter((p) => p.status === 'active').length, max: 40, max_active: 25 },
        tools: ['get_order_status', 'search_products'],
        stats_days: 30,
        suggesting: false,
        suggest_result: null,
        ai_available: true,
        can_manage: true,
        ...patch,
    };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Procedimientos» en «Lo que sabe»', () => {
    it('sin ninguno, solo el vacío dice cómo empezar: nada repetido ni apagado (0.84.0)', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(list([], { ai_available: false }));
        const buttons = () => screen.getAllByRole('button').map((b) => b.textContent);
        const { unmount } = render(wrap(<ProceduresPart onTest={() => undefined} />));
        expect(await screen.findByText('Enséñale qué hacer en cada situación')).toBeInTheDocument();
        expect(buttons()).toEqual(['Desde una plantilla', 'Nuevo']);
        expect(screen.queryByText(/en total/)).toBeNull();
        unmount();
        get.mockResolvedValue(list([]));
        render(wrap(<ProceduresPart onTest={() => undefined} />));
        await screen.findByText('Enséñale qué hacer en cada situación');
        expect(buttons()).toEqual(['Desde una plantilla', 'Nuevo', 'Sugerir con IA']);
    });

    it('lista cada uno con cuándo aplica, su uso y lo que falta publicar; busca y filtra', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            list([
                procedure(),
                procedure({
                    id: 'apr_2',
                    key: 'fuera_horario',
                    name: 'Fuera del horario',
                    trigger: 'Escriben de noche',
                    status: 'off',
                    live: false,
                    pending: 'added',
                    published: false,
                    condition_text: 'Solo fuera del horario de atención',
                    conditions: { ...ALWAYS, hours: 'closed' },
                    stats: { chats: 0, handoffs: 0, orders: 0, revenue: '0.00' },
                }),
            ]),
        );
        const onTest = vi.fn();
        const user = userEvent.setup();
        render(wrap(<ProceduresPart onTest={onTest} />));

        expect(await screen.findByText('Devoluciones')).toBeTruthy();
        expect(screen.getByText('Solo fuera del horario de atención')).toBeTruthy();
        expect(screen.getByText('Nuevo sin publicar')).toBeTruthy();
        expect(screen.getByText(/2 de 40 en total/)).toBeTruthy();

        await user.type(screen.getByRole('textbox', { name: 'Buscar procedimientos' }), 'noche');
        await waitFor(() => expect(screen.queryByText('Devoluciones')).toBeNull());
        expect(screen.getByText('Fuera del horario')).toBeTruthy();

        await user.clear(screen.getByRole('textbox', { name: 'Buscar procedimientos' }));
        await user.click(screen.getByRole('button', { name: /^Activos/ }));
        expect(screen.queryByText('Fuera del horario')).toBeNull();
        await user.click(screen.getAllByRole('button', { name: 'Probar' })[0] as HTMLElement);
        expect(onTest).toHaveBeenCalledWith('apr_1');
    });

    it('apagar uno lo cambia en el borrador', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([procedure()]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ procedure: procedure({ status: 'off', pending: 'changed' }) });
        const user = userEvent.setup();
        render(wrap(<ProceduresPart onTest={vi.fn()} />));

        await user.click(await screen.findByRole('switch'));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/procedures/apr_1/status', { status: 'off' }));
    });

    it('el editor guarda «Cuando… / Haz… / Cuidado con…» y no deja guardar sin lo esencial', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ procedure: procedure({ id: 'apr_9', pending: 'added' }) });
        const user = userEvent.setup();
        render(wrap(<ProceduresPart onTest={vi.fn()} />));

        await user.click(await screen.findByRole('button', { name: 'Nuevo' }));
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByRole('button', { name: 'Guardar' }).hasAttribute('disabled')).toBe(true);
        await user.type(within(sheet).getByLabelText('Nombre'), 'Pedido que no llegó');
        await user.type(within(sheet).getByLabelText('Cuando…'), 'El pedido no ha llegado');
        await user.type(within(sheet).getByLabelText('Haz…'), 'Consulta el estado del pedido.');
        await user.type(within(sheet).getByLabelText('Cuidado con…'), 'No inventes fechas.');
        await user.click(within(sheet).getByRole('button', { name: 'Guardar' }));

        await waitFor(() =>
            expect(post).toHaveBeenCalledWith(
                '/api/w/ws_1/agent/procedures',
                expect.objectContaining({ name: 'Pedido que no llegó', trigger: 'El pedido no ha llegado', steps: 'Consulta el estado del pedido.', cautions: 'No inventes fechas.', status: 'active' }),
            ),
        );
    });

    it('si otra persona lo guardó mientras se editaba, pregunta en lugar de pisarlo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([procedure()]));
        const put = vi
            .spyOn(api, 'put')
            .mockRejectedValueOnce(new ApiError(409, 'draft_conflict', 'Alguien más cambió lo mismo mientras lo editabas.', {}, { conflicts: ['procedure'] }))
            .mockResolvedValue({ procedure: procedure({ steps: 'Pide la factura.' }) });
        const user = userEvent.setup();
        render(wrap(<ProceduresPart onTest={vi.fn()} />));

        await user.click(await screen.findByRole('button', { name: /^Devoluciones/ }));
        const steps = await screen.findByLabelText('Haz…');
        await user.clear(steps);
        await user.type(steps, 'Pide la factura.');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        // Va con la fecha del que se abrió.
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/procedures/apr_1', expect.objectContaining({ steps: 'Pide la factura.', seen: '2026-12-05T15:00:00Z' })));

        const ask = await screen.findByRole('alertdialog');
        expect(ask.textContent).toContain('Devoluciones');
        await user.click(within(ask).getByRole('button', { name: 'Dejar lo mío' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(2));
        expect(put.mock.calls[1]?.[1]).not.toHaveProperty('seen');
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    });

    it('una propuesta de la IA con algo por completar no se activa; se puede aprobar apagada o descartar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ procedure: procedure({ origin: 'ai', status: 'off' }) });
        const user = userEvent.setup();
        render(wrap(<SuggestionCard p={procedure({ id: 'apr_5', origin: 'ai', reviewed: false, steps: 'Devuelve en [días] días.' })} tools={['get_order_status']} />));

        expect(screen.getByText('Falta completar')).toBeTruthy();
        expect(screen.getByRole('button', { name: /Aprobar y activar/ }).hasAttribute('disabled')).toBe(true);
        await user.click(screen.getByRole('button', { name: 'Aprobar apagado' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/procedures/apr_5/accept', expect.objectContaining({ activate: false, steps: 'Devuelve en [días] días.' })));
        await user.click(screen.getByRole('button', { name: /Descartar/ }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/procedures/apr_5/dismiss'));
    });
});

describe('borrador y publicar', () => {
    it('sin cambios pendientes no aparece', () => {
        const { container } = render(wrap(<PublishBar draft={{ pending: 0, updated_at: null, published_at: null, version: null }} dirty={false} />));
        expect(container.textContent).toBe('');
    });

    it('muestra lo que falta, publica y no deja publicar con cambios sin guardar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ version: { id: 'agv_1', number: 2, published_at: '2026-12-06T10:00:00Z', changes: 3 }, draft: { pending: 0 } });
        const user = userEvent.setup();
        const { rerender } = render(wrap(<PublishBar draft={{ pending: 3, updated_at: '2026-12-06T09:00:00Z', published_at: '2026-12-01T10:00:00Z', version: 1 }} dirty />));

        expect(screen.getByText('Tienes 3 cambios sin publicar')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Publicar' }).hasAttribute('disabled')).toBe(true);

        rerender(wrap(<PublishBar draft={{ pending: 3, updated_at: '2026-12-06T09:00:00Z', published_at: '2026-12-01T10:00:00Z', version: 1 }} dirty={false} />));
        await user.click(screen.getByRole('button', { name: 'Publicar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/config/publish'));
    });

    it('«Ver cambios» muestra el antes y el después; «Descartar cambios» pide confirmación', async () => {
        const config = {
            changes: [{ kind: 'section', key: 'tono', name: 'Tono', change: 'changed', before: 'Trata de usted.', after: 'Tutea al cliente.' }],
            draft: { pending: 1, updated_at: null, published_at: null, version: null },
            versions: [{ id: 'agv_1', number: 1, published_at: '2026-12-01T10:00:00Z', published_by: 'Dueño', changes: 2 }],
            can_manage: true,
        };
        // Sin casos de prueba (0.18.0): «Publicar» publica directo.
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('/agent/tests') ? { cases: [], suggestions: [], last_run: null, limits: { max_cases: 25, daily_runs: 20, runs_today: 0, max_saved: 50 }, settings: { score_chats: true, test_before_publish: false }, ai_available: true } : config),
        );
        const post = vi.spyOn(api, 'post').mockResolvedValue({ discarded: 1, draft: { pending: 0 } });
        const user = userEvent.setup();
        render(wrap(<PublishBar draft={{ pending: 1, updated_at: null, published_at: null, version: null }} dirty={false} />));

        await user.click(screen.getByRole('button', { name: 'Ver cambios' }));
        const dialog = await screen.findByRole('dialog');
        expect(await within(dialog).findByText('Trata de usted.')).toBeTruthy();
        expect(within(dialog).getByText('Tutea al cliente.')).toBeTruthy();
        expect(within(dialog).getByText(/Versión 1 · .* · Dueño · 2 cambios/)).toBeTruthy();
        await user.keyboard('{Escape}');

        await user.click(screen.getByRole('button', { name: 'Descartar cambios' }));
        const confirm = await screen.findByRole('alertdialog').catch(() => screen.findByRole('dialog'));
        await user.click(within(confirm).getByRole('button', { name: 'Descartar cambios' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/config/discard'));
    });
});

describe('instrucciones por secciones', () => {
    function Harness({ initial, dirty = false }: { initial: AgentSettings['instruction_sections']; dirty?: boolean }) {
        const [s, setS] = useState({ instruction_sections: initial } as AgentSettings);
        return <SectionsEditor s={s} set={(patch) => setS((prev) => ({ ...prev, ...patch }))} errors={{}} dirty={dirty} />;
    }

    it('cada sección con su medidor y cuándo aplica; agrega las sugeridas y mueve el orden', async () => {
        const user = userEvent.setup();
        render(wrap(<Harness initial={[{ key: 'general', title: 'Instrucciones generales', body: 'Ofrece la valoración gratis.', conditions: { ...ALWAYS } }]} />));

        expect(screen.getByText('28 de 3000 caracteres')).toBeTruthy();
        expect(screen.getByText('28 de 8000 caracteres')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Tono' }));
        expect(screen.getByDisplayValue('Tono')).toBeTruthy();
        await user.click(screen.getAllByRole('button', { name: 'Subir la sección' })[1] as HTMLElement);
        const titles = screen.getAllByRole('textbox', { name: 'Título de la sección' }).map((el) => (el as HTMLInputElement).value);
        expect(titles).toEqual(['Tono', 'Instrucciones generales']);
    });

    it('«Revisar» trae lo que conviene arreglar en cada sección; con cambios sin guardar pide guardar primero', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            sections: [{ key: 'general', title: 'Instrucciones generales', issues: [{ kind: 'placeholder', fix: 'Completa lo que está entre corchetes: [monto].' }] }],
        });
        const user = userEvent.setup();
        const initial = [{ key: 'general', title: 'Instrucciones generales', body: 'Envío gratis desde [monto].', conditions: { ...ALWAYS } }];
        const { rerender } = render(wrap(<Harness initial={initial} dirty />));
        expect(screen.getByRole('button', { name: 'Revisar' }).hasAttribute('disabled')).toBe(true);
        expect(screen.getByText('Guarda los cambios para revisarlos.')).toBeTruthy();

        rerender(wrap(<Harness initial={initial} />));
        await user.click(screen.getByRole('button', { name: 'Revisar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/instructions/review'));
        expect(await screen.findByText(/Completa lo que está entre corchetes: \[monto\]/)).toBeTruthy();
    });
});
