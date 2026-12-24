import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { CampaignHoldNotice } from '../CampaignHold';
import type { CampaignDetail, CampaignProgress } from '../types';
import { basisText, forecastNotes, hoursProblem, paceHeadline, type Pace, type PaceBasis, type PaceForecast, type PaceStatus, type PaceView, resumeFor, samePace, sizeIndex, SIZES, startNote } from './pace';
import { PaceCard } from './PaceCard';
import { PaceField } from './PaceField';

/*
 * Al ritmo del equipo (0.93.0): lo que se lee antes de mandarla, lo que se puede mover y en qué va en su página. La cuenta la hace el
 * servidor; aquí se comprueba que se diga igual en todas partes.
 */

const pace: Pace = { size: 50, every: 10, hours: 'legal', pause_at: 30, resume_at: 20 };
const forecast: PaceForecast = {
    people: 1200,
    estimated: false,
    fits_with: null,
    per_day: null,
    starts_at: '2026-11-24T14:00:00+00:00',
    ends_at: '2026-11-25T16:00:00+00:00',
    batches: 24,
    days: [
        { date: '2026-11-24', people: 700 },
        { date: '2026-11-25', people: 500 },
    ],
    left_out: 0,
    because: ['legal'],
    waits_for: null,
    closed_days: [],
    too_long: false,
};
const basis: PaceBasis = { campaigns: 3, sent: 900, replied: 90, reply_rate: 0.1, per_hour: 12, hours: 40, to_people: null, chats_per_hour: 6 };
const now = new Date('2026-11-24T14:00:00Z');
const t = i18n.t.bind(i18n);

const workspace = { id: 'ws_1', name: 'Tienda', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', country: 'CO', abilities: ['viewWorkspace', 'manageMarketing'] as Ability[] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;

function page(node: React.ReactNode, abilities: Ability[] = workspace.abilities) {
    const ws = { ...workspace, abilities };
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                <MemoryRouter>{node}</MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeAll(async () => {
    await loadTexts(['campaigns', 'campaigns-pace']);
});
beforeEach(() => {
    vi.useFakeTimers({ now, toFake: ['Date'] });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('cuándo termina, en palabras', () => {
    const say = (p: Partial<Pace>, f: Partial<PaceForecast> = {}) => paceHeadline(t, { ...pace, ...p }, { ...forecast, ...f }, 'es-CO', 'America/Bogota', now).replace(/\s/g, ' ');

    it('dice cuántas, cada cuánto, en qué horario y cuándo termina', () => {
        expect(say({ hours: { from: '08:00', to: '18:00' } })).toBe('50 personas cada 10 minutos, de 8:00 a 18:00: terminas mañana a las 11:00 a. m.');
        expect(say({ every: 60 })).toContain('50 personas cada hora: terminas mañana');
        expect(say({ hours: 'team', every: 1440 })).toContain('cada día, en el horario de tu equipo');
        expect(say({}, { batches: 1, ends_at: '2026-11-24T14:00:00+00:00' })).toBe('Alcanza con una sola tanda: sale hoy a las 9:00 a. m.');
        expect(say({ every: 1440 }, { too_long: true, ends_at: null })).toBe('50 personas cada día: tarda más de cuatro meses');
    });

    it('explica lo que ya cuenta: el cupo del número, los festivos y cuántas salen por día', () => {
        const notes = forecastNotes(t, { ...forecast, because: ['legal', 'limit'], per_day: 225, closed_days: [{ date: '2026-12-08', holiday: 'Inmaculada Concepción' }] }, 'es-CO');
        expect(notes).toEqual([
            'Ya cuenta la hora en que la ley deja escribir en el país de cada persona y que tu número puede escribirle a 225 personas por día.',
            'El martes, 8 de diciembre no sale nadie: es festivo (Inmaculada Concepción).',
            'Por día: 700 el martes y 500 el miércoles.',
        ]);
        expect(forecastNotes(t, { ...forecast, because: [], days: [{ date: '2026-11-24', people: 1200 }] }, 'es-CO')).toEqual([]);
    });

    it('si no empieza ya, dice cuándo; y si ya va saliendo, cuándo sale la siguiente', () => {
        const late = { ...forecast, starts_at: '2026-11-25T13:00:00+00:00' };
        expect(startNote(t, late, 'es-CO', 'America/Bogota', false, now).join('').replace(/\s/g, ' ')).toBe('Empieza mañana a las 8:00 a. m.');
        expect(startNote(t, late, 'es-CO', 'America/Bogota', true, now).join('').replace(/\s/g, ' ')).toBe('La siguiente tanda sale mañana a las 8:00 a. m.');
        expect(startNote(t, forecast, 'es-CO', 'America/Bogota', false, now)).toEqual([]);
    });

    it('lo propuesto dice de qué cifras sale, y sin historia también', () => {
        expect(basisText(t, basis, 'es-CO')).toContain('te respondieron 10, y tu equipo atiende unos 12 chats en una hora buena. Así te llegan cerca de 6 chats nuevos por hora.');
        expect(basisText(t, { ...basis, to_people: 0.3 }, 'es-CO')).toContain('a tu equipo le tocan 30');
        expect(basisText(t, { ...basis, per_hour: null }, 'es-CO')).toContain('Todavía no sabemos cuántos chats atiende tu equipo');
        expect(basisText(t, { ...basis, reply_rate: null, per_hour: null }, 'es-CO')).toContain('Todavía no tienes campañas de WhatsApp');
    });

    it('las cuentas pequeñas son las del servidor', () => {
        expect([resumeFor(30), resumeFor(10), resumeFor(1)]).toEqual([20, 6, 0]);
        expect(SIZES[sizeIndex(80)]).toBe(75);
        expect(samePace(pace, { ...pace })).toBe(true);
        expect(samePace(pace, { ...pace, hours: { from: '08:00', to: '18:00' } })).toBe(false);
        expect(samePace(null, undefined)).toBe(true);
        expect(hoursProblem({ from: '18:00', to: '08:00' })).toBe(true);
    });
});

/** El control con su estado, como lo usa el paso «¿Cuándo?». */
function Control({ start = pace, over = {}, channel = 'whatsapp' as const }: { start?: Pace; over?: Partial<PaceForecast>; channel?: 'whatsapp' | 'email' }) {
    const [value, setValue] = useState(start);
    return (
        <>
            <PaceField
                value={value}
                onChange={setValue}
                forecast={{ ...forecast, ...over }}
                counting={false}
                proposal={{ pace, basis }}
                chats={4}
                teamHours="lunes a viernes de 8:00 a 18:00"
                channel={channel}
                locale="es-CO"
                timezone="America/Bogota"
            />
            <output data-testid="value">{JSON.stringify(value)}</output>
        </>
    );
}
const value = () => JSON.parse(screen.getByTestId('value').textContent ?? '{}') as Pace;

describe('el control del ritmo', () => {
    it('se mueve con uno solo y se puede volver a lo propuesto', () => {
        page(<Control />);
        const size = screen.getByRole('slider', { name: 'Personas por tanda' });
        expect(size).toHaveAttribute('aria-valuetext', '50 personas por tanda');
        expect(screen.queryByRole('button', { name: 'Volver a lo que te proponemos' })).toBeNull();
        fireEvent.change(size, { target: { value: String(sizeIndex(200)) } });
        fireEvent.change(screen.getByLabelText('Cada cuánto'), { target: { value: '30' } });
        expect(value()).toMatchObject({ size: 200, every: 30 });
        fireEvent.click(screen.getByRole('button', { name: 'Volver a lo que te proponemos' }));
        expect(value()).toEqual(pace);
    });

    it('la espera por los chats se escribe en la frase, siempre con distancia entre los dos números, o se apaga', () => {
        page(<Control />);
        expect(screen.getByText('Ahora mismo esperan 4 chats.')).toBeTruthy();
        const stop = screen.getByLabelText('Con más de cuántos chats sin responder se detiene');
        fireEvent.change(stop, { target: { value: '' } });
        expect(value().pause_at).toBe(30); // a medio escribir no cambia nada
        fireEvent.change(stop, { target: { value: '45' } });
        expect(value()).toMatchObject({ pause_at: 45, resume_at: 30 });
        fireEvent.change(screen.getByLabelText('Con cuántos sigue'), { target: { value: '60' } });
        expect(value().resume_at).toBe(30);
        fireEvent.click(screen.getByRole('switch', { name: 'Detenerse si se llenan los chats' }));
        expect(value()).toMatchObject({ pause_at: null, resume_at: null });
        expect(screen.queryByLabelText('Con cuántos sigue')).toBeNull();
    });

    it('si no alcanzan todas dice cuántas, y con un toque usa las que sí', () => {
        page(<Control over={{ left_out: 100, fits_with: 75 }} />);
        expect(screen.getByText('A 100 personas no les alcanza a salir antes de la hora límite.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Usar 75 por tanda' }));
        expect(value().size).toBe(75);
        cleanup();
        page(<Control over={{ left_out: 100, fits_with: null }} />);
        expect(screen.getByText(/dale más tiempo o amplía el horario/)).toBeTruthy();
    });

    it('una franja al revés se dice y no se cuenta', () => {
        page(<Control />);
        fireEvent.click(screen.getByRole('radio', { name: 'Una franja' }));
        expect(value().hours).toEqual({ from: '09:00', to: '18:00' });
        fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '07:00' } });
        expect(screen.getByRole('alert').textContent).toContain('La hora de cierre va después de la de inicio.');
        expect(screen.queryByText(/terminas/)).toBeNull();
        fireEvent.click(screen.getByRole('radio', { name: 'El de tu equipo' }));
        expect(screen.getByText('Tu equipo atiende: lunes a viernes de 8:00 a 18:00')).toBeTruthy();
    });
});

const status: PaceStatus = {
    state: 'chats',
    next_at: null,
    chats: 34,
    waiting: { since: '2026-11-24T13:50:00+00:00', chats: 34 },
    ignoring: false,
    batch: { n: 5, sent: 50, at: '2026-11-24T13:40:00+00:00' },
    pauses: { count: 2, last: null },
    left_out: 0,
    forecast,
};
const campaign = { id: 'cmp_1', channel: 'whatsapp', status: 'sending', pace, hold: null } as unknown as CampaignDetail;
const progress: CampaignProgress = { sent: 250, total: 1200, waiting: 0, reason: 'chats', next_at: null };

function card(over: Partial<PaceStatus> = {}, c: Partial<CampaignDetail> = {}, p: CampaignProgress | null = progress, abilities?: Ability[]) {
    const view: PaceView = { pace, status: { ...status, ...over }, proposal: { pace, basis, forecast }, chats: 34, team_hours: null };
    let now = view;
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(now));
    const post = vi.spyOn(api, 'post').mockImplementation((path: string) => {
        if (path.endsWith('/preview')) return Promise.resolve({ forecast });
        now = { ...view, status: { ...status, state: 'sending', ignoring: true, waiting: null } };
        return Promise.resolve({ campaign, status: now.status });
    });
    const patch = vi.spyOn(api, 'patch').mockResolvedValue({ campaign, status: null });
    return { post, patch, ...page(<PaceCard campaign={{ ...campaign, ...c }} progress={p} />, abilities) };
}

describe('la página de la campaña', () => {
    it('dice que espera por los chats, cuándo sigue y deja seguir ya', async () => {
        const { post } = card();
        expect(await screen.findByRole('heading', { name: 'En pausa: 34 chats esperan respuesta' })).toBeTruthy();
        expect(screen.getByText(/Sigue sola cuando queden 20/)).toBeTruthy();
        expect(screen.getByText(/Si sigue ahora, termina mañana a las 11:00/)).toBeTruthy();
        expect(screen.getByText('Van 250 de 1.200')).toBeTruthy();
        expect(screen.getByText('Se detuvo 2 veces por los chats.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver los chats' })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=por-atender');
        fireEvent.click(screen.getByRole('button', { name: 'Seguir ya' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/pace/chats', { ignore: true }));
        expect(await screen.findByRole('button', { name: 'Volver a cuidar los chats' })).toBeTruthy();
    });

    it('entre tandas dice cuándo sale la siguiente y cuándo termina', async () => {
        card({ state: 'between', next_at: '2026-11-24T14:10:00+00:00', waiting: null, chats: 3 });
        expect(await screen.findByRole('heading', { name: 'Van 250 de 1.200' })).toBeTruthy();
        expect(screen.getByText(/La siguiente tanda sale hoy a las 9:10/)).toBeTruthy();
        expect(screen.getByText('Tanda 5: van 50 de 50')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Seguir ya' })).toBeNull();
    });

    it('si solo faltan los del mensaje sin cupón, dice que esperan a Meta y no a los chats', async () => {
        card({ state: 'plain', forecast: { ...forecast, people: 0, ends_at: null } }, {}, { ...progress, reason: 'plain' });
        expect(await screen.findByText('A quienes faltan les toca el mensaje sin cupón: sale cuando Meta lo deje enviar.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Seguir ya' })).toBeNull();
        expect(screen.queryByText(/termina/)).toBeNull();
    });

    it('detenida por otra cosa, dice también lo de los chats', async () => {
        card({ state: 'paused' }, { status: 'paused', hold: { reason: 'channel_problem', message: '', at: '', auto: true, ready: false } });
        expect(await screen.findByText('Además, 34 chats esperan respuesta: aunque la reanudes, espera a que queden 20.')).toBeTruthy();
    });

    it('aprobada de noche dice cuándo empieza', async () => {
        card({ state: 'legal', next_at: '2026-11-25T12:00:00+00:00', waiting: null, batch: null, pauses: { count: 0, last: null } }, {}, { ...progress, sent: 0, reason: 'outside_hours' });
        expect(await screen.findByRole('heading', { name: /Empieza a salir mañana a las 7:00/ })).toBeTruthy();
    });

    it('al terminar dice a cuántas no les alcanzó el tiempo, y si no quedó nadie no dice nada', async () => {
        card({ state: 'done', left_out: 100 }, { status: 'sent' }, null);
        expect(await screen.findByText('Se acabó el tiempo: a 100 personas no les alcanzó a salir.')).toBeTruthy();
        cleanup();
        const { container } = card({ state: 'done', left_out: 0 }, { status: 'sent' }, null);
        await waitFor(() => expect(container.querySelector('.igr\\:animate-pulse')).toBeNull());
        expect(container.textContent).toBe('');
    });

    it('el ritmo se cambia ahí mismo, y quitarlo pregunta antes', async () => {
        const { patch } = card();
        fireEvent.click(await screen.findByRole('button', { name: 'Cambiar el ritmo' }));
        fireEvent.change(screen.getByRole('slider', { name: 'Personas por tanda' }), { target: { value: String(sizeIndex(100)) } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar el ritmo' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/pace', { pace: { ...pace, size: 100 } }));
        fireEvent.click(await screen.findByRole('button', { name: 'Cambiar el ritmo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Enviar todo lo que falta ya' }));
        expect(await screen.findByText(/a las 950 personas que faltan/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Enviar todo lo que falta ya' }));
        await waitFor(() => expect(patch).toHaveBeenLastCalledWith('/api/w/ws_1/campaigns/cmp_1/pace', { pace: null }));
    });

    it('quien solo mira no ve los botones', async () => {
        card({}, {}, progress, ['viewWorkspace'] as Ability[]);
        expect(await screen.findByRole('heading', { name: /34 chats esperan/ })).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('si la primera tanda salió mal, el aviso pide decidir', () => {
        page(
            <CampaignHoldNotice
                campaign={{ ...campaign, status: 'paused', hold: { reason: 'first_batch', message: 'De las primeras 30 personas, a 9 no les llegó.', at: '', auto: false, ready: false } } as CampaignDetail}
                workspaceId="ws_1"
            />,
        );
        expect(screen.getByText('Se detuvo para que la revises')).toBeTruthy();
        expect(screen.getByText(/a 9 no les llegó\. A quienes faltan no les ha llegado\. Si todo está bien, reanúdala/)).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull();
    });
});
