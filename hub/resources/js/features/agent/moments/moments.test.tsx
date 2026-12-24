import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent, { PointerEventsCheckLevel } from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { leftText, type Moment, type MomentsResponse } from './api';
import { Moments } from './Moments';

/* Los avisos del momento en «Tu agente» (0.93.0, docs/diseno/reglas-y-ritmo.md §4): ponerlos, cuánto les queda, cambiarlos y quitarlos. */

const workspace = {
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const NOW = '2026-12-24T17:30:00Z'; // 12:30 p. m. en Bogotá
const moment = (over: Partial<Moment> = {}): Moment => ({
    id: 'amo_1', text: 'Hoy cerramos a las 3', ends_at: '2026-12-24T20:00:00Z', local: '2026-12-24T15:00', until: 'hoy a las 3:00 p. m.', by: 'Ana', created_at: NOW, incident: null, can_change: true, ...over,
});

let hub: MomentsResponse;
let fails: ApiError | null;
let sent: [string, string, unknown][];
const user = userEvent.setup({ advanceTimers: (ms) => vi.advanceTimersByTime(ms), pointerEventsCheck: PointerEventsCheckLevel.Never });
const card = () => screen.queryByRole('region', { name: 'Avisos del momento' });
const change = (method: string) => (path: string, body?: unknown) => {
    sent.push([method, path.replace('/api/w/ws_1/agent/moments', ''), body]);
    return fails ? Promise.reject(fails) : Promise.resolve(hub as never);
};

function mount(invite = true) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <MemoryRouter>
                    <TooltipProvider>
                        <Moments invite={invite} />
                    </TooltipProvider>
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, now: Date.parse(NOW) });
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    fails = null;
    sent = [];
    hub = {
        max: 5, max_days: 7, length: 280, can_add: true, agent_on: true, data: [],
        presets: [{ key: 'in_1h', at: '2026-12-24T18:30:00Z', local: '2026-12-24T13:30' }, { key: 'closing', at: '2026-12-24T23:00:00Z', local: '2026-12-24T18:00' }, { key: 'tomorrow', at: '2026-12-26T04:59:00Z', local: '2026-12-25T23:59' }],
    };
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(hub as never));
    vi.spyOn(api, 'post').mockImplementation(change('POST'));
    vi.spyOn(api, 'patch').mockImplementation(change('PATCH'));
    vi.spyOn(api, 'delete').mockImplementation(change('DELETE'));
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('los avisos puestos', () => {
    it('se ve cada uno con hasta cuándo vale, cuánto le queda y quién lo puso; al vencer sale solo', async () => {
        hub.data = [moment(), moment({ id: 'amo_2', text: 'El cupón NAVIDAD no funciona', ends_at: '2026-12-24T18:10:00Z', until: 'hoy a la 1:10 p. m.', by: null, incident: { id: 'inc_1', name: 'el cupón NAVIDAD no funciona' }, can_change: false })];
        mount(false);
        const rows = within(await screen.findByRole('region', { name: 'Avisos del momento' })).getAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('Hoy cerramos a las 3');
        expect(rows[0]).toHaveTextContent('Vale hasta hoy a las 3:00 p. m., quedan 3 horas · lo puso Ana');
        expect(rows[1]).toHaveTextContent('Vale hasta hoy a la 1:10 p. m., quedan 40 minutos · por «el cupón NAVIDAD no funciona»');
        // Quien no lo puso ni administra no lo cambia.
        expect(within(rows[1] as HTMLElement).queryByRole('button')).toBeNull();
        await act(async () => {
            await vi.advanceTimersByTimeAsync(41 * 60_000);
        });
        expect(within(card() as HTMLElement).getAllByRole('listitem')).toHaveLength(1);
    });

    it('quitar uno lo dice y se puede deshacer con la misma hora', async () => {
        hub.data = [moment()];
        mount();
        await user.click(await screen.findByRole('button', { name: 'Quitar el aviso «Hoy cerramos a las 3»' }));
        await waitFor(() => expect(sent).toEqual([['DELETE', '/amo_1', undefined]]));
        const toast = useToasts.getState().toasts[0];
        expect(toast?.title).toBe('Aviso quitado');
        toast?.action?.onClick();
        await waitFor(() => expect(sent[1]).toEqual(['POST', '', { text: 'Hoy cerramos a las 3', at: '2026-12-24T15:00' }]));
    });

    it('con cinco no se ofrece otro, y con el agente apagado lo dice', async () => {
        hub.data = [1, 2, 3, 4, 5].map((n) => moment({ id: `amo_${n}`, text: `Aviso ${n}` }));
        mount();
        expect(await screen.findByText('Van 5 avisos a la vez, el máximo. Quita uno para poner otro.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Poner otro' })).toBeNull();
        cleanup();
        hub.data = [moment()];
        hub.agent_on = false;
        mount();
        expect(await screen.findByText('El agente no está contestando: nadie está contando estos avisos.')).toBeInTheDocument();
    });

    it('sin ninguno, en «Resumen» se ofrece poner uno; en las demás secciones no aparece', async () => {
        mount(false);
        await act(async () => {
            await vi.advanceTimersByTimeAsync(50);
        });
        expect(card()).toBeNull();
        cleanup();
        mount();
        expect(await screen.findByRole('button', { name: 'Poner un aviso' })).toBeInTheDocument();
        cleanup();
        hub.can_add = false; // quien solo atiende
        mount();
        await act(async () => {
            await vi.advanceTimersByTimeAsync(50);
        });
        expect(card()).toBeNull();
    });
});

describe('poner y cambiar', () => {
    it('se escribe, se elige hasta cuándo y el agente ya lo sabe', async () => {
        mount();
        await user.click(await screen.findByRole('button', { name: 'Poner un aviso' }));
        const dialog = await screen.findByRole('dialog', { name: 'Aviso del momento' });
        const until = await within(dialog).findByRole('combobox', { name: 'Hasta cuándo vale' });
        expect(until).toHaveValue('closing');
        expect(within(until).getAllByRole('option').map((o) => o.textContent)).toEqual([expect.stringMatching(/^1 hora \(1:30/), expect.stringMatching(/^Hasta que cierren hoy \(6:00/), expect.stringMatching(/^Hasta mañana en la noche \(/), 'Otra fecha y hora']);
        expect(within(dialog).getByRole('button', { name: 'Poner el aviso' })).toBeDisabled();
        await user.type(within(dialog).getByRole('textbox', { name: 'Qué tiene que saber' }), 'Hoy cerramos a las 3');
        hub = { ...hub, data: [moment()] };
        await user.click(within(dialog).getByRole('button', { name: 'Poner el aviso' }));
        await waitFor(() => expect(sent).toEqual([['POST', '', { text: 'Hoy cerramos a las 3', until: 'closing' }]]));
        expect(useToasts.getState().toasts.map((x) => [x.title, x.description])).toEqual([['Listo, el agente ya lo sabe', 'Vale hasta hoy a las 3:00 p. m.']]);
        expect(await screen.findByRole('region', { name: 'Avisos del momento' })).toHaveTextContent('Hoy cerramos a las 3');
    });

    it('al cambiarlo viene con su texto y su hora: si la hora no se toca, no se manda', async () => {
        hub.data = [moment()];
        mount();
        await user.click(await screen.findByRole('button', { name: 'Cambiar el aviso «Hoy cerramos a las 3»' }));
        const dialog = await screen.findByRole('dialog', { name: 'Cambiar el aviso' });
        expect(await within(dialog).findByLabelText('Fecha y hora')).toHaveValue('2026-12-24T15:00');
        const box = within(dialog).getByRole('textbox', { name: 'Qué tiene que saber' });
        await user.type(box, ' en punto');
        await user.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(sent).toEqual([['PATCH', '/amo_1', { text: 'Hoy cerramos a las 3 en punto' }]]));
    });

    it('lo que no se puede lo dice en su campo', async () => {
        fails = new ApiError(422, 'validation', 'No se pudo', { until: 'Esa hora ya pasó o está muy cerca: elige una más adelante.' });
        mount();
        await user.click(await screen.findByRole('button', { name: 'Poner un aviso' }));
        const dialog = await screen.findByRole('dialog');
        await user.type(await within(dialog).findByRole('textbox', { name: 'Qué tiene que saber' }), 'Hoy no hay domicilios');
        await user.click(within(dialog).getByRole('button', { name: 'Poner el aviso' }));
        expect(await within(dialog).findByText('Esa hora ya pasó o está muy cerca: elige una más adelante.')).toBeInTheDocument();
        expect(within(dialog).getByRole('combobox', { name: 'Hasta cuándo vale' })).toHaveAttribute('aria-invalid', 'true');
    });
});

it('cuánto le queda, sin ponerse exacto', () => {
    const t = i18n.getFixedT('es-CO');
    const left = (minutes: number) => leftText(new Date(Date.parse(NOW) + minutes * 60_000).toISOString(), new Date(NOW), t);
    expect([1, 40, 60, 170, 30 * 60, 3 * 24 * 60].map(left)).toEqual(['queda 1 minuto', 'quedan 40 minutos', 'queda 1 hora', 'quedan 3 horas', 'quedan 30 horas', 'quedan 3 días']);
});
