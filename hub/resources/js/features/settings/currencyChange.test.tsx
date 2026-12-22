import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { type CurrencyPreview, CurrencyPreviewNotice, useCurrencyPreview } from './CurrencyChange';
import { CurrencyChangeBanner } from './CurrencyChangeBanner';

/*
 * Cambiar la moneda del negocio (0.76.0): se dice qué implica antes de guardar, lo que lo impide sale con qué hacer y el
 * recálculo en curso se ve en todo el panel.
 */

function wrap(node: ReactNode, over: Partial<Workspace> = {}) {
    const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', settings: {}, abilities: ['manageWorkspace'], ...over } as unknown as Workspace;
    const tree = (w: Workspace, client: QueryClient) => (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: w, me: { workspaces: [w] } as unknown as Me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(tree(workspace, client));
    return { client, update: (more: Partial<Workspace>) => view.rerender(tree({ ...workspace, ...more }, client)) };
}

function Form() {
    const [to, setTo] = useState('COP');
    const preview = useCurrencyPreview('ws_1', 'COP', to);
    return (
        <>
            <button onClick={() => setTo('USD')}>Dólares</button>
            <CurrencyPreviewNotice preview={preview} />
            <button disabled={!preview.ready}>Guardar</button>
        </>
    );
}

const preview = (over: Partial<CurrencyPreview> = {}): CurrencyPreview => ({ from: 'COP', to: 'USD', orders: 1200, carts: 30, typed_leads: 2, blocked: [], ...over });

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.useRealTimers();
});

describe('antes de cambiar la moneda', () => {
    it('no pregunta nada si la moneda es la misma, y al elegir otra dice qué se pasa y qué no antes de dejar guardar', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(preview());
        const user = userEvent.setup();
        wrap(<Form />);
        expect(get).not.toHaveBeenCalled();
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeEnabled();

        await user.click(screen.getByRole('button', { name: 'Dólares' }));
        expect(await screen.findByText('Vas a cambiar la moneda de COP a USD')).toBeTruthy();
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/currency-change?to=USD');
        expect(screen.getByText(/tus pedidos \(1\.200\) y carritos \(30\) con la tasa del día de cada uno/)).toBeTruthy();
        expect(screen.getByText(/ni se avisa otra vez a Meta o Google/)).toBeTruthy();
        expect(screen.getByText(/2 posibles clientes tienen un valor escrito a mano/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeEnabled();
    });

    it('con algo que lo impide no deja guardar y dice qué hacer y dónde', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            preview({
                blocked: [
                    { reason: 'rates', count: 3, since: '2026-11-01', currency: 'COP' },
                    { reason: 'rates', count: 1, since: null, currency: 'PEN' },
                    { reason: 'flows', count: 1 },
                    { reason: 'points', count: 1 },
                ],
            }),
        );
        const user = userEvent.setup();
        wrap(<Form />);
        await user.click(screen.getByRole('button', { name: 'Dólares' }));
        expect(await screen.findByText('Todavía no puedes pasar a USD')).toBeTruthy();
        expect(screen.getByText(/3 ventas en COP son de antes del 1 de nov de 2026/)).toBeTruthy();
        expect(screen.getByText(/No tenemos la tasa entre PEN y USD/)).toBeTruthy();
        expect(screen.getByText(/Una automatización activa empieza por un monto en COP/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ir a Automatizaciones' }).getAttribute('href')).toBe('/w/ws_1/flujos');
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
    });

    it('si no se pudo revisar, tampoco deja guardar', async () => {
        vi.spyOn(api, 'get').mockRejectedValue(new Error('sin red'));
        const user = userEvent.setup();
        wrap(<Form />);
        await user.click(screen.getByRole('button', { name: 'Dólares' }));
        expect(await screen.findByRole('button', { name: /reintentar/i })).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
    });
});

describe('aviso mientras se pasan los montos', () => {
    it('sale solo mientras corre y al terminar vuelve a pedir las cifras', () => {
        const change = { from: 'COP', to: 'USD', started_at: '2026-12-22T10:00:00Z' };
        const view = wrap(<CurrencyChangeBanner />, { settings: { currency_change: { ...change, finished_at: null } } });
        const refresh = vi.spyOn(view.client, 'invalidateQueries');
        expect(screen.getByText('Estamos pasando tus montos de COP a USD')).toBeTruthy();
        view.update({ settings: { currency_change: { ...change, finished_at: '2026-12-22T10:05:00Z' } } });
        expect(screen.queryByText(/Estamos pasando/)).toBeNull();
        expect(refresh).toHaveBeenCalledWith({ queryKey: ['ws', 'ws_1'] });
    });

    it('no sale si nunca se cambió la moneda', () => {
        wrap(<CurrencyChangeBanner />);
        expect(screen.queryByRole('status')).toBeNull();
    });
});
