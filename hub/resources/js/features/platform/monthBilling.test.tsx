import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { useToasts } from '@/stores/toast';
import { InvoiceRunNotice, MonthBillingDialog } from './MonthBilling';
import { type InvoiceRun, type MonthBillingPreview, RUN_KEY, billingPeriods, runIsSlow, runPoll, skippedReasons } from './monthBilling';

/*
 * Facturar el mes en lote desde la consola de la plataforma (0.34.0, revisión de módulos A14, modulos.md M21). Los correos salen por la
 * cola y aquí se ve en qué van (0.84.0, P18).
 */

function preview(over: Partial<MonthBillingPreview> = {}): MonthBillingPreview {
    return {
        period: '2027-01',
        accounts: [
            { id: 'acc_1', name: 'Café La Montaña', plan: 'Plan Conversaciones', quantity: 2, currency: 'COP', total: '478000.00' },
            { id: 'acc_2', name: 'Dental Sonrisa', plan: 'Plan Tienda · Inicio', quantity: 1, currency: 'USD', total: '49.00' },
        ],
        totals: [
            { currency: 'COP', amount: '478000.00' },
            { currency: 'USD', amount: '49.00' },
        ],
        skipped: { invoiced: 1, trial: 2, suspended: 0, without_plan: 0, free: 0, annual: 0, subscription: 0 },
        ...over,
    };
}

function show(data: MonthBillingPreview, onClose = vi.fn()) {
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MonthBillingDialog onClose={onClose} now={new Date(2027, 0, 12)} />
        </QueryClientProvider>,
    );
    return onClose;
}

const toasts = () => useToasts.getState().toasts;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('lógica del lote', () => {
    it('ofrece el mes actual y los dos anteriores, aun al cambiar de año', () => {
        expect(billingPeriods(new Date(2027, 0, 12))).toEqual(['2027-01', '2026-12', '2026-11']);
        expect(billingPeriods(new Date(2027, 5, 30), 2)).toEqual(['2027-06', '2027-05']);
    });

    it('solo dice los motivos con cuentas, en orden', () => {
        expect(skippedReasons({ trial: 2, invoiced: 1, free: 0 })).toEqual([
            { reason: 'invoiced', count: 1 },
            { reason: 'trial', count: 2 },
        ]);
        expect(skippedReasons({})).toEqual([]);
        expect(skippedReasons({ annual: 1 })).toEqual([{ reason: 'annual', count: 1 }]);
    });
});

describe('MonthBillingDialog', () => {
    it('muestra a quién se factura, el total por moneda y a quién no', async () => {
        show(preview());

        expect(await screen.findByText('Café La Montaña')).toBeTruthy();
        expect(screen.getByText('Plan Conversaciones · 2 negocios')).toBeTruthy();
        expect(screen.getByText(`2 facturas por ${formatMoney('478000.00', 'COP')} + ${formatMoney('49.00', 'USD')}`)).toBeTruthy();
        expect(screen.getByText('1 cliente ya tiene su factura de ese mes')).toBeTruthy();
        expect(screen.getByText('2 clientes están en prueba')).toBeTruthy();
        expect(screen.queryByText(/está suspendido|están suspendidos/)).toBeNull();
        expect(api.get).toHaveBeenCalledWith('/api/platform/invoices/batch?period=2027-01', expect.anything());
    });

    it('crea las facturas del mes elegido y dice que los correos van saliendo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ period: '2027-01', created: 2, numbers: ['IGR-2027-0001', 'IGR-2027-0002'], sending: 2, failed: [], skipped: {} });
        const onClose = show(preview());

        await screen.findByText('Café La Montaña');
        fireEvent.click(screen.getByRole('checkbox'));
        fireEvent.click(screen.getByRole('button', { name: 'Crear y enviar 2 facturas' }));

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/invoices/batch', { period: '2027-01', send: true }));
        await waitFor(() => expect(onClose).toHaveBeenCalled());
        expect(toasts().map((x) => x.title)).toEqual(['Se crearon 2 facturas y van saliendo por correo']);
    });

    it('si no se pudo crear la de un cliente, dice de quién', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ period: '2027-01', created: 1, numbers: ['IGR-2027-0001'], sending: 0, failed: ['Dental Sonrisa'], skipped: {} });
        show(preview());
        await screen.findByText('Café La Montaña');
        fireEvent.click(screen.getByRole('button', { name: 'Crear 2 facturas en borrador' }));

        await waitFor(() => expect(toasts().map((x) => x.title)).toEqual(['Falta 1 factura por crear']));
        expect(toasts()[0]?.description).toBe('No se pudo con Dental Sonrisa. Factura el mes otra vez: solo se crean las que faltan.');
    });

    it('sin nada nuevo no deja confirmar', async () => {
        show(preview({ accounts: [], totals: [], skipped: { invoiced: 3, trial: 0, suspended: 0, without_plan: 0, free: 0, annual: 0, subscription: 0 } }));

        expect(await screen.findByText('No hay nada nuevo para facturar en ese mes.')).toBeTruthy();
        expect(screen.getByText('3 clientes ya tienen su factura de ese mes')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /^Crear/ })).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
    });
});

describe('el envío del mes', () => {
    const run = (over: Partial<InvoiceRun> = {}): InvoiceRun => ({ total: 3, sent: 1, sending: 2, since: '2027-01-12T15:00:00Z', failed: [], ...over });

    function watch(first: InvoiceRun | null) {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ run: first });
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const refreshed = vi.spyOn(client, 'invalidateQueries');
        render(
            <MemoryRouter>
                <QueryClientProvider client={client}>
                    <InvoiceRunNotice />
                </QueryClientProvider>
            </MemoryRouter>,
        );
        return { get, refreshed, now: (r: InvoiceRun | null) => act(() => void client.setQueryData(RUN_KEY, { run: r })) };
    }

    it('pregunta seguido mientras sale y para cuando termina', () => {
        const at = new Date('2027-01-12T15:00:30Z');
        expect(runPoll(run(), at)).toBe(2000);
        expect(runPoll(run(), new Date('2027-01-12T15:06:00Z'))).toBe(15000);
        expect(runPoll(run({ sending: 0, sent: 3 }), at)).toBe(false);
        expect(runPoll(null, at)).toBe(false);
        expect(runIsSlow(run(), new Date('2027-01-12T15:09:00Z'))).toBe(false);
        expect(runIsSlow(run(), new Date('2027-01-12T15:11:00Z'))).toBe(true);
    });

    it('muestra en qué va, refresca la lista y al terminar lo dice una vez', async () => {
        const { get, refreshed, now } = watch(run());
        expect(await screen.findByText('Enviando las facturas: 1 de 3')).toBeTruthy();
        expect(screen.getByRole('progressbar', { name: 'Enviando las facturas: 1 de 3' }).getAttribute('aria-valuenow')).toBe('33');
        expect(get).toHaveBeenCalledWith('/api/platform/invoices/run', expect.anything());

        now(run({ sent: 2, sending: 1 }));
        await waitFor(() => expect(refreshed).toHaveBeenCalledWith({ queryKey: ['platform', 'invoices'] }));
        now(run({ sent: 3, sending: 0 }));
        await waitFor(() => expect(toasts().map((x) => x.title)).toEqual(['Se enviaron 3 facturas']));
        expect(screen.queryByText(/Enviando/)).toBeNull();
    });

    it('dice cuáles no salieron, de quién y por qué, y las manda otra vez', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ run: run({ total: 2, sent: 0, sending: 2 }) });
        watch(
            run({
                sent: 1,
                sending: 0,
                failed: [
                    { id: 'inv_2', number: 'IGR-2027-0002', account: 'Dental Sonrisa', reason: 'no_email' },
                    { id: 'inv_3', number: 'IGR-2027-0003', account: 'Moda Andina', reason: 'mail' },
                ],
            }),
        );
        expect(await screen.findByText('2 facturas no se enviaron')).toBeTruthy();
        expect(screen.getByText('IGR-2027-0002 · Dental Sonrisa: no tiene correo de facturación')).toBeTruthy();
        expect(screen.getByText('IGR-2027-0003 · Moda Andina: el correo no salió')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Enviar otra vez' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/invoices/run/retry', {}));
        expect(await screen.findByText('Enviando las facturas: 0 de 2')).toBeTruthy();
    });

    it('sin nada enviándose no ocupa espacio, y si todo salió antes de entrar tampoco avisa', async () => {
        const { get, now } = watch(null);
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(screen.queryByRole('status')).toBeNull();
        now(run({ sent: 3, sending: 0 }));
        expect(screen.queryByRole('status')).toBeNull();
        expect(toasts()).toEqual([]);
    });
});
