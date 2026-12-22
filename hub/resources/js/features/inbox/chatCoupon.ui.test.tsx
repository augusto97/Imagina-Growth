import '@/lib/i18n';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { CouponDialog } from './SellDialogs';

const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;

afterEach(cleanup);

/** El cupón que un asesor manda en el chat (0.75.0). */
describe('cupón en el chat', () => {
    const open = () => {
        const onSend = vi.fn();
        render(
            <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
                <CouponDialog open onOpenChange={() => {}} onSend={onSend} busy={false} />
            </WorkspaceContext.Provider>,
        );
        const buttons = screen.getAllByRole<HTMLButtonElement>('button');
        const send = buttons.filter((b) => b.closest('[role="dialog"]') !== null && !/Cancelar|Cerrar/.test(b.textContent + (b.getAttribute('aria-label') ?? ''))).at(-1) as HTMLButtonElement;
        return { onSend, send, kind: document.getElementById('inbox-coupon-kind') as HTMLSelectElement, amount: () => document.getElementById('inbox-coupon-amount') as HTMLInputElement };
    };

    it('«20.000» fijo son veinte mil, no veinte', () => {
        const { onSend, send, kind, amount } = open();
        fireEvent.change(kind, { target: { value: 'fixed_cart' } });
        fireEvent.change(amount(), { target: { value: '20.000' } });
        expect(screen.getByTestId('money-note').textContent).toMatch(/20\.000/);
        fireEvent.click(send);
        expect(onSend).toHaveBeenCalledTimes(1);
        expect(onSend.mock.calls[0]?.[0]).toMatchObject({ type: 'coupon', kind: 'fixed_cart', amount: 20000 });
    });

    it('el «10» del porcentaje no pasa a un cupón de $10 ni sale un cupón sin valor', () => {
        const { onSend, send, kind, amount } = open();
        expect(amount().value).toBe('10');
        fireEvent.change(kind, { target: { value: 'fixed_cart' } });
        expect(amount().value).toBe('');
        expect(send.disabled).toBe(true);
        fireEvent.click(send);
        expect(onSend).not.toHaveBeenCalled();
    });
});
