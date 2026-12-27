import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { PHONE_QUERY } from '@/hooks/useMedia';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventLine } from './lib';
import { MetricsTab } from './MetricsTab';
import { NO_CLOSED_CHATS } from './outcomes/outcomes.fixtures';
import { ServiceLevelCard } from './ServiceLevel';
import { connectedWords, ratingAverage, serviceBody, serviceChanged, serviceDraft, withValue } from './serviceLevel';
import { statusHub } from './status.fixtures';
import type { ChatEvent, InboxMetrics, InboxSettings, ServiceLevelData } from './types';

/* Atención medible (0.47.0): el recuadro de Ajustes, las líneas del chat y las cifras nuevas de Métricas. */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andinas',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'owner',
    abilities: ['useInbox', 'manageInbox'],
    modules: [],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const DEFAULT_TEXT = '¿Sigues ahí? Si necesitas algo más, escríbenos por aquí y te ayudamos.';

const service: ServiceLevelData = {
    response: { enabled: false, minutes: 15, hours_only: true, reassign: false, away: false },
    rating: { enabled: false },
    idle: { enabled: false, remind: true, remind_hours: 4, close_hours: 12, text: null },
    default_idle_text: DEFAULT_TEXT,
    limits: { minutes: [1, 1440], remind_hours: [1, 23], close_hours: [1, 168], text: 300 },
};

const settings = { auto_assign: true, rules: [], accounts: [], push_public_key: null, service } as unknown as InboxSettings;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrap(node: React.ReactNode, ws = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('la lógica de la atención', () => {
    it('el recordatorio de fábrica se ve en el borrador pero no se guarda', () => {
        const draft = serviceDraft(service);
        expect(draft.idle.text).toBe(DEFAULT_TEXT);
        expect(serviceBody(draft, DEFAULT_TEXT).idle.text).toBeNull();
        expect(serviceBody({ ...draft, idle: { ...draft.idle, text: '  ' } }, DEFAULT_TEXT).idle.text).toBeNull();
        expect(serviceBody({ ...draft, idle: { ...draft.idle, text: ' ¿Todo bien? ' } }, DEFAULT_TEXT).idle.text).toBe('¿Todo bien?');
        expect(serviceChanged(draft, service)).toBe(false);
        expect(serviceChanged({ ...draft, rating: { enabled: true } }, service)).toBe(true);
    });

    it('los desplegables conservan un valor que no está en la lista', () => {
        expect(withValue([5, 15, 30], 15)).toEqual([5, 15, 30]);
        expect(withValue([5, 15, 30], 20)).toEqual([5, 15, 20, 30]);
    });

    it('las horas conectadas y el promedio en palabras', () => {
        expect(connectedWords(0)).toBe('—');
        expect(connectedWords(45 * 60)).toBe('45 min');
        expect(connectedWords(3 * 3600)).toBe('3 h');
        expect(connectedWords(3 * 3600 + 20 * 60)).toBe('3 h 20 min');
        expect(ratingAverage({ count: 0, avg: null, good_pct: null }, 'es-CO')).toBe('—');
        expect(ratingAverage({ count: 4, avg: 4.5, good_pct: 0.75 }, 'es-CO')).toBe('4,5');
        expect(ratingAverage({ count: 2, avg: 5, good_pct: 1 }, 'es-CO')).toBe('5,0');
    });
});

describe('las líneas del chat', () => {
    const event = (over: Partial<ChatEvent>): ChatEvent => ({ id: 1, kind: 'response_late', at: '2026-12-14T15:00:00Z', actor: { kind: 'system', name: null }, data: {}, ...over });

    it('pasó el tiempo máximo, con y sin la persona que lo tenía', () => {
        expect(eventLine(event({ data: { minutes: 15 } }))).toEqual({ key: 'inbox.timeline.responseLate', values: { time: '15 min' } });
        expect(eventLine(event({ data: { minutes: 240 } }))).toEqual({ key: 'inbox.timeline.responseLate', values: { time: '4 h' } });
        expect(eventLine(event({ data: { minutes: 15, user: 'Laura' } }))).toEqual({ key: 'inbox.timeline.responseLateFor', values: { time: '15 min', name: 'Laura' } });
        expect(eventLine(event({ data: {} }))).toBeNull();
    });

    it('la encuesta, la calificación con quién atendió y el cierre por inactividad', () => {
        expect(eventLine(event({ kind: 'rating_asked' }))).toEqual({ key: 'inbox.timeline.ratingAsked', values: {} });
        expect(eventLine(event({ kind: 'visitor_rating', actor: { kind: 'contact', name: null }, data: { score: 5, user: 'Laura' } }))).toEqual({
            key: 'inbox.timeline.visitorRatingFor',
            values: { score: '5', face: '😍', name: 'Laura' },
        });
        expect(eventLine(event({ kind: 'visitor_rating', actor: { kind: 'contact', name: null }, data: { score: 1 } }))).toEqual({ key: 'inbox.timeline.visitorRating', values: { score: '1', face: '😞' } });
        expect(eventLine(event({ kind: 'status', data: { to: 'closed', reason: 'idle' } }))).toEqual({ key: 'inbox.timeline.closedIdle', values: {} });
        expect(eventLine(event({ kind: 'status', actor: { kind: 'user', name: 'Ana' }, data: { to: 'closed' } }))).toEqual({ key: 'inbox.timeline.closed', values: { name: 'Ana' } });
        expect(i18n.t('inbox.timeline.closedIdle')).toBe('Se cerró por inactividad: el cliente no respondió');
        // 0.88.0: «Repartir» en «Ahora».
        const shared = eventLine(event({ kind: 'assigned', actor: { kind: 'system', name: null }, data: { user: 'Mateo', via: 'shared' } }));
        expect(i18n.t(shared?.key ?? '', shared?.values ?? {})).toBe('Pasó a Mateo al repartir los chats');
    });
});

describe('el recuadro «Tiempo de respuesta, encuesta y cierre»', () => {
    it('quien recibe correos les pone su propio tiempo; quien no, no lo ve (0.96.0)', async () => {
        const mail = { ...service, response: { ...service.response, enabled: true, mail_minutes: 240 } };
        vi.spyOn(api, 'get').mockResolvedValue({ ...settings, service: mail });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ service: mail });
        const receives = { ...workspace, connections: { channels: ['mailbox'] } } as unknown as Workspace;
        const page = wrap(<ServiceLevelCard />, receives);
        const wait = await screen.findByLabelText<HTMLSelectElement>('Un correo no debe esperar más de');
        expect(wait.selectedOptions[0]?.text).toBe('4 horas');
        fireEvent.change(wait, { target: { value: '480' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar la atención' }));
        await waitFor(() => expect(put.mock.calls[0]?.[1]).toMatchObject({ response: { minutes: 15, mail_minutes: 480 } }));
        page.unmount();
        wrap(<ServiceLevelCard />);
        await screen.findByLabelText('Un cliente no debe esperar más de');
        expect(screen.queryByLabelText('Un correo no debe esperar más de')).toBeNull();
    });

    it('prende el tiempo máximo, la encuesta y el cierre, y guarda sin el texto de fábrica', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(settings);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ service });
        wrap(<ServiceLevelCard />);
        fireEvent.click(await screen.findByRole('switch', { name: /Tiempo máximo para responder/ }));
        // «Guardar» sale al cambiar algo y «Descartar» lo deja como estaba (0.84.0).
        expect(screen.getByText('Cambios sin guardar')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(screen.queryByRole('button', { name: 'Guardar la atención' })).toBeNull();
        expect(screen.queryByLabelText('Un cliente no debe esperar más de')).toBeNull();

        fireEvent.click(screen.getByRole('switch', { name: /Tiempo máximo para responder/ }));
        fireEvent.change(screen.getByLabelText('Un cliente no debe esperar más de'), { target: { value: '30' } });
        fireEvent.click(screen.getByRole('switch', { name: /Pasar el chat a otra persona disponible/ }));
        fireEvent.click(screen.getByRole('switch', { name: /¿Cómo te atendimos\?/ }));
        fireEvent.click(screen.getByRole('switch', { name: /Cerrar los chats que se quedan quietos/ }));
        expect(screen.getByLabelText<HTMLTextAreaElement>('Texto del recordatorio').value).toBe(DEFAULT_TEXT);
        fireEvent.change(screen.getByLabelText('Cerrar si no responde en'), { target: { value: '24' } });

        fireEvent.click(screen.getByRole('button', { name: 'Guardar la atención' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/service');
        expect(put.mock.calls[0]?.[1]).toEqual({
            response: { enabled: true, minutes: 30, hours_only: true, reassign: true, away: false },
            rating: { enabled: true },
            idle: { enabled: true, remind: true, remind_hours: 4, close_hours: 24, text: null },
        });
    });

    it('«Ausente» viene apagado y solo se ofrece si atienden dos o más (0.88.0)', async () => {
        const hub = statusHub();
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve((path.endsWith('/inbox/status') ? { data: hub.show() } : settings) as never));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ service });
        wrap(<ServiceLevelCard />);
        fireEvent.click(await screen.findByRole('switch', { name: /Tiempo máximo para responder/ }));
        const away = await screen.findByRole('switch', { name: /Poner «Ausente» a quien deja de responder/ });
        expect(away).not.toBeChecked();
        fireEvent.click(away);
        fireEvent.click(screen.getByRole('button', { name: 'Guardar la atención' }));
        await waitFor(() => expect(put.mock.calls[0]?.[1]).toMatchObject({ response: { enabled: true, away: true } }));
        cleanup();
        localStorage.clear();
        hub.team = false;
        wrap(<ServiceLevelCard />);
        fireEvent.click(await screen.findByRole('switch', { name: /Tiempo máximo para responder/ }));
        await waitFor(() => expect(vi.mocked(api.get).mock.calls.filter(([path]) => path.endsWith('/inbox/status'))).toHaveLength(2));
        expect(screen.queryByRole('switch', { name: /Ausente/ })).toBeNull();
    });

    it('sin recordatorio, el cierre cuenta desde nuestro último mensaje y no pide el texto', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ ...settings, service: { ...service, idle: { ...service.idle, enabled: true, remind: false } } });
        wrap(<ServiceLevelCard />);
        expect(await screen.findByLabelText('Cerrar a las')).toBeTruthy();
        expect(screen.queryByLabelText('Texto del recordatorio')).toBeNull();
        expect(screen.queryByLabelText('Recordatorio a las')).toBeNull();
    });
});

describe('Métricas con la atención', () => {
    const metrics: InboxMetrics = {
        days: 30,
        calls: null,
        opened: 12,
        resolved: 9,
        first_response: { count: 9, avg: 300, median: 240 },
        resolution: { count: 9, avg: 3600, median: 3000 },
        sales: { orders: 0, revenue: '0.00', ai: { orders: 0, revenue: '0.00' } },
        ai: { turns: 0, replied: 0, handoffs: 0, handoff_rate: null, messages: 0, first_response: { count: 6, avg: 20, median: 12 } },
        agents: [
            {
                id: 'usr_1',
                name: 'Laura',
                conversations: 5,
                messages: 20,
                resolved: 4,
                first_response: { count: 4, avg: 200, median: 180 },
                orders: 0,
                revenue: '0.00',
                connected_seconds: 3 * 3600 + 20 * 60,
                rating: { count: 3, avg: 4.3, good_pct: 0.6667 },
                late: 2,
            },
        ],
        rating: { count: 4, avg: 4.5, good_pct: 0.75, ai: { count: 1, avg: 5, good_pct: 1 } },
        service: { enabled: true, minutes: 15, late: 3 },
    };

    it('muestra la calificación, la de la IA, las respuestas tarde y las columnas por persona', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/inbox/outcomes/stats') ? NO_CLOSED_CHATS : url.includes('/inbox/metrics') ? metrics : {}));
        wrap(<MetricsTab onShow={() => undefined} />);
        expect(await screen.findByText('Lo que dicen tus clientes')).toBeTruthy();
        expect(screen.getByText('4,5')).toBeTruthy();
        expect(screen.getByText('4 respuestas · 75% contentos')).toBeTruthy();
        expect(screen.getByText('5,0')).toBeTruthy();
        expect(screen.getByText('Esperas de más de 15 min')).toBeTruthy();
        expect(screen.getByText('3 h 20 min')).toBeTruthy();
        expect(screen.getByText('4,3')).toBeTruthy();
        expect(screen.getByRole('columnheader', { name: 'Tarde' })).toBeTruthy();
    });

    it('separa lo que tarda el equipo de lo que tarda la IA y explica desde cuándo cuenta cada uno (0.76.0)', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/inbox/outcomes/stats') ? NO_CLOSED_CHATS : url.includes('/inbox/metrics') ? metrics : {}));
        wrap(<MetricsTab onShow={() => undefined} />);
        expect(await screen.findByText('Primera respuesta del equipo')).toBeTruthy();
        expect(screen.getByText('4 min')).toBeTruthy();
        expect(screen.getByText('Primera respuesta de la IA')).toBeTruthy();
        expect(screen.getByText('12 s')).toBeTruthy();
        expect(screen.getByRole('columnheader', { name: /Primera respuesta/ })).toBeTruthy();
    });

    it('sin calificaciones ni tiempo máximo dice cómo empezar, no tres tarjetas vacías (0.84.0)', async () => {
        const nobody = { count: 0, avg: null, good_pct: null };
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.includes('/inbox/outcomes/stats') ? NO_CLOSED_CHATS : url.includes('/inbox/metrics') ? { ...metrics, rating: { ...nobody, ai: nobody }, service: { enabled: false, minutes: 15, late: 0 } } : {}),
        );
        wrap(<MetricsTab onShow={() => undefined} />);
        expect(await screen.findByText(/Todavía nadie ha calificado la atención/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ir a los ajustes' }).getAttribute('href')).toContain('tab=ajustes');
        expect(screen.queryByText('Sin calificaciones todavía')).toBeNull();
    });

    it('en el celular, por persona va en filas y no en una tabla que se desliza (0.84.0)', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query === PHONE_QUERY, addEventListener: () => undefined, removeEventListener: () => undefined }));
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/inbox/outcomes/stats') ? NO_CLOSED_CHATS : url.includes('/inbox/metrics') ? metrics : {}));
        wrap(<MetricsTab onShow={() => undefined} />);
        expect(await screen.findByText(/5 chats · 20 mensajes · responde en 3 min · nota 4,3 · 3 h 20 min en línea/)).toBeTruthy();
        expect(screen.getByText(/2 tarde/)).toBeTruthy();
        expect(screen.queryByRole('table')).toBeNull();
        vi.unstubAllGlobals();
    });

    it('sin tiempo máximo lo dice y no muestra la columna', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.includes('/inbox/outcomes/stats') ? NO_CLOSED_CHATS : url.includes('/inbox/metrics') ? { ...metrics, service: { enabled: false, minutes: 15, late: 0 } } : {}),
        );
        wrap(<MetricsTab onShow={() => undefined} />);
        expect(await screen.findByText('Pon un tiempo máximo en Ajustes')).toBeTruthy();
        expect(screen.queryByRole('columnheader', { name: 'Tarde' })).toBeNull();
    });
});
