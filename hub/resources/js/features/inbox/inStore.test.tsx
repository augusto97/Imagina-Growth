import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { InStorePurchase } from './InStorePurchase';
import { inStorePoints, inStoreProblem, multiplierText } from './inStore';
import type { InStoreInfo } from './types';

/* «Sumar compra en el local» (0.56.0): la vista previa con el multiplicador del nivel, el tope y lo que se envía. */

const workspace = {
    id: 'ws_1',
    name: 'Tienda Andina',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'agent',
    abilities: ['useInbox'],
    modules: [],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Asesora', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const info: InStoreInfo = { max_amount: '500000.00', currency_name: 'Puntos Pintor', points_per: 1, amount_per: '1000.00', multiplier: 1.5 };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrap(node: React.ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('la cuenta de la compra en el local', () => {
    it('da los mismos puntos que el hub: base por multiplicador, hacia abajo', () => {
        expect(inStorePoints(info, 85000)).toBe(127);
        expect(inStorePoints({ ...info, multiplier: 1 }, 85000)).toBe(85);
        expect(inStorePoints({ ...info, multiplier: 3 }, 85000)).toBe(255);
        expect(inStorePoints(info, 999)).toBe(1);
        expect(inStorePoints({ ...info, multiplier: 1 }, 999)).toBe(0);
        expect(inStorePoints(info, null)).toBe(0);
        expect(inStorePoints({ ...info, points_per: 0 }, 85000)).toBe(0);
    });

    it('dice por qué no se puede sumar: sin valor, sobre el tope o sin puntos', () => {
        expect(inStoreProblem(info, '85.000')).toBeNull();
        expect(inStoreProblem(info, 'abc')).toBe('amount');
        expect(inStoreProblem(info, '0')).toBe('amount');
        expect(inStoreProblem(info, '500.001')).toBe('max');
        expect(inStoreProblem({ ...info, multiplier: 1 }, '500')).toBe('zero');
        expect(multiplierText(1.5, 'es-CO')).toBe('×1,5');
        expect(multiplierText(1, 'es-CO')).toBeNull();
    });
});

describe('el botón del perfil del chat', () => {
    it('muestra «Gana N puntos» con el multiplicador y suma con una clave por diálogo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ points: 127, balance: 827 });
        wrap(<InStorePurchase conversationId="cnv_1" info={info} />);
        fireEvent.click(screen.getByRole('button', { name: 'Sumar compra en el local' }));
        const amount = screen.getByLabelText('Valor de la compra');
        expect(screen.getByText(/Hasta \$\s?500\.000 por compra/)).toBeTruthy();

        fireEvent.change(amount, { target: { value: '85.000' } });
        expect(screen.getByTestId('in-store-preview').textContent).toContain('Gana 127 Puntos Pintor');
        expect(screen.getByTestId('in-store-preview').textContent).toContain('×1,5');
        fireEvent.change(screen.getByLabelText('Nota (opcional)'), { target: { value: '  Factura 1234 ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Sumar puntos' }));

        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        const [path, body] = post.mock.calls[0] as [string, { amount: string; note?: string; idempotency_key: string }];
        expect(path).toContain('/inbox/conversations/cnv_1/in-store-purchases');
        expect(body.amount).toBe('85000.00');
        expect(body.note).toBe('Factura 1234');
        expect(body.idempotency_key).toMatch(/^[A-Za-z0-9_-]{8,64}$/);
    });

    it('con 1 punto dice el nombre en singular (0.59.0)', () => {
        vi.spyOn(api, 'post').mockResolvedValue({ points: 1, balance: 701 });
        wrap(<InStorePurchase conversationId="cnv_1" info={{ ...info, multiplier: 1, currency_singular: 'Punto Pintor' }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Sumar compra en el local' }));
        fireEvent.change(screen.getByLabelText('Valor de la compra'), { target: { value: '1.000' } });
        const preview = screen.getByTestId('in-store-preview').textContent;
        expect(preview).toContain('Gana 1 Punto Pintor');
        expect(preview).not.toContain('Puntos');
        fireEvent.change(screen.getByLabelText('Valor de la compra'), { target: { value: '2.000' } });
        expect(screen.getByTestId('in-store-preview').textContent).toContain('Gana 2 Puntos Pintor');
    });

    it('no deja sumar por encima del tope', () => {
        const post = vi.spyOn(api, 'post');
        wrap(<InStorePurchase conversationId="cnv_1" info={info} />);
        fireEvent.click(screen.getByRole('button', { name: 'Sumar compra en el local' }));
        fireEvent.change(screen.getByLabelText('Valor de la compra'), { target: { value: '600000' } });
        expect(screen.getByText(/no puede pasar de/)).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Sumar puntos' }).disabled).toBe(true);
        expect(post).not.toHaveBeenCalled();
    });
});
