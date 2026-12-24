import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ActionsPart, SandboxActionNotes } from './Actions';
import type { AgentAction, ActionsResponse } from './actions';
import { ProceduresPart } from './Procedures';
import { ApprovalFigures, ReviewerSection } from './Reviewer';
import type { AgentSettings, ReviewSettings } from './types';

/* Acciones propias y revisor (0.22.0): lo que ve y hace el dueño en el estudio del agente, con la API simulada. */

function workspaceWith(abilities: string[]): Workspace {
    return {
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
        abilities,
        capabilities: { store: true, services: false },
        requires_two_factor: false,
    } as unknown as Workspace;
}

const admin = workspaceWith(['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace']);

function action(patch: Partial<AgentAction> = {}): AgentAction {
    return {
        id: 'aga_1',
        key: 'rastreo',
        type: 'http',
        system: 'api.tienda.co',
        detail: {},
        name: 'Consultar mi envío',
        kind: 'read',
        permission: 'alone',
        mode: 'alone',
        status: 'active',
        when: 'Cuando el cliente pregunta por su envío.',
        fields: [{ key: 'guia', label: 'Número de guía', type: 'string', required: true, description: null, from_customer: true }],
        request: { method: 'GET', url: 'https://api.tienda.co/envios/{{guia}}', headers: {}, body: null, test_url: null },
        auth_type: 'bearer',
        auth_header: null,
        auth_configured: true,
        auth_hint: '4f2a',
        response_fields: [{ path: 'data.estado', label: 'estado' }],
        confirm_template: null,
        done_template: null,
        tested_at: new Date(Date.now() - 3 * 86_400_000).toISOString(),
        test_result: { ok: true, http_status: 200, ms: 240, error: null },
        tested_current: true,
        uses_30d: 12,
        last_used_at: null,
        ...patch,
    };
}

function actions(list: AgentAction[]): ActionsResponse {
    return { actions: list, limits: { max: 20, used: list.length }, variables: ['contacto.nombre', 'contacto.telefono', 'contacto.correo', 'conversacion.id'] };
}

function wrap(node: ReactNode, workspace: Workspace = admin, at = '/w/ws_1/bandeja/agente') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false };
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const settings = { skills: { products: true, cart: true, orders: true, loyalty: false, booking: false, qualification: false, quotes: false, knowledge: true, files: true, reviews: true } } as unknown as AgentSettings;

function Part({ onSet = () => undefined }: { onSet?: (patch: Partial<AgentSettings>) => void }) {
    const [s, setS] = useState(settings);
    return (
        <ActionsPart
            s={s}
            set={(patch) => {
                onSet(patch);
                setS((prev) => ({ ...prev, ...patch }));
            }}
        />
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

/** Pausada sola: su sistema está fallando (0.87.0). */
const failing = (patch: Partial<NonNullable<AgentAction['down']>> = {}): NonNullable<AgentAction['down']> => ({
    since: new Date(Date.now() - 10 * 60_000).toISOString(),
    until: new Date(Date.now() + 20 * 60_000).toISOString(),
    retrying: false,
    error: 'http_5xx',
    http_status: 503,
    check: 'erp.tienda.co responde con un error interno (503). Avísale a quien lo maneja: la falla está allá.',
    ...patch,
});

function Address() {
    return <output data-testid="address">{useLocation().search}</output>;
}

describe('una acción que falla (0.87.0)', () => {
    it('dice que se pausó sola, qué revisar y cuándo la vuelve a intentar; «Probar ahora» abre la prueba', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action({ down: failing() }), action({ id: 'aga_2', key: 'horario', name: 'Consultar horario' })]));
        const user = userEvent.setup();
        render(wrap(<Part />));
        const card = (await screen.findByText('Consultar mi envío')).closest('article') as HTMLElement;
        expect(within(card).getByText('Pausada porque falló')).toBeTruthy();
        expect(within(card).queryByText('Activa')).toBeNull();
        const notice = within(card).getByRole('status');
        expect(notice.textContent).toContain('hace 10 minutos');
        expect(notice.textContent).toContain('Avísale a quien lo maneja: la falla está allá.');
        expect(notice.textContent).toMatch(/la vuelve a intentar dentro de (19|20) minutos/);
        // La que funciona no dice nada de esto.
        expect(within(screen.getByText('Consultar horario').closest('article') as HTMLElement).queryByRole('status')).toBeNull();

        await user.click(within(card).getByRole('button', { name: 'Probar ahora' }));
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByRole('button', { name: /5\s*Probar/ }).getAttribute('aria-current')).toBe('step');
        expect(within(sheet).getByText(/la falla está allá/)).toBeTruthy();
    });

    it('pasada la espera dice que ya la ofrece otra vez y que se quita solo; quien no administra no la prueba', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action({ down: failing({ retrying: true, until: new Date(Date.now() - 60_000).toISOString() }) })]));
        render(wrap(<Part />, workspaceWith(['viewWorkspace', 'useInbox', 'manageInbox'])));
        const card = (await screen.findByText('Consultar mi envío')).closest('article') as HTMLElement;
        expect(within(card).getByText('Volviendo a probar')).toBeTruthy();
        expect(within(card).getByRole('status').textContent).toContain('Tu agente ya la ofrece otra vez');
        expect(within(card).queryByRole('button', { name: 'Probar ahora' })).toBeNull();
    });

    it('el aviso abre esa acción en la prueba y, al cerrarla, la dirección queda limpia', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action({ id: 'aga_9', key: 'otra', name: 'Otra acción' }), action({ down: failing() })]));
        render(
            wrap(
                <>
                    <Part />
                    <Address />
                </>,
                admin,
                '/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones&accion=aga_1',
            ),
        );
        const sheet = await screen.findByRole('dialog', { name: /Consultar mi envío/ });
        expect(within(sheet).getByRole('button', { name: /5\s*Probar/ }).getAttribute('aria-current')).toBe('step');
        await userEvent.setup().keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getByTestId('address').textContent).toBe('?seccion=atiende&parte=acciones');
    });

    it('la prueba que llama al sistema de verdad la recupera al momento', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action({ down: failing() })]));
        const post = vi
            .spyOn(api, 'post')
            .mockResolvedValue({ ok: true, http_status: 200, ms: 90, values: { estado: 'En camino' }, error: null, error_text: null, preview: '{}', action: action({ down: null }) });
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Probar ahora' }));
        const sheet = await screen.findByRole('dialog');
        await user.type(within(sheet).getByLabelText('Número de guía *'), '4455');
        await user.click(within(sheet).getByRole('button', { name: 'Probar ahora' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_1/test', { values: { guia: '4455' }, use_test_url: false }));
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('«Consultar mi envío» volvió a funcionar: tu agente ya la ofrece otra vez.'));
        expect(within(sheet).queryByText(/la falla está allá/)).toBeNull();
    });

    it('con la dirección de prueba no se sabe si el sistema volvió, y lo dice', async () => {
        const write = action({
            kind: 'write',
            confirm_template: 'Crear la garantía de {{guia}}',
            request: { method: 'POST', url: 'https://api.tienda.co/garantias', headers: {}, body: '{"guia": "{{guia}}"}', test_url: 'https://pruebas.tienda.co/garantias' },
            down: failing(),
        });
        vi.spyOn(api, 'get').mockResolvedValue(actions([write]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, http_status: 200, ms: 90, values: {}, error: null, error_text: null, preview: null, action: write });
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Probar ahora' }));
        const sheet = await screen.findByRole('dialog');
        const hint = 'Para saber si tu sistema volvió, quita esta marca: la prueba lo llama de verdad y hace el cambio.';
        expect(within(sheet).getByText(hint)).toBeTruthy();
        await user.type(within(sheet).getByLabelText('Número de guía *'), '4455');
        await user.click(within(sheet).getByRole('button', { name: 'Probar ahora' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/actions/aga_1/test', { values: { guia: '4455' }, use_test_url: true }));
        expect(within(sheet).getByText(/la falla está allá/)).toBeTruthy();
        expect(useToasts.getState().toasts).toEqual([]);

        // Sin la marca, llama a la de verdad (antes de la 0.87.0 seguía llamando a la de prueba).
        await user.click(within(sheet).getByRole('checkbox', { name: 'Usar la URL de prueba' }));
        expect(within(sheet).queryByText(hint)).toBeNull();
        await user.click(within(sheet).getByRole('button', { name: 'Probar ahora' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/actions/aga_1/test', { values: { guia: '4455' }, use_test_url: false }));
    });
});

describe('«Acciones» en «Cómo atiende»', () => {
    it('sin acciones, vende la idea con dos ejemplos; la habilidad las apaga todas', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([]));
        const onSet = vi.fn();
        const user = userEvent.setup();
        render(wrap(<Part onSet={onSet} />));
        expect(await screen.findByText('Tu agente puede hacer más que conversar')).toBeTruthy();
        expect(screen.getByText(/«¿Cuánto vale\?»: busca en tu hoja de Google/)).toBeTruthy();
        expect(screen.getByText(/«Quiero pedir»: el cliente confirma los datos/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Nueva acción' })).toBeTruthy();
        await user.click(screen.getByRole('switch', { name: 'Usar acciones en el chat' }));
        expect(onSet).toHaveBeenCalledWith({ skills: expect.objectContaining({ actions: false, products: true }) as unknown });
    });

    it('lista cada una con su clase, su estado, la última prueba y sus usos', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            actions([
                action(),
                action({ id: 'aga_2', key: 'garantia', name: 'Crear garantía', kind: 'write', status: 'draft', permission: 'customer', mode: 'off', uses_30d: 0, test_result: { ok: false, http_status: null, ms: 8000, error: 'timeout' }, tested_current: false }),
            ]),
        );
        render(wrap(<Part />));
        const first = (await screen.findByText('Consultar mi envío')).closest('article') as HTMLElement;
        expect(within(first).getByText('Consultar')).toBeTruthy();
        // Cómo la usa lo dice su permiso (0.90.0); no hay otra marca de «Activa» o «Pausada».
        expect(within(first).getByRole('button', { name: 'Cómo usa «Consultar mi envío»: La usa sola' })).toBeTruthy();
        expect(within(first).queryByText(/^(Activa|Apagada)$/)).toBeNull();
        expect(within(first).getByText(/hace 3 días · 240 ms/)).toBeTruthy();
        expect(within(first).getByText('12')).toBeTruthy();
        const second = screen.getByText('Crear garantía').closest('article') as HTMLElement;
        expect(within(second).getByText('Cambia algo')).toBeTruthy();
        expect(within(second).getByText('Borrador')).toBeTruthy();
        expect(within(second).getByRole('button', { name: 'Cómo usa «Crear garantía»: Apagada' })).toBeTruthy();
        expect(within(second).getByText(/Tu sistema no respondió a tiempo/)).toBeTruthy();
        expect(within(second).getByText('(de una versión anterior)')).toBeTruthy();
        expect(screen.getByText('2 de 20 acciones')).toBeTruthy();
    });

    it('arma una acción paso a paso, la prueba y solo entonces deja elegir cómo la usa', async () => {
        const saved = action({ status: 'draft', mode: 'off', key: 'consultar_mi_envio', fields: [{ key: 'numero_de_guia', label: 'Número de guía', type: 'string', required: true, description: null, from_customer: true }], request: { method: 'GET', url: 'https://api.tienda.co/envios/{{numero_de_guia}}', headers: {}, body: null, test_url: null }, auth_type: 'none', auth_configured: false, auth_hint: null, response_fields: [], tested_at: null, test_result: null, tested_current: false, uses_30d: 0 });
        vi.spyOn(api, 'get').mockResolvedValue(actions([]));
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/test')) return Promise.resolve({ ok: true, http_status: 200, ms: 240, values: { estado: 'En camino' }, error: null, error_text: null, preview: '{"estado":"En camino"}' });
            return Promise.resolve({ action: saved });
        });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ items: [], alone_understood: false, can_manage: true, action: { ...saved, status: 'active', mode: 'alone' } });
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Nueva acción' }));
        // Primero la lista (0.90.0); la acción en blanco es «Tu propio sistema».
        await user.click(await screen.findByRole('button', { name: 'Tu propio sistema' }));
        const steps = await screen.findByRole('navigation', { name: 'Pasos de la acción' });
        const sheet = screen.getByRole('dialog');

        // 1. Qué hace y cuándo usarla: el nombre interno sale del nombre.
        await user.type(within(sheet).getByLabelText('Nombre'), 'Consultar mi envío');
        expect(within(sheet).getByLabelText<HTMLInputElement>('Nombre interno').value).toBe('consultar_mi_envio');
        await user.type(within(sheet).getByLabelText('Úsala cuando…'), 'Cuando el cliente pregunta por su envío.');

        // 2. Datos que necesita.
        await user.click(within(steps).getByRole('button', { name: /Datos/ }));
        await user.click(within(sheet).getByRole('button', { name: 'Agregar un dato' }));
        await user.type(within(sheet).getByLabelText('Nombre del dato'), 'Número de guía');
        expect(within(sheet).getByLabelText<HTMLInputElement>('Nombre interno del dato').value).toBe('numero_de_guia');

        // 3. La llamada: un dato que no existe se dice en palabras; los chips lo insertan bien.
        await user.click(within(steps).getByRole('button', { name: /La llamada/ }));
        const url = within(sheet).getByLabelText('Dirección (URL)');
        fireEvent.change(url, { target: { value: 'https://api.tienda.co/envios/{{pedido}}' } });
        expect(within(sheet).getByText(/No existe: \{\{pedido\}\}/)).toBeTruthy();
        fireEvent.change(url, { target: { value: 'https://api.tienda.co/envios/' } });
        await user.click(within(sheet).getByRole('button', { name: 'Insertar numero_de_guia' }));
        expect((url as HTMLInputElement).value).toBe('https://api.tienda.co/envios/{{numero_de_guia}}');
        expect(within(sheet).getByText('Lo que sale hacia api.tienda.co')).toBeTruthy();
        expect(within(sheet).getByText('Lo que escribió el cliente: Número de guía.')).toBeTruthy();

        await user.click(within(sheet).getByRole('button', { name: 'Crear la acción' }));
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith(
                '/api/w/ws_1/agent/actions',
                expect.objectContaining({
                    key: 'consultar_mi_envio',
                    name: 'Consultar mi envío',
                    kind: 'read',
                    fields: [{ key: 'numero_de_guia', label: 'Número de guía', type: 'string', required: true, description: null, from_customer: true }],
                    request: { method: 'GET', url: 'https://api.tienda.co/envios/{{numero_de_guia}}', headers: {}, body: null, test_url: null },
                    auth_type: 'none',
                }),
            ),
        );
        // Sin una prueba de esta versión, sigue apagada (y dice por qué).
        const off = await within(sheet).findByRole('button', { name: 'Cómo usa «Consultar mi envío»: Apagada' });
        expect((off as HTMLButtonElement).disabled).toBe(true);
        expect(within(sheet).getByText('Pruébala como está ahora: después eliges cómo la usa.')).toBeTruthy();

        // 5. Probar con un valor de ejemplo.
        await user.click(within(steps).getByRole('button', { name: /Probar/ }));
        await user.type(within(sheet).getByLabelText('Número de guía *'), '7012345678');
        await user.click(within(sheet).getByRole('button', { name: 'Probar ahora' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_1/test', { values: { numero_de_guia: '7012345678' }, use_test_url: false }));
        const result = await within(sheet).findByRole('region', { name: 'Resultado de la prueba' });
        expect(within(result).getByText('Correcta')).toBeTruthy();
        expect(within(result).getByText('Código 200')).toBeTruthy();
        expect(within(result).getByText('En camino')).toBeTruthy();

        await waitFor(() => expect(within(sheet).getByRole<HTMLButtonElement>('button', { name: /^Cómo usa/ }).disabled).toBe(false));
        expect(within(sheet).getByText('Salió bien. Elige abajo cómo la usa tu agente: ahora está apagada.')).toBeTruthy();
        await user.click(within(sheet).getByRole('button', { name: /^Cómo usa/ }));
        // A una que solo consulta no hay nada que el cliente le confirme.
        const options = await screen.findAllByRole('menuitemradio');
        expect(options).toHaveLength(3);
        await user.click(options[0] as HTMLElement);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/permissions/aga_1', { mode: 'alone' }));
        expect(await within(sheet).findByRole('button', { name: 'Cómo usa «Consultar mi envío»: La usa sola' })).toBeTruthy();
        expect(within(sheet).queryByText(/ahora está apagada/)).toBeNull();
    });

    it('una prueba que falla lo dice en palabras y sigue apagada', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action({ status: 'draft', mode: 'off', tested_current: false, test_result: null })]));
        vi.spyOn(api, 'post').mockResolvedValue({ ok: false, http_status: null, ms: 8000, values: null, error: 'timeout', error_text: null, preview: null });
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Editar' }));
        const sheet = await screen.findByRole('dialog');
        const steps = within(sheet).getByRole('navigation', { name: 'Pasos de la acción' });
        // El secreto nunca se muestra: solo sus últimos 4.
        await user.click(within(steps).getByRole('button', { name: /La llamada/ }));
        expect(within(sheet).getByText('Configurado ··· 4f2a')).toBeTruthy();
        await user.click(within(steps).getByRole('button', { name: /Probar/ }));
        await user.type(within(sheet).getByLabelText('Número de guía *'), '1');
        await user.click(within(sheet).getByRole('button', { name: 'Probar ahora' }));
        const result = await within(sheet).findByRole('region', { name: 'Resultado de la prueba' });
        expect(within(result).getByText('Falló')).toBeTruthy();
        expect(within(result).getByText('Tu sistema no respondió a tiempo.')).toBeTruthy();
        // 0.81.0: la guía sale abierta y el botón marca qué revisar en el otro sistema.
        expect(sheet.querySelector('details')?.open).toBe(true);
        await user.click(within(result).getByRole('button', { name: 'Ver cómo se arregla' }));
        expect(sheet.querySelector('[data-focused]')).toBeTruthy();
        expect(within(sheet).getByRole<HTMLButtonElement>('button', { name: /^Cómo usa/ }).disabled).toBe(true);
        expect(within(sheet).getByText(/La última prueba falló/)).toBeTruthy();
    });

    it('usarla sin una prueba de como está ahora: el hub responde «untested», lo dice y abre la prueba', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action({ kind: 'write', permission: 'team', status: 'paused', mode: 'off', tested_current: false })]));
        const put = vi.spyOn(api, 'put').mockRejectedValue(new ApiError(422, 'untested', ''));
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Cómo usa «Consultar mi envío»: Apagada' }));
        await user.click(await screen.findByRole('menuitemradio', { name: /^Le pregunta a tu equipo/ }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/permissions/aga_1', { mode: 'team' }));
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByRole('button', { name: /5\s*Probar/ }).getAttribute('aria-current')).toBe('step');
        expect(useToasts.getState().toasts.map((t) => t.title)).toContain('Pruébala primero. Si sale bien, eliges cómo la usa.');
    });

    it('en la tarjeta se cambia de una vez; con las acciones apagadas, dice que hoy no la usa', async () => {
        const write = action({ kind: 'write', name: 'Crear garantía', permission: 'customer', mode: 'customer', confirm_template: 'Crear la garantía de {{guia}}' });
        vi.spyOn(api, 'get').mockResolvedValue(actions([write]));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ items: [], alone_understood: false, can_manage: true, action: { ...write, permission: 'team', mode: 'team' } });
        const user = userEvent.setup();
        render(wrap(<Part />));
        const select = await screen.findByRole('button', { name: 'Cómo usa «Crear garantía»: Le pide confirmación al cliente' });
        await user.click(select);
        expect(await screen.findAllByRole('menuitemradio')).toHaveLength(4);
        await user.click(screen.getByRole('menuitemradio', { name: /^Le pregunta a tu equipo/ }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/permissions/aga_1', { mode: 'team' }));
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toEqual(['«Crear garantía»: Le pregunta a tu equipo']));

        await user.click(screen.getByRole('switch', { name: 'Usar acciones en el chat' }));
        expect(screen.getByText('Hoy no la usa: las acciones están apagadas arriba.')).toBeTruthy();
    });

    it('cambiar el secreto lo manda solo; borrar pide confirmación', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action()]));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ action: action() });
        const del = vi.spyOn(api, 'delete').mockResolvedValue({});
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Editar' }));
        const sheet = await screen.findByRole('dialog');
        await user.click(within(within(sheet).getByRole('navigation', { name: 'Pasos de la acción' })).getByRole('button', { name: /La llamada/ }));
        await user.click(within(sheet).getByRole('button', { name: 'Cambiar' }));
        await user.type(within(sheet).getByLabelText('Token'), 'tok_nuevo');
        await user.click(within(sheet).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_1', expect.objectContaining({ auth_type: 'bearer', auth_secret: 'tok_nuevo' })));

        await user.click(within(sheet).getByRole('button', { name: 'Borrar' }));
        const confirm = await screen.findByRole('alertdialog');
        expect(within(confirm).getByText('¿Borrar «Consultar mi envío»?')).toBeTruthy();
        await user.click(within(confirm).getByRole('button', { name: 'Borrar' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_1'));
    });

    it('al cambiar la dirección a otro sitio pide la clave de ese sitio, y la de antes no se manda', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action()]));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ action: action() });
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Editar' }));
        const sheet = await screen.findByRole('dialog');
        await user.click(within(within(sheet).getByRole('navigation', { name: 'Pasos de la acción' })).getByRole('button', { name: /La llamada/ }));
        const url = within(sheet).getByLabelText(/Dirección/);
        await user.clear(url);
        await user.paste('https://otra.co/envios/1');
        expect(within(sheet).getByText('Cambiaste la dirección a otra.co: la clave guardada es del sitio de antes y no se envía a este.')).toBeTruthy();
        expect(within(sheet).queryByRole('button', { name: 'Dejar el que estaba' })).toBeNull();
        await user.click(within(sheet).getByRole('button', { name: 'Guardar' }));
        expect(within(sheet).getByText('La clave guardada es de otro sitio. Escribe la de otra.co.')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
        await user.type(within(sheet).getByLabelText('Token'), 'tok_otra');
        await user.click(within(sheet).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_1', expect.objectContaining({ auth_secret: 'tok_otra' })));
    });

    it('el historial: resultado en palabras, sin datos del cliente; el detalle solo para quien gestiona la bandeja', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.includes('/runs/aar_1')) return Promise.resolve({ run: { id: 'aar_1', status: 'succeeded', created_at: '2026-12-06T10:00:00Z', ms: 240, http_status: 200, error: null, conversation_id: 'cnv_1', is_test: false, input: { guia: '7012345678' }, output: { estado: 'En camino' } } });
            if (path.includes('/runs?cursor=c2')) return Promise.resolve({ runs: [{ id: 'aar_3', status: 'expired', created_at: '2026-12-04T10:00:00Z', ms: null, http_status: null, error: null, conversation_id: null, is_test: false }], next_cursor: null });
            if (path.includes('/runs')) {
                return Promise.resolve({
                    runs: [
                        { id: 'aar_1', status: 'succeeded', created_at: '2026-12-06T10:00:00Z', ms: 240, http_status: 200, error: null, conversation_id: 'cnv_1', is_test: false },
                        { id: 'aar_2', status: 'failed', created_at: '2026-12-05T10:00:00Z', ms: 8000, http_status: null, error: 'timeout', conversation_id: 'cnv_2', is_test: true },
                    ],
                    next_cursor: 'c2',
                });
            }
            return Promise.resolve(actions([action()]));
        });
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Historial' }));
        const sheet = await screen.findByRole('dialog');
        expect(await within(sheet).findByText('Correcta')).toBeTruthy();
        expect(within(sheet).getByText('Falló')).toBeTruthy();
        expect(within(sheet).getByText(/Tu sistema no respondió a tiempo/)).toBeTruthy();
        expect(within(sheet).getByText('Prueba')).toBeTruthy();
        expect(within(sheet).queryByText('7012345678')).toBeNull();
        await user.click(within(sheet).getByRole('button', { name: 'Ver más' }));
        expect(await within(sheet).findByText('Venció')).toBeTruthy();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/agent/actions/aga_1/runs?cursor=c2', expect.anything());

        await user.click(within(sheet).getAllByRole('button', { name: 'Detalle' })[0] as HTMLElement);
        const detail = await screen.findByRole('dialog', { name: 'Detalle de la ejecución' });
        expect(await within(detail).findByText(/7012345678/)).toBeTruthy();
        expect(within(detail).getByText(/En camino/)).toBeTruthy();
    });

    it('lo que decidió el equipo dice quién fue, y un «no» suyo no se lee como del cliente (0.90.0)', async () => {
        const run = { created_at: '2026-12-06T10:00:00Z', ms: null, http_status: null, error: null, conversation_id: null, is_test: false };
        const runs = [{ ...run, id: 'aar_1', status: 'succeeded', decided_by: 'Laura' }, { ...run, id: 'aar_2', status: 'declined', decided_by: 'Laura' }, { ...run, id: 'aar_3', status: 'declined', decided_by: null }];
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/runs') ? { runs, next_cursor: null } : actions([action()])));
        const user = userEvent.setup();
        render(wrap(<Part />));
        await user.click(await screen.findByRole('button', { name: 'Historial' }));
        const sheet = await screen.findByRole('dialog');
        expect(await within(sheet).findByText('Tu equipo dijo que no')).toBeTruthy();
        expect(within(sheet).getByText('El cliente dijo que no')).toBeTruthy();
        expect(within(sheet).getAllByText('Lo decidió Laura')).toHaveLength(2);
    });

    it('sin permiso para gestionar la bandeja, el historial no ofrece el detalle', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(
                path.includes('/runs') ? { runs: [{ id: 'aar_1', status: 'succeeded', created_at: '2026-12-06T10:00:00Z', ms: 240, http_status: 200, error: null, conversation_id: null, is_test: false }], next_cursor: null } : actions([action()]),
            ),
        );
        const user = userEvent.setup();
        render(wrap(<Part />, workspaceWith(['viewWorkspace', 'useInbox'])));
        expect(await screen.findByText(/Solo quien administra el espacio de trabajo crea o cambia acciones/)).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Nueva acción' }).disabled).toBe(true);
        await user.click(screen.getByRole('button', { name: 'Historial' }));
        const sheet = await screen.findByRole('dialog');
        expect(await within(sheet).findByText('Correcta')).toBeTruthy();
        expect(within(sheet).queryByRole('button', { name: 'Detalle' })).toBeNull();
    });
});

describe('las acciones en el resto del estudio', () => {
    it('el selector de herramientas de un procedimiento lista las acciones activas por su nombre', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            ...actions([action(), action({ id: 'aga_2', key: 'garantia', name: 'Crear garantía', status: 'draft' })]),
            procedures: [],
            suggestions: 0,
            usage: { count: 0, active: 0, max: 40, max_active: 25 },
            tools: ['get_order_status'],
            stats_days: 30,
            suggesting: false,
            suggest_result: null,
            ai_available: true,
            can_manage: true,
        });
        const user = userEvent.setup();
        render(wrap(<ProceduresPart onTest={() => undefined} />));
        await user.click(await screen.findByRole('button', { name: 'Nuevo' }));
        const sheet = await screen.findByRole('dialog');
        await waitFor(() => expect(within(sheet).getByRole('button', { name: 'Consultar mi envío' })).toBeTruthy());
        expect(within(sheet).getByRole('button', { name: 'Estado del pedido' })).toBeTruthy();
        // Las que no están activas no se ofrecen.
        expect(within(sheet).queryByRole('button', { name: 'Crear garantía' })).toBeNull();
    });

    it('«Pruébalo» dice lo que consultó, lo que pediría confirmar y si esperaría tu aprobación', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(actions([action(), action({ id: 'aga_2', key: 'garantia', name: 'Crear garantía', kind: 'write' })]));
        render(
            wrap(
                <SandboxActionNotes
                    last={{
                        tool_calls: [
                            { name: 'action_rastreo', input: { guia: '1' }, output: '{"ok":true,"values":{"estado":"En camino"}}', error: null },
                            { name: 'action_garantia', input: {}, output: '{"needs_confirmation":true,"summary":"Crear la garantía del pedido 123"}', error: null },
                        ],
                        validation: { ok: true, review: { topic: 'refund' } },
                    }}
                />,
            ),
        );
        expect(await screen.findByText('Consultó «Consultar mi envío»')).toBeTruthy();
        expect(screen.getByText('Pediría confirmar: Crear la garantía del pedido 123 (en la prueba no se ejecuta)')).toBeTruthy();
        expect(screen.getByText('Esta respuesta esperaría tu aprobación (Reembolso)')).toBeTruthy();
    });
});

describe('revisor en «Avisos y traspasos»', () => {
    function Reviewer({ initial, onChange }: { initial?: ReviewSettings; onChange: (r: ReviewSettings) => void }) {
        const [value, setValue] = useState<ReviewSettings | undefined>(initial);
        return (
            <ReviewerSection
                value={value}
                onChange={(r) => {
                    onChange(r);
                    setValue(r);
                }}
            />
        );
    }

    it('se prende, elige temas, agrega uno propio, el tiempo y qué pasa al vencer', async () => {
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(wrap(<Reviewer onChange={onChange} />));
        expect(screen.getByText('Revisión de una persona')).toBeTruthy();
        expect(screen.getByLabelText<HTMLTextAreaElement>('Mensaje para el cliente').value).toBe('Déjame revisarlo con el equipo y ya te respondo.');
        await user.click(screen.getByRole('switch', { name: 'Revisar las respuestas en temas delicados' }));
        await user.click(screen.getByRole('switch', { name: 'Salud' }));
        await user.click(screen.getByRole('button', { name: 'Agregar un tema' }));
        await user.type(screen.getByLabelText('Título'), 'Garantías');
        await user.selectOptions(screen.getByLabelText('Tiempo máximo para revisar'), '30');
        await user.click(screen.getByRole('radio', { name: 'Enviar tal cual' }));
        const last = onChange.mock.lastCall?.[0] as ReviewSettings;
        expect(last).toMatchObject({
            enabled: true,
            topics: { complaint: true, refund: true, legal: true, health: false },
            custom: [{ key: '', title: 'Garantías', description: '' }],
            timeout_minutes: 30,
            on_timeout: 'send',
            hold_message: true,
        });
    });

    it('dice lo que falta: el aviso al cliente vacío', async () => {
        const user = userEvent.setup();
        render(wrap(<Reviewer initial={{ enabled: true, topics: { complaint: true, refund: true, legal: true, health: true }, custom: [], timeout_minutes: 15, on_timeout: 'handoff', hold_message: true, hold_text: 'Ya te respondo' }} onChange={() => undefined} />));
        await user.clear(screen.getByLabelText('Mensaje para el cliente'));
        expect(screen.getByText('Falta este dato.')).toBeTruthy();
    });

    it('«Desempeño» muestra las respuestas revisadas si el hub las manda, y nada si no', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ reviews: { ok: 0, wrong: 0, needs_fix: 0, requested: 10, approved: 6, edited: 2, discarded: 1, expired: 1, median_minutes: 4 } });
        render(wrap(<ApprovalFigures days={30} />));
        expect(await screen.findByText('Respuestas que revisó tu equipo')).toBeTruthy();
        expect(screen.getByText(/^60\s?% de las revisadas$/)).toBeTruthy();
        expect(screen.getByText('4 minutos')).toBeTruthy();
        cleanup();
        vi.spyOn(api, 'get').mockResolvedValue({ reviews: { ok: 1, wrong: 0, needs_fix: 0 } });
        const { container } = render(wrap(<ApprovalFigures days={30} />));
        await waitFor(() => expect(api.get).toHaveBeenCalled());
        expect(container.textContent).toBe('');
    });
});
