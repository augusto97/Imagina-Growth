import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { LeadCard } from './LeadCard';
import { TasksCard } from './TasksCard';
import { nextStepOverdue, shortDay, tomorrowIn } from './logic';
import type { LeadRow } from './types';

const workspace = { id: 'ws_1', name: 'Pinturas Andina', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['useLeads'] } as unknown as Workspace;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const lead: LeadRow = {
    id: 'ld_1', stage: 'new', pipeline_id: null, contact: { id: 'ct_1', name: 'Ana', city: null }, service: null, value: null, currency: 'COP', owner: null, score: 40, temperature: 'warm',
    // Anotado para el 23 de diciembre: 9 a. m. en Bogotá.
    origin: 'form', channel: null, channel_label: null, next_step: 'Llamar', next_step_at: '2026-12-23T14:00:00+00:00', stage_changed_at: null, first_response_at: '2026-12-20T14:00:00Z',
    last_activity_at: null, won_at: null, lost_at: null, lost_reason: null, created_at: null,
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('el próximo paso y las tareas en la zona del negocio (0.78.0)', () => {
    it('vence cuando termina su día, no la noche anterior', () => {
        const at = lead.next_step_at;
        const bogota = 'America/Bogota';
        expect(nextStepOverdue(null, Date.now(), bogota)).toBe(false);
        expect(nextStepOverdue(at, Date.parse('2026-12-23T02:00:00Z'), bogota)).toBe(false); // 22, 9 p. m.
        expect(nextStepOverdue(at, Date.parse('2026-12-24T03:00:00Z'), bogota)).toBe(false); // 23, 10 p. m.
        expect(nextStepOverdue(at, Date.parse('2026-12-24T06:00:00Z'), bogota)).toBe(true); // 24, 1 a. m.
        expect(tomorrowIn(bogota, new Date('2026-12-23T01:00:00Z'))).toBe('2026-12-23'); // 22, 8 p. m.
    });

    it('en la tarjeta sale en corto, con el año solo si es otro (0.92.0)', () => {
        const now = Date.parse('2026-12-24T15:00:00Z');
        const bogota = 'America/Bogota';
        expect(shortDay('2026-12-26T02:00:00Z', 'es-CO', bogota, now)).toBe('25 de dic');
        expect(shortDay('2027-01-05T14:00:00Z', 'es-CO', bogota, now)).toMatch(/^5 de ene.* 2027$/);
    });

    it('la tarjeta dice el día que se anotó', () => {
        render(wrap(<LeadCard lead={lead} onOpen={() => undefined} now={Date.parse('2026-12-23T02:00:00Z')} />));
        expect(screen.getByTestId('lead-next').textContent).toMatch(/Llamar.* · 23 (de )?dic/);
        expect(screen.getByTestId('lead-next').className).not.toContain('destructive');
    });

    it('la tarjeta dice también la tarea o la llamada que sigue, lo que toque antes (0.92.0)', () => {
        const now = Date.parse('2026-12-24T15:00:00Z');
        const show = (more: Partial<LeadRow>) => {
            cleanup();
            render(wrap(<LeadCard lead={{ ...lead, next_step: null, next_step_at: null, ...more }} onOpen={() => undefined} now={now} />));
            return screen.getByTestId('lead-next').textContent.replace(/\u00a0|\u202f/g, ' ');
        };
        const call = { title: 'Volver a llamar', due_at: '2026-12-26T17:30:00Z' };
        expect(show({ task: call })).toBe('Sigue: Volver a llamar · 26 de dic');
        // Si no cabe, se corta el texto y no el día.
        expect(screen.getByText(/26 de dic/).className).toContain('shrink-0');
        expect(screen.getByText('Sigue: Volver a llamar').className).toContain('truncate');
        // La de hoy, con su hora.
        expect(show({ task: { ...call, due_at: '2026-12-24T19:30:00Z' } })).toBe('Sigue: Volver a llamar · 2:30 p. m.');
        expect(show({ task: call, next_step: 'Mandar las fotos', next_step_at: '2026-12-25T14:00:00Z' })).toBe('Sigue: Mandar las fotos · 25 de dic');
        expect(show({ task: call, next_step: 'Mandar las fotos', next_step_at: null })).toBe('Sigue: Volver a llamar · 26 de dic');
        expect(show({ task: { title: 'Revisar', due_at: null }, next_step: 'Mandar las fotos', next_step_at: null })).toBe('Sigue: Mandar las fotos');
        show({ task: { ...call, due_at: '2026-12-22T17:30:00Z' } });
        expect(screen.getByTestId('lead-next').className).toContain('destructive');
    });

    it('una tarea creada de noche propone mañana, a las 9 a. m. del negocio', async () => {
        vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-23T01:00:00Z') }); // 22, 8 p. m. en Bogotá
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        const user = userEvent.setup();
        render(wrap(<TasksCard leadId="ld_1" tasks={[]} />));
        expect(screen.getByLabelText<HTMLInputElement>(i18n.t('leads.tasks.due')).value).toBe('2026-12-23');
        await user.type(screen.getByLabelText(i18n.t('leads.tasks.new')), 'Llamar');
        await user.click(screen.getByRole('button', { name: i18n.t('leads.tasks.add') }));
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[1]).toMatchObject({ due_at: '2026-12-23T14:00:00Z' });
    });
});
