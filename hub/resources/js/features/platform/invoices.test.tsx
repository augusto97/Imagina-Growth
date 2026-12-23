import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { useToasts } from '@/stores/toast';
import { InvoiceList } from './InvoiceList';
import { type PlatformInvoice, today } from './invoices';

/* Facturas de la plataforma (0.81.0, modulos.md M21): buscar, enviar diciendo a cuántos llegó y confirmar lo que toca dinero. */

function row(over: Partial<PlatformInvoice> = {}): PlatformInvoice {
    return {
        id: 'inv_1', number: 'IGR-2027-0001', period: '2027-01', months: 1, lines: [], total: '149000.00', currency: 'COP', status: 'overdue', payment_url: null, source: 'manual',
        due_at: '2027-01-10T12:00:00Z', paid_at: null, sent_at: '2027-01-02T12:00:00Z', has_pdf: true, notes: null, account_id: 'acc_1', account: 'Café La Montaña',
        paid_method: null, settled_by: null, can_undo: false, ...over,
    };
}

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: [] } as unknown as Workspace;

function wrap(node: React.ReactNode) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>{node}</WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

function show(rows: PlatformInvoice[], page: { total?: number; has_more?: boolean } = {}, account?: string) {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: rows, total: rows.length, has_more: false, ...page });
    wrap(<InvoiceList account={account} />);
    return get;
}

const toasts = () => useToasts.getState().toasts.map((t) => t.title);

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('la lista de facturas', () => {
    it('en el celular cada factura es una fila con lo que se decide a la vista', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('767'), media: query, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
        show([row()]);
        const item = await screen.findByRole('listitem');
        expect(screen.queryByRole('table')).toBeNull();
        for (const said of ['IGR-2027-0001', 'Café La Montaña · enero de 2027', formatMoney('149000.00', 'COP'), 'Vencida']) expect(within(item).getByText(said)).toBeTruthy();
        expect(within(item).getByRole('button', { name: 'Marcar pagada: IGR-2027-0001' })).toBeTruthy();
        vi.unstubAllGlobals();
    });

    it('sin coincidencias ofrece quitar los filtros', async () => {
        const get = show([]);
        await screen.findByText('Todavía no hay facturas');
        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar por número o cliente' }), { target: { value: 'zzz' } });
        fireEvent.click(await screen.findByRole('button', { name: 'Quitar filtros' }));
        await waitFor(() => expect(screen.getByRole<HTMLInputElement>('searchbox').value).toBe(''));
        expect(get).toHaveBeenCalledWith('/api/platform/invoices?q=zzz', expect.anything());
    });

    it('busca por número o cliente, filtra por estado y trae el resto con «Ver más»', async () => {
        const get = show([row()], { total: 31, has_more: true });
        expect(await screen.findByText('IGR-2027-0001')).toBeTruthy();
        expect(get).toHaveBeenLastCalledWith('/api/platform/invoices', expect.anything());
        fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
        await waitFor(() => expect(get).toHaveBeenLastCalledWith('/api/platform/invoices?page=2', expect.anything()));
        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar por número o cliente' }), { target: { value: 'café' } });
        fireEvent.change(screen.getByRole('combobox', { name: 'Estado' }), { target: { value: 'overdue' } });
        await waitFor(() => expect(get).toHaveBeenLastCalledWith('/api/platform/invoices?q=caf%C3%A9&status=overdue', expect.anything()));
    });

    it('en la ficha del cliente salen solo las suyas, sin buscador ni la columna del cliente', async () => {
        const get = show([row()], {}, 'acc_1');
        expect(await screen.findByText('IGR-2027-0001')).toBeTruthy();
        expect(get).toHaveBeenLastCalledWith('/api/platform/invoices?account=acc_1', expect.anything());
        expect(screen.queryByRole('searchbox')).toBeNull();
        expect(screen.queryByText('Café La Montaña')).toBeNull();
    });

    it('dice a cuántos correos salió y, con ninguno, que no se pudo enviar', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValueOnce({ sent_to: 2 }).mockResolvedValueOnce({ sent_to: 0 });
        show([row({ status: 'draft' }), row({ id: 'inv_2', number: 'IGR-2027-0002' })]);
        // Un borrador se envía desde la fila; una que ya salió se reenvía desde «Más».
        await user.click(await screen.findByRole('button', { name: 'Enviar: IGR-2027-0001' }));
        await waitFor(() => expect(toasts()).toContain('Salió a 2 correos'));
        await user.click(screen.getByRole('button', { name: 'Más acciones de IGR-2027-0002' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Reenviar' }));
        await waitFor(() => expect(toasts()).toContain('No se pudo enviar'));
        expect(post).toHaveBeenNthCalledWith(1, '/api/platform/invoices/inv_1/send', {});
        expect(post).toHaveBeenNthCalledWith(2, '/api/platform/invoices/inv_2/send', {});
        await user.click(screen.getByRole('button', { name: 'Más acciones de IGR-2027-0001' }));
        expect(await screen.findByRole('menuitem', { name: 'Marcar pagada' })).toBeTruthy();
    });

    it('marcar pagada pide confirmar con número, cliente, valor, fecha y medio', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        show([row()]);
        fireEvent.click(await screen.findByRole('button', { name: 'Marcar pagada: IGR-2027-0001' }));
        expect(post).not.toHaveBeenCalled();
        const dialog = await screen.findByRole('alertdialog', { name: '¿Marcar pagada la IGR-2027-0001?' });
        expect(within(dialog).getByText('Café La Montaña')).toBeTruthy();
        expect(within(dialog).getByText(formatMoney('149000.00', 'COP'))).toBeTruthy();
        expect(within(dialog).getByLabelText<HTMLInputElement>('Fecha del pago').value).toBe(today());
        fireEvent.change(within(dialog).getByLabelText('Fecha del pago'), { target: { value: '2027-01-08' } });
        fireEvent.change(within(dialog).getByLabelText('Medio de pago'), { target: { value: 'cash' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Marcar pagada' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/invoices/inv_1/paid', { paid_at: '2027-01-08', method: 'cash' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    });

    it('anular también se confirma, y «Deshacer» solo sale en las que se pueden deshacer', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        show([
            row(),
            row({ id: 'inv_2', number: 'IGR-2027-0002', status: 'paid', paid_at: '2027-01-08T12:00:00Z', paid_method: 'cash', settled_by: 'Ana', can_undo: true }),
            row({ id: 'inv_3', number: 'IGR-2027-0003', status: 'paid', paid_at: '2027-01-08T12:00:00Z' }),
        ]);
        expect(await screen.findByText(/Efectivo · Ana/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Deshacer: IGR-2027-0003' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Más acciones de IGR-2027-0001' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anular' }));
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Anular' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/invoices/inv_1/void', {}));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        await user.click(screen.getByRole('button', { name: 'Deshacer: IGR-2027-0002' }));
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Deshacer' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/invoices/inv_2/undo', {}));
    });
});
