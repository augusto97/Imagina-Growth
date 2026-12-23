import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { PHONE_QUERY } from '@/hooks/useMedia';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { HdyhauSurvey } from './api';
import { SurveyPage } from './SurveyPage';

/* El editor de «¿Cómo nos conociste?» (0.84.0): en el celular la opción se lee entera. */

const survey: HdyhauSurvey = {
    id: 'sv_1',
    status: 'active',
    questions: {
        title: 'Una pregunta rápida',
        question: '¿Cómo nos conociste?',
        options: [
            { key: 'instagram', label: 'Instagram' },
            { key: 'google', label: 'Buscando en Google' },
            { key: 'amigo', label: 'Me lo recomendó alguien' },
        ],
        allow_other: false,
        other_label: 'Otro',
        thanks: '¡Gracias!',
        retired: [],
    },
    responses: { total: 0, by_answer: {}, others: [] },
};
const workspace = {
    id: 'ws_1', name: 'Tienda', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', business_type: 'store', abilities: ['viewDashboards', 'manageMarketing'],
} as unknown as Workspace;

function show(phone: boolean) {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: phone && query === PHONE_QUERY, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.stubGlobal('fetch', vi.fn((input: RequestInfo | URL) => {
        const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
        return Promise.resolve(new Response(JSON.stringify(url.includes('/surveys/hdyhau') ? survey : { data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    }));
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>
                        <SurveyPage />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const options = () => screen.getAllByLabelText(/^Opción \d+$/).map((field) => (field as HTMLInputElement).value);

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('el editor de «¿Cómo nos conociste?»', () => {
    it('en el celular, mover y quitar van en un menú por opción', async () => {
        const user = userEvent.setup();
        show(true);
        await user.click(await screen.findByRole('button', { name: 'Mover o quitar «Buscando en Google»' }));
        expect(screen.queryByRole('button', { name: 'Subir «Buscando en Google»' })).toBeNull();
        await user.click(screen.getByRole('menuitem', { name: 'Subir' }));
        expect(options()).toEqual(['Buscando en Google', 'Instagram', 'Me lo recomendó alguien']);
    });
});
