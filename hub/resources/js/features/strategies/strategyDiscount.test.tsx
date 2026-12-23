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
import { StrategySheet } from './StrategySheet';
import type { StrategyDetail } from './types';

/*
 * El descuento de una estrategia se dice y se cambia antes de prenderla (0.84.0, revisión N6): «Recupera carritos abandonados» le daba
 * el 10 % a cada persona sin decirlo en ninguna parte.
 */

vi.mock('@/lib/api', async (original) => ({ ...(await original<object>()), api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

const workspace = { id: 'ws_1', name: 'Tienda Café', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', business_type: 'store', abilities: ['viewDashboards', 'manageMarketing'] } as unknown as Workspace;

const recommended = { percent: 10, label: 'un cupón del 10 %', expires_in_days: 2, removable: true, editable: true, to: null };

function detail(discount: number | null, over: Partial<StrategyDetail> = {}): StrategyDetail {
    const given = discount !== 0;
    return {
        key: 'abandoned_cart', goal: 'recover_sales', name: 'Recupera carritos abandonados', promise: 'Le recuerda lo que dejó en el carrito.', status: 'available', business_types: ['store'],
        abilities: ['manageMarketing'], requirements: [], problems: [], plans: [], potential: null, result: null, activated_at: null, manage_to: null,
        steps: ['Deja algo en el carrito', given ? `A las 23 horas, un cupón del ${discount ?? 10} %` : 'Al día siguiente, otro recordatorio'],
        preview: { kind: 'messages', messages: [{ channel: 'email', template: 'cart_2', subject: 'Tu carrito te espera', headline: 'Sigue donde ibas', cta: 'Ver mi carrito', coupon: given ? `${discount ?? 10}%` : null }] },
        discount: recommended, parts: [{ kind: 'flow', key: 'abandoned_cart', name: 'Automatización «Recupera carritos»', status: 'missing', primary: true }], month: {}, currency: 'COP', ...over,
    } as unknown as StrategyDetail;
}

let answer: (discount: number | null) => StrategyDetail = detail;

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    answer = detail;
    vi.mocked(api.get).mockImplementation((path: string) => {
        const found = /\/strategies\/abandoned_cart(?:\?discount=(\d+))?$/.exec(path);
        return Promise.resolve(answer(found?.[1] === undefined ? null : Number(found[1])));
    });
    vi.mocked(api.post).mockResolvedValue({ ...detail(null), status: 'active', activated: true, skipped: [] });
});

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

function show() {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>
                    <TooltipProvider>
                        <StrategySheet strategyKey="abandoned_cart" open onOpenChange={() => undefined} base="/w/ws_1" />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const POST = '/api/w/ws_1/strategies/abandoned_cart/activate';

describe('el descuento de una estrategia', () => {
    it('se ve de cuánto es, se cambia ahí mismo y con ese se prende', async () => {
        const user = userEvent.setup();
        show();
        const percent = await screen.findByLabelText('Porcentaje de descuento');
        expect(percent).toHaveValue(10);
        expect(screen.getByText('Cada persona recibe su propio código: sirve una vez y vence en 2 días.')).toBeInTheDocument();

        await user.clear(percent);
        await user.type(percent, '20');
        // Los pasos y el correo de la vista previa son los de ese descuento.
        expect(await screen.findByText('A las 23 horas, un cupón del 20 %')).toBeInTheDocument();
        expect(screen.getByText('Su cupón: 20%')).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Prender' }));
        const dialog = await screen.findByRole('dialog', { name: /¿Prender/ });
        expect(within(dialog).getByText('Cada persona recibe un cupón del 20 %, que vence en 2 días.')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: /prender/i }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(POST, { discount: 20 }));
    });

    it('se puede quitar: cambian los pasos, la vista previa y lo que se confirma', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('switch', { name: 'Dar un cupón de descuento' }));
        expect(await screen.findByText('Al día siguiente, otro recordatorio')).toBeInTheDocument();
        expect(screen.queryByText(/Su cupón/)).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        const dialog = await screen.findByRole('dialog', { name: /¿Prender/ });
        expect(within(dialog).getByText('Sin descuento: nadie recibe un cupón.')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: /prender/i }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(POST, { discount: 0 }));
    });

    it('un porcentaje que no sirve se dice y no deja prenderla', async () => {
        const user = userEvent.setup();
        show();
        const percent = await screen.findByLabelText('Porcentaje de descuento');
        await user.clear(percent);
        await user.type(percent, '150');
        expect(screen.getByRole('alert')).toHaveTextContent('Escribe un número entero entre 1 y 100.');
        expect(screen.getByRole('button', { name: 'Prender' })).toBeDisabled();
    });

    it('sin tocarlo se prende con el recomendado', async () => {
        const user = userEvent.setup();
        show();
        await screen.findByLabelText('Porcentaje de descuento');
        await user.click(screen.getByRole('button', { name: 'Prender' }));
        await user.click(within(await screen.findByRole('dialog', { name: /¿Prender/ })).getByRole('button', { name: /prender/i }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(POST, {}));
        expect(vi.mocked(api.get).mock.calls.some(([path]) => path.includes('discount='))).toBe(false);
    });

    it('ya prendida se lee y se cambia en su automatización', async () => {
        answer = () => detail(null, { status: 'active', discount: { ...recommended, percent: 25, label: 'un cupón del 25 %', editable: false, to: 'flujos/fl_1' } });
        show();
        expect(await screen.findByText('Cada persona recibe un cupón del 25 %, que vence en 2 días.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Cambiar el cupón' })).toHaveAttribute('href', '/w/ws_1/flujos/fl_1');
        expect(screen.queryByLabelText('Porcentaje de descuento')).toBeNull();
    });

    it('si falta algo por configurar en otra pantalla, dice de cuánto será y que se podrá cambiar', async () => {
        const channel = { key: 'channel', label: 'Un canal para escribir', hint: null, met: false, required: true, to: 'conexiones', action: 'Conectar WhatsApp' };
        answer = () => detail(null, { status: 'needs_setup', requirements: [channel] as never });
        show();
        expect(await screen.findByText('Cada persona recibe un cupón del 10 %, que vence en 2 días.')).toBeInTheDocument();
        expect(screen.getByText('Lo puedes cambiar o quitar antes de prenderla.')).toBeInTheDocument();
        expect(screen.queryByLabelText('Porcentaje de descuento')).toBeNull();
    });

    it('sin correo conectado dice cuántos mensajes más saldrían y lleva a conectarlo', async () => {
        const base = detail(null);
        answer = () => detail(null, { preview: { ...base.preview, email_only: 1 } as never });
        show();
        expect(await screen.findByText(/también le llega otro mensaje por ahí/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar mi correo' })).toHaveAttribute('href', '/w/ws_1/conexiones/correo');
    });

    it('la que no da ningún cupón no habla de descuentos', async () => {
        answer = () => detail(0, { discount: null });
        show();
        expect(await screen.findByText('Al día siguiente, otro recordatorio')).toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Descuento' })).toBeNull();
    });
});
