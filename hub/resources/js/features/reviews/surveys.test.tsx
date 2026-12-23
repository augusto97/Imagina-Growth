import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { askedToLeave, forgetAsked } from '@/lib/unsaved';
import { surveyMoments } from './logic';
import { ReviewsPage } from './ReviewsPage';
import type { SurveyAfter } from './types';

/*
 * Las encuestas de un negocio de servicios (0.78.0): llega a ellas desde Reseñas y salen después de una cita cumplida o
 * de ganar un lead; con «después de la entrega» avisa que no saldría.
 */

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', slug: 'sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', business_type: 'services',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

let after: SurveyAfter;
let saved: unknown[];

beforeEach(() => {
    after = 'completed';
    saved = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            if (init?.method === 'PUT') saved.push(body);
            const survey = {
                id: 'sv_1', kind: 'nps', status: 'active', question: '¿Nos recomendarías?', comment_label: '', thanks: 'Gracias', scale: { min: 0, max: 10 }, after, days: 1, channels: ['email'],
                email_template_id: null, whatsapp_template_id: null, sms_template_id: null, alert_threshold: 6, alert_emails: [],
            };
            const report = {
                kind: 'nps', days: 90, responses: 1, sent: 1, response_rate: 1, score: 100, categories: { promoter: 1 }, distribution: { '10': 1 }, trend: [{ week: '2026-12-14', responses: 1, score: 100 }],
                recent: [{ id: 'sr_1', score: 10, category: 'promoter', comment: 'Todo bien', contact_id: null, order: null, service: 'Limpieza dental', created_at: '2026-12-15T10:00:00Z' }],
            };
            const out = url.includes('/report') ? report : url.includes('/reviews/surveys/') ? survey : { settings: {}, options: { templates: { email: [], whatsapp: [], sms: [] } }, data: [] };
            return Promise.resolve(new Response(JSON.stringify(out), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show() {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/resenas?tab=nps']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <ReviewsPage />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('encuestas de un negocio de servicios', () => {
    it('avisa que después de la entrega no saldría y guarda «Después de una cita cumplida»', async () => {
        show();
        expect(screen.getByRole('tab', { name: 'NPS y CSAT' }).getAttribute('aria-selected')).toBe('true');
        const select = await screen.findByLabelText('Cuándo sale');
        expect(screen.getByText(/Tu negocio no recibe pedidos/)).toBeTruthy();
        expect(within(select).getAllByRole('option').map((o) => o.textContent)).toEqual(['Después de la entrega', 'Después de una cita cumplida', 'Después de ganar un lead']);
        await userEvent.selectOptions(select, 'appointment');
        expect(screen.queryByText(/Tu negocio no recibe pedidos/)).toBeNull();
        expect(screen.getByText(/cuando marcas la cita como cumplida/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(saved[0]).toMatchObject({ after: 'appointment' }));
        // La respuesta dice de qué servicio fue.
        expect(await screen.findByText('Limpieza dental')).toBeTruthy();
    });

    it('«Guardar» sale solo con cambios, y pasar a CSAT pregunta antes de botarlos (0.84.0)', async () => {
        show();
        const select = await screen.findByLabelText('Cuándo sale');
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        await userEvent.selectOptions(select, 'appointment');
        await userEvent.click(screen.getByRole('radio', { name: 'CSAT' }));
        expect(askedToLeave()).not.toBeNull();
        expect(screen.getByRole('radio', { name: 'NPS' }).getAttribute('aria-checked')).toBe('true');
        forgetAsked();
        await userEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect((select as HTMLSelectElement).value).toBe('completed');
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        await userEvent.click(screen.getByRole('radio', { name: 'CSAT' }));
        expect(screen.getByRole('radio', { name: 'CSAT' }).getAttribute('aria-checked')).toBe('true');
    });

    it('cada negocio ve los momentos que le aplican', () => {
        expect(surveyMoments({ store: true, services: false }, 'completed')).toEqual(['completed', 'paid']);
        expect(surveyMoments({ store: false, services: true }, 'lead_won')).toEqual(['appointment', 'lead_won']);
        expect(surveyMoments({ store: true, services: true }, 'paid')).toEqual(['completed', 'paid', 'appointment', 'lead_won']);
    });
});
