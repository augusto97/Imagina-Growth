import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { type AccountBillingState, billingInput, BillingStateDialog, BillingStateNote, tomorrow } from './BillingState';

/* El cobro de un cliente en Plataforma (0.81.0, modulos.md M21): a mano con motivo y fecha, la prueba y la gracia. */

const FEB = formatDate('2027-02-10T12:00:00Z', 'es-CO');

const account = (over: Partial<AccountBillingState> = {}): AccountBillingState => ({ id: 'acc_1', name: 'Agencia Sur', billing_status: 'active', workspaces: [], ...over });

function show(a: AccountBillingState) {
    render(
        <QueryClientProvider client={new QueryClient()}>
            <BillingStateNote account={a} locale="es-CO" />
        </QueryClientProvider>,
    );
}

const onClose = vi.fn();
function open(a: AccountBillingState) {
    render(
        <QueryClientProvider client={new QueryClient()}>
            <BillingStateDialog account={a} onClose={onClose} />
        </QueryClientProvider>,
    );
    return screen.getByRole('dialog', { name: 'Cobro de Agencia Sur' });
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('qué se manda', () => {
    const form = { reason: '', until: '', days: 7 };
    it('a mano pide el motivo; la prueba, su fecha; la gracia, de 1 a 60 días', () => {
        expect(billingInput('auto', form)).toEqual({ status: 'auto' });
        expect(billingInput('trial', form)).toBeNull();
        expect(billingInput('trial', { ...form, until: '2027-02-01' })).toEqual({ status: 'trial', until: '2027-02-01' });
        expect(billingInput('suspended', { ...form, reason: '   ' })).toBeNull();
        expect(billingInput('suspended', { ...form, reason: ' Uso indebido ' })).toEqual({ status: 'suspended', reason: 'Uso indebido' });
        expect(billingInput('active', { ...form, reason: 'x', until: '2027-02-01' })).toEqual({ status: 'active', reason: 'x', until: '2027-02-01' });
        expect(billingInput('grace', { ...form, reason: 'x', days: 0 })).toBeNull();
        expect(billingInput('grace', { ...form, reason: 'x', days: 15, until: '2027-02-01' })).toEqual({ status: 'grace', reason: 'x', grace_days: 15 });
        expect(tomorrow(new Date('2027-01-31T15:00:00Z'))).toBe('2027-02-01');
    });
});

describe('cómo se ve', () => {
    it('dice que está a mano, por qué, quién y hasta cuándo, y qué negocio se pasó del volumen', () => {
        show(
            account({
                billing_status: 'suspended',
                by_hand: { reason: 'Uso indebido', by: 'Ana', at: '2027-01-02T12:00:00Z', until: '2027-02-10T12:00:00Z' },
                workspaces: [
                    { id: 'ws_1', name: 'Negocio lleno', usage_status: 'suspended' },
                    { id: 'ws_2', name: 'Negocio tranquilo', usage_status: null },
                ],
            }),
        );
        expect(screen.getByText(`Puesto a mano hasta el ${FEB}`)).toBeTruthy();
        expect(screen.getByText('«Uso indebido» · Ana')).toBeTruthy();
        expect(screen.getByText('Negocio lleno se pasó del volumen: marketing en pausa')).toBeTruthy();
        expect(screen.queryByText(/Negocio tranquilo/)).toBeNull();
    });

    it('al día no lleva insignia de color: es lo normal', () => {
        show(account());
        expect(screen.getByText('Al día').tagName).toBe('SPAN');
        expect(screen.getByText('Al día').className).toContain('text-muted-foreground');
    });

    it('la prueba dice hasta cuándo va o que no tiene fecha', () => {
        show(account({ billing_status: 'trial', trial_ends_at: '2027-02-10T12:00:00Z' }));
        expect(screen.getByText(`Prueba hasta el ${FEB}`)).toBeTruthy();
        cleanup();
        show(account({ billing_status: 'trial', trial_ends_at: null }));
        expect(screen.getByText('Prueba sin fecha de fin')).toBeTruthy();
    });
});

describe('cambiarlo', () => {
    it('da días de gracia a mano con su motivo', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ id: 'acc_1', billing_status: 'grace' });
        const dialog = open(account());
        fireEvent.change(within(dialog).getByRole('combobox'), { target: { value: 'grace' } });
        const save = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Guardar' });
        expect(save.disabled).toBe(true);
        fireEvent.change(within(dialog).getByLabelText('Días de gracia'), { target: { value: '15' } });
        fireEvent.change(within(dialog).getByLabelText(/^Motivo/), { target: { value: 'Paga a fin de mes' } });
        fireEvent.click(save);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/platform/accounts/acc_1/billing-status', { status: 'grace', grace_days: 15, reason: 'Paga a fin de mes' }));
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('lo que está a mano propone volver a automático', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ id: 'acc_1', billing_status: 'active' });
        const dialog = open(account({ billing_status: 'suspended', by_hand: { reason: 'x', by: null, at: null, until: null } }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/platform/accounts/acc_1/billing-status', { status: 'auto' }));
    });
});
