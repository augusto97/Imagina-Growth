import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Filter, FlowOptions } from '../types';
import { FilterRows } from './FilterRows';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO', currency: 'COP' } }), useCan: () => true }));

const options = {
    payment_methods: [
        { id: 'cod', name: 'Contra entrega' },
        { id: 'bacs', name: 'Transferencia bancaria' },
    ],
    lead_stages: [{ key: 'new', label: 'Nuevo', kind: 'open', pipeline: 'Ventas' }],
} as unknown as FlowOptions;

afterEach(cleanup);

function Harness({ event, start = [] }: { event: string; start?: Filter[] }) {
    const [value, setValue] = useState<Filter[]>(start);
    return (
        <QueryClientProvider client={new QueryClient()}>
            <FilterRows event={event} options={options} value={value} disabled={false} onChange={setValue} />
            <output>{JSON.stringify(value)}</output>
        </QueryClientProvider>
    );
}
const saved = () => JSON.parse(screen.getByRole('status').textContent) as Filter[];

describe('los filtros del disparador en palabras (0.81.0)', () => {
    it('se elige el dato y su valor de una lista, sin nombres técnicos', async () => {
        const user = userEvent.setup();
        render(<Harness event="order.created" />);
        await user.click(screen.getByRole('button', { name: 'Agregar filtro' }));
        // El primero de un pedido es el total, con los miles como se escriben.
        expect(within(screen.getByLabelText('Dato')).getByRole('option', { name: 'Total del pedido' })).toBeInTheDocument();
        await user.type(screen.getByLabelText('Valor'), '100.000');
        expect(saved()).toEqual([{ prop: 'order.totals.total', operator: 'gte', value: '100000' }]);

        await user.selectOptions(screen.getByLabelText('Dato'), 'Forma de pago');
        await user.selectOptions(screen.getByLabelText('Valor'), 'Contra entrega');
        expect(saved()).toEqual([{ prop: 'order.payment_method.id', operator: 'eq', value: 'cod' }]);
        // «Es uno de» conserva lo elegido y deja marcar varios.
        await user.selectOptions(screen.getByLabelText('Comparación'), 'es uno de');
        await user.click(screen.getByRole('checkbox', { name: 'Transferencia bancaria' }));
        expect(saved()).toEqual([{ prop: 'order.payment_method.id', operator: 'in', value: ['cod', 'bacs'] }]);
    });

    it('lo guardado se lee en palabras, también lo que ya no está en la lista', () => {
        render(<Harness event="order.created" start={[{ prop: 'order.payment_method.id', operator: 'in', value: ['cod', 'vieja'] }]} />);
        expect(screen.getByLabelText<HTMLSelectElement>('Dato').selectedOptions[0]?.textContent).toBe('Forma de pago');
        expect(screen.getByRole('checkbox', { name: 'Contra entrega' })).toBeChecked();
        expect(screen.getByRole('checkbox', { name: 'vieja' })).toBeChecked();
    });

    it('un dato de sí o no es una sola lista', async () => {
        const user = userEvent.setup();
        render(<Harness event="cart.abandoned" />);
        await user.click(screen.getByRole('button', { name: 'Agregar filtro' }));
        await user.selectOptions(screen.getByLabelText('Dato'), 'Llegó a la página de pago');
        expect(screen.queryByLabelText('Comparación')).toBeNull();
        expect(saved()).toEqual([{ prop: 'checkout_started', operator: 'eq', value: '1' }]);
        await user.selectOptions(screen.getByLabelText('Valor'), 'No');
        expect(saved()).toEqual([{ prop: 'checkout_started', operator: 'neq', value: '1' }]);
    });

    it('lo que no está en la lista se sigue pudiendo escribir en «Otro dato», y un evento propio solo tiene eso', async () => {
        const user = userEvent.setup();
        const { unmount } = render(<Harness event="form.submitted" />);
        await user.click(screen.getByRole('button', { name: 'Agregar filtro' }));
        await user.selectOptions(screen.getByLabelText('Dato'), 'Otro dato (avanzado)');
        await user.type(screen.getByLabelText('Nombre técnico del dato'), 'page_path');
        await user.type(screen.getByLabelText('Valor'), '/cotizar');
        expect(saved()).toEqual([{ prop: 'page_path', operator: 'eq', value: '/cotizar' }]);
        unmount();
        render(<Harness event="custom" start={[{ prop: 'talla', operator: 'eq', value: 'M' }]} />);
        expect(screen.getByLabelText<HTMLInputElement>('Dato').value).toBe('talla');
    });
});
