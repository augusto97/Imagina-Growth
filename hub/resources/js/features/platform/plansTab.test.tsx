import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import { api } from '@/lib/api';
import type { PlatformPlan } from './api';
import { PlansTab } from './PlansTab';

const phone = vi.hoisted(() => ({ on: false }));
vi.mock('@/hooks/useMedia', async (original) => ({ ...(await original<object>()), useMedia: () => phone.on }));

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    phone.on = false;
});

const plan = (over: Partial<PlatformPlan>): PlatformPlan =>
    ({ id: 'pro', name: 'Pro', metric: 'contacts', included: 20000, price_cop: '990000', price_usd: '240', modules: ['inbox', 'agent', 'leads', 'agenda', 'quotes'], accounts: 2, archived: false, public: true, ...over }) as PlatformPlan;

function show(plans: PlatformPlan[]) {
    vi.spyOn(api, 'get').mockResolvedValue({ plans, modules: ['inbox', 'agent'] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <PlansTab />
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

/* Plataforma → Planes: quince módulos en una celda volvían la tabla un párrafo, y en el celular no se podía leer (0.84.0). */
describe('los planes de la plataforma', () => {
    it('dice cuántos módulos trae, y el «?» los nombra', async () => {
        show([plan({}), plan({ id: 'corto', name: 'Corto', modules: [] })]);
        const row = (await screen.findByRole('button', { name: 'Pro' })).closest('tr') as HTMLElement;
        expect(within(row).getByText('5 módulos')).toBeInTheDocument();
        expect(within(row).getByRole('button', { name: 'Módulos de Pro' })).toHaveAccessibleDescription(/,/);
        expect(screen.queryByText('0 módulos')).not.toBeInTheDocument();
    });

    it('editar está a la vista y archivar, en «Más»', async () => {
        show([plan({})]);
        expect(await screen.findByRole('button', { name: 'Editar Pro' })).toBeInTheDocument();
        expect(screen.queryByText('Archivar')).not.toBeInTheDocument();
        const put = vi.spyOn(api, 'post').mockResolvedValue({});
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de Pro' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Archivar' }));
        expect(put).toHaveBeenCalled();
    });

    it('en el celular van en una lista, sin una tabla que haya que arrastrar', async () => {
        phone.on = true;
        show([plan({}), plan({ id: 'viejo', name: 'Viejo', archived: true })]);
        const list = await screen.findByRole('list', { name: 'Planes' });
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        expect(within(list).getAllByRole('listitem')).toHaveLength(1);
        expect(within(list).getByText('5 módulos')).toBeInTheDocument();
        await userEvent.click(within(list).getByRole('button', { name: 'Más opciones de Pro' }));
        expect(await screen.findByRole('menuitem', { name: 'Editar' })).toBeInTheDocument();
    });

    it('un plan con IVA lo dice en su precio, y se marca al editarlo', async () => {
        show([plan({ plus_tax: true, limits: { users: 3 } }), plan({ id: 'diagnostico', name: 'Sin plan', price_cop: null, price_usd: '0', public: false, no_plan: true, plus_tax: false })]);
        expect(await screen.findByText(/990\.000 \+ IVA/)).toBeInTheDocument();
        expect(screen.getAllByText('Cuentas sin plan')[0]).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Editar Pro' }));
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        const mark = await screen.findByRole('checkbox', { name: /Lleva IVA/ });
        expect(mark).toBeChecked();
        await userEvent.click(mark);
        await userEvent.click(screen.getByRole('button', { name: 'Guardar plan' }));
        expect(patch.mock.calls[0]?.[1]).toMatchObject({ plus_tax: false });
    });
});
