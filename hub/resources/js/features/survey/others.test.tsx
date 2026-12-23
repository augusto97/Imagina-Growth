import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { DashboardResponse, HdyhauData } from '@/features/analytics/api';
import { HdyhauDashboard } from '@/features/analytics/dashboards/MoreDashboards';
import { makeFormatters } from '@/features/analytics/format';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { HdyhauSurvey } from './api';
import { SurveyPage } from './SurveyPage';

/*
 * «¿Cómo nos conociste?» (0.84.0, R21): lo que la gente escribe en «Otro» se lee en la pantalla de la encuesta, y el tablero
 * dice la opción con las palabras del negocio, nunca su clave («tienda_fisica»).
 */

const survey: HdyhauSurvey = {
    id: 'sv_1',
    status: 'active',
    questions: {
        title: 'Una pregunta rápida',
        question: '¿Cómo nos conociste?',
        options: [
            { key: 'instagram', label: 'Instagram' },
            { key: 'tienda_fisica', label: 'En el local de la 23' },
        ],
        allow_other: true,
        other_label: 'Otra forma',
        thanks: '¡Gracias!',
        retired: [{ key: 'volante', label: 'Un volante en la calle' }],
    },
    responses: {
        total: 20,
        by_answer: { tienda_fisica: 9, otro: 8, volante: 3 },
        others: [
            { text: 'Una valla en la autopista', count: 3, last_at: '2026-12-20T15:00:00Z' },
            ...['Me lo dijo Ana', 'La feria', 'Un pendón', 'La emisora', 'El periódico'].map((text) => ({ text, count: 1, last_at: '2026-12-10T15:00:00Z' })),
        ],
    },
};

const workspace = {
    id: 'ws_1', name: 'Tienda', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', business_type: 'store', abilities: ['viewDashboards', 'manageMarketing'],
} as unknown as Workspace;

let server: HdyhauSurvey;

beforeEach(() => {
    server = survey;
    vi.stubGlobal('fetch', vi.fn((input: RequestInfo | URL) => {
        const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
        return Promise.resolve(new Response(JSON.stringify(url.includes('/surveys/hdyhau') ? server : { data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    }));
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(node: React.ReactNode) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('lo que escriben en «Otro»', () => {
    it('se lee en la pantalla de la encuesta, lo más repetido primero, con las demás detrás de un botón', async () => {
        show(<SurveyPage />);
        const block = await screen.findByRole('region', { name: 'Lo que escriben en «Otra forma»' });
        expect(within(block).getAllByRole('listitem').map((li) => li.textContent)).toEqual([
            expect.stringMatching(/Una valla en la autopista.*3 personas/),
            expect.stringContaining('Me lo dijo Ana'),
            expect.stringContaining('La feria'),
            expect.stringContaining('Un pendón'),
            expect.stringContaining('La emisora'),
        ]);
        await userEvent.click(within(block).getByRole('button', { name: 'Ver las 6' }));
        expect(within(block).getByText(/El periódico/)).toBeInTheDocument();
        // Una opción que ya no está se sigue leyendo con su texto.
        expect(screen.getByText('Un volante en la calle')).toBeInTheDocument();
        expect(screen.queryByText('volante')).not.toBeInTheDocument();
    });

    it('sin respuestas libres no sale', async () => {
        server = { ...survey, responses: { ...survey.responses, others: [] } };
        show(<SurveyPage />);
        await screen.findByText('Un volante en la calle');
        expect(screen.queryByRole('region', { name: /Lo que escriben en/ })).not.toBeInTheDocument();
    });
});

describe('el tablero «¿Cómo nos conociste?»', () => {
    it('nombra cada respuesta con las palabras del negocio y lleva a lo que escribieron en «Otro»', async () => {
        const data: HdyhauData = {
            responses: 20,
            response_rate: 0.4,
            answers: [
                { answer: 'tienda_fisica', responses: 12, share: 0.6, revenue: 900000 },
                { answer: 'otro', responses: 8, share: 0.4, revenue: 100000 },
            ],
            matrix: [
                { answer: 'tienda_fisica', channel: 'direct', responses: 12 },
                { answer: 'otro', channel: 'direct', responses: 8 },
            ],
        };
        const response = { dashboard: 'hdyhau', period: { from: '2026-12-01', to: '2026-12-22', timezone: 'America/Bogota', granularity: 'day', compare: null }, filters: {}, currency: 'COP', data } as unknown as DashboardResponse<HdyhauData>;
        show(<HdyhauDashboard response={response} data={data} fmt={makeFormatters('es-CO', 'COP')} base="/w/ws_1" catalog={undefined} />);
        await waitFor(() => expect(screen.getAllByText(/En el local de la 23/).length).toBeGreaterThan(1));
        expect(screen.queryByText(/tienda_fisica/)).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Lee lo que escribieron en «Otra forma»' })).toHaveAttribute('href', '/w/ws_1/encuesta');
    });
});

describe('guardar la encuesta', () => {
    it('sin cambios no hay nada que guardar; con cambios sale la barra, y descartar devuelve lo guardado', async () => {
        const user = userEvent.setup();
        show(<SurveyPage />);
        const title = await screen.findByLabelText('Título');
        expect(screen.queryByRole('button', { name: /Guardar/ })).toBeNull();
        await user.type(title, ' hoy');
        const bar = screen.getByRole('region', { name: 'Cambios sin guardar' });
        expect(within(bar).getByRole('button', { name: 'Guardar cambios' })).toBeEnabled();
        await user.click(within(bar).getByRole('button', { name: 'Descartar' }));
        expect(title).toHaveValue('Una pregunta rápida');
        expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull();
    });
});
