import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { StrategiesStep } from './steps/StrategiesStep';
import type { Onboarding, RecommendedStrategy } from './types';

/* El asistente prende varias estrategias de una vez: las que dan un cupón dicen de cuánto es y se puede cambiar ahí (0.84.0, revisión N6). */

vi.mock('@/lib/api', async (original) => ({ ...(await original<object>()), api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

const workspace = { id: 'ws_1', name: 'Tienda Café', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', business_type: 'store', abilities: ['viewDashboards', 'manageMarketing'] } as unknown as Workspace;

function recommended(key: string, name: string, percent: number | null, requirements: unknown[] = []): RecommendedStrategy {
    return {
        key, name, goal: 'recover_sales', status: requirements.length > 0 ? 'needs_setup' : 'available', promise: `${name}, sola.`, business_types: ['store'], abilities: ['manageMarketing'], requirements, problems: [], plans: [],
        potential: null, result: null, steps: [], preview: null,
        discount: percent === null ? null : { percent, label: `un cupón del ${percent} %`, expires_in_days: 7, removable: true, editable: true, to: null },
    } as unknown as RecommendedStrategy;
}

const state = (list: RecommendedStrategy[]) => ({ steps: [{ key: 'strategies', done: false, active: [] }], recommended: list, timeline: [] }) as unknown as Onboarding;

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    vi.mocked(api.post).mockResolvedValue({ results: [] });
});

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

function show(list: RecommendedStrategy[]) {
    render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>
                    <TooltipProvider>
                        <StrategiesStep state={state(list)} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const row = (name: string) => screen.getByText(name).closest('li') as HTMLElement;

describe('el descuento en el asistente', () => {
    it('cada una dice su cupón, se cambia ahí mismo y solo se envía lo que cambió', async () => {
        const user = userEvent.setup();
        show([recommended('abandoned_cart', 'Recupera carritos', 10), recommended('winback', 'Recupera clientes', 15), recommended('review_request', 'Pide reseñas', null)]);
        expect(within(row('Recupera carritos')).getByText('Cada persona recibe un cupón del 10 %, que vence en 7 días.')).toBeInTheDocument();
        expect(within(row('Pide reseñas')).queryByText(/cupón/)).toBeNull();

        const change = screen.getByRole('button', { name: 'Cambiar el descuento de «Recupera carritos»' });
        expect(change).toHaveAttribute('aria-expanded', 'false');
        await user.click(change);
        const percent = screen.getByLabelText('Porcentaje de descuento');
        await user.clear(percent);
        await user.type(percent, '120');
        // Mal escrito no se puede seguir: el botón de abajo espera y el campo dice qué pasa.
        expect(screen.getByRole('alert')).toHaveTextContent('Escribe un número entero entre 1 y 100.');
        expect(screen.getByRole('button', { name: /Prender/ })).toBeDisabled();
        await user.clear(percent);
        await user.type(percent, '5');
        expect(within(row('Recupera carritos')).getByText('Cada persona recibe un cupón del 5 %, que vence en 7 días.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /Prender/ }));
        await waitFor(() =>
            expect(api.post).toHaveBeenCalledWith('/api/w/ws_1/onboarding/strategies', { keys: ['abandoned_cart', 'winback', 'review_request'], discounts: { abandoned_cart: 5 } }),
        );
    });

    it('la que no se va a prender o espera algo solo lo dice', async () => {
        const user = userEvent.setup();
        const channel = { key: 'channel', label: 'Un canal', hint: null, met: false, required: true, to: 'conexiones', action: 'Conectar' };
        show([recommended('abandoned_cart', 'Recupera carritos', 10), recommended('winback', 'Recupera clientes', 15, [channel])]);
        expect(within(row('Recupera clientes')).getByText(/un cupón del 15 %/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Cambiar el descuento de «Recupera clientes»' })).toBeNull();
        await user.click(screen.getByRole('switch', { name: 'Recupera carritos' }));
        expect(screen.queryByRole('button', { name: 'Cambiar el descuento de «Recupera carritos»' })).toBeNull();
    });
});
