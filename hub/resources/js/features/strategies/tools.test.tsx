import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability } from '@/api/types';
import type { NavContext } from '@/components/layout/nav';
import { strategiesByTool, ToolsCatalog, toolState } from './ToolsCatalog';
import type { StrategySummary } from './types';

afterEach(cleanup);

const abilities: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing'];
const strategy = (key: string, name: string, tools: string[]) => ({ key, name, tools }) as unknown as StrategySummary;

describe('pestaña «Herramientas» del catálogo (enfoque v3 §2.1)', () => {
    it('dice qué estrategias usan cada herramienta y por qué sale en el menú', () => {
        const used = strategiesByTool([strategy('abandoned_cart', 'Recupera carritos', ['flows']), strategy('reviews', 'Pide reseñas', ['flows', 'reviews'])]);
        expect(used.get('flows')?.map((s) => s.name)).toEqual(['Recupera carritos', 'Pide reseñas']);
        expect(used.get('reviews')?.map((s) => s.key)).toEqual(['reviews']);
        expect(used.get('loyalty')).toBeUndefined();

        // Solo cuentan las que le sirven a este negocio, salvo que ya estén prendidas (E21).
        const fit = strategiesByTool([
            { ...strategy('abandoned_cart', 'Recupera carritos', ['flows']), relevant: false, status: 'available' },
            { ...strategy('cart_on', 'Prendida de antes', ['flows']), relevant: false, status: 'active' },
            { ...strategy('lead_followup', 'Seguimiento de leads', ['flows']), relevant: true, status: 'available' },
        ]);
        expect(fit.get('flows')?.map((s) => s.key)).toEqual(['cart_on', 'lead_followup']);

        const ctx = { inUse: ['flows'], pins: ['reviews'] };
        expect(toolState({ key: 'flows', group: 'messages' }, ctx)).toBe('in_use');
        expect(toolState({ key: 'reviews', group: 'loyalty' }, ctx)).toBe('pinned');
        expect(toolState({ key: 'loyalty', group: 'loyalty' }, ctx)).toBe('unused');
    });

    it('muestra todas las que aplican al negocio, filtra por grupo y fija en el menú', async () => {
        const user = userEvent.setup();
        const onGroup = vi.fn();
        const ctx: NavContext = { abilities, businessType: 'services', inUse: ['flows'], pins: [] };
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({ pins: ['reviews'] }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter>
                    <ToolsCatalog ctx={ctx} base="/w/ws_1" ws="ws_1" strategies={[strategy('reviews', 'Pide reseñas', ['reviews'])]} group={null} onGroup={onGroup} />
                </MemoryRouter>
            </QueryClientProvider>,
        );
        // Un negocio de servicios no ve lo exclusivo de tiendas (puntos, referidos, recomendaciones).
        expect(screen.queryByRole('heading', { name: 'Puntos y recompensas' })).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Cotizador' })).toBeInTheDocument();
        const reviews = screen.getByRole('heading', { name: 'Reseñas' }).closest('li');
        if (!reviews) {
            throw new Error('reseñas');
        }
        expect(within(reviews).getByRole('link', { name: 'Pide reseñas' })).toHaveAttribute('href', '/w/ws_1/estrategias/reviews');
        expect(within(screen.getByRole('heading', { name: 'Automatizaciones' }).closest('li') as HTMLElement).getByText('En uso')).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: /^Captar contactos/ }));
        expect(onGroup).toHaveBeenCalledWith('capture');

        await user.click(within(reviews).getByRole('button', { name: 'Fijar en el menú: Reseñas' }));
        const call = fetchSpy.mock.calls.find(([url]) => typeof url === 'string' && url.includes('/api/w/ws_1/nav-pins'));
        expect(call?.[1]?.method).toBe('PUT');
        const body = call?.[1]?.body;
        expect(typeof body === 'string' ? JSON.parse(body) : null).toEqual({ pins: ['reviews'] });
        fetchSpy.mockRestore();
    });
});
