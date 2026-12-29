import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { PlusTaxCheck } from '@/components/PlusTaxCheck';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { plusTax } from '@/lib/plusTax';
import { PlusTaxCard, type PlusTaxSettings } from './PlusTaxCard';
import { settingsSections } from './logic';

/* «Precios con IVA» (0.98.0): qué precios se leen con «+ IVA». Es solo lo que se lee: aquí ningún valor cambia. */

const settings = (over: Partial<PlusTaxSettings> = {}): PlusTaxSettings => ({
    products: { mode: 'none', total: 12, marked: 0, categories: [], items: [] },
    services: [
        { id: 'svc_1', name: 'Asesoría', price: '80000.00', plus_tax: false },
        { id: 'svc_2', name: 'Diagnóstico', price: '50000.00', plus_tax: true },
    ],
    packages: [{ id: 'pack_1', name: '5 asesorías', price: '350000.00', plus_tax: false }],
    currency: 'COP',
    ...over,
});

function wrap(ui: React.ReactNode) {
    const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageWorkspace'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me }}>{ui}</WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

function show(data: PlusTaxSettings) {
    vi.spyOn(api, 'get').mockImplementation((url) => Promise.resolve(url.includes('/options') ? { data: [{ id: 'cat_1', name: 'Ropa' }, { id: 'cat_2', name: 'Libros' }] } : data));
    wrap(<PlusTaxCard />);
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«+ IVA» al final de un precio', () => {
    it('solo si está marcado y hay un precio', () => {
        expect(plusTax('$ 80.000', true, '80000')).toBe('$ 80.000 + IVA');
        expect(plusTax('$ 80.000', false, '80000')).toBe('$ 80.000');
        expect(plusTax('$ 80.000', undefined, '80000')).toBe('$ 80.000');
        expect(plusTax('$ 0', true, '0')).toBe('$ 0');
        expect(plusTax('Sin precio', true, null)).toBe('Sin precio');
    });

    it('la casilla sale si hay precio y muestra cómo lo van a ver', () => {
        const change = vi.fn();
        wrap(<PlusTaxCheck price="80000" checked onChange={change} />);
        expect(screen.getByText(/80\.000 \+ IVA/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('checkbox', { name: 'Lleva IVA' }));
        expect(change).toHaveBeenCalledWith(false);
        cleanup();
        wrap(<PlusTaxCheck price="" checked onChange={change} />);
        expect(screen.queryByRole('checkbox')).toBeNull();
    });
});

describe('la tarjeta «Precios con IVA»', () => {
    it('está en Tu negocio solo para quien lo administra', () => {
        expect(settingsSections({ seeBrand: false, close: false, prices: true })).toEqual(['tipo', 'datos', 'horario', 'iva', 'marca']);
        expect(settingsSections({ seeBrand: false, close: false })).not.toContain('iva');
    });

    it('marca un servicio, muestra su precio con «+ IVA» y guarda la lista completa', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue(settings());
        show(settings());
        const services = await screen.findByRole('group', { name: 'Servicios de la agenda' });
        const save = screen.getByRole('button', { name: 'Guardar' });
        expect(save).toBeDisabled();
        expect(within(services).getByText(/50\.000 \+ IVA/)).toBeInTheDocument();
        fireEvent.click(within(services).getByRole('checkbox', { name: /Asesoría/ }));
        expect(within(services).getByText(/80\.000 \+ IVA/)).toBeInTheDocument();
        fireEvent.click(save);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/plus-tax', { products: { mode: 'none', categories: [], items: [] }, services: ['svc_1', 'svc_2'], packages: [] }));
    });

    it('los productos: todos, ninguno o unas categorías; sin elegir nada no deja guardar', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue(settings());
        show(settings());
        fireEvent.click(await screen.findByRole('radio', { name: 'Solo algunos' }));
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
        fireEvent.focus(screen.getByLabelText('Categorías'));
        fireEvent.click(await screen.findByRole('option', { name: 'Ropa' }));
        expect(screen.getByRole('button', { name: 'Quitar Ropa' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put.mock.calls[0]?.[1]).toMatchObject({ products: { mode: 'some', categories: ['cat_1'], items: [] } }));
    });

    it('sin productos, servicios ni paquetes no inventa listas', async () => {
        show(settings({ products: { mode: 'none', total: 0, marked: 0, categories: [], items: [] }, services: [], packages: [] }));
        expect(await screen.findByText('Productos')).toBeInTheDocument();
        expect(screen.queryByRole('radio', { name: 'Solo algunos' })).toBeNull();
        expect(screen.queryByRole('group', { name: 'Servicios de la agenda' })).toBeNull();
    });
});
