import '@/lib/i18n';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { MoneyInput } from './money-input';

afterEach(cleanup);

type Extra = { currency?: string | null; percent?: boolean; allowNegative?: boolean };

function Host({ initial = '', onValue, ...extra }: { initial?: string | number | null; onValue: (v: string) => void } & Extra) {
    const [value, setValue] = useState<string | number | null>(initial);
    return (
        <MoneyInput
            aria-label="Monto"
            currency="COP"
            {...extra}
            value={value}
            onValueChange={(v) => {
                setValue(v);
                onValue(v);
            }}
        />
    );
}

describe('MoneyInput', () => {
    it('«850.000» se guarda como 850000 y debajo se ve el monto con formato', async () => {
        const onValue = vi.fn();
        render(<Host onValue={onValue} />);
        await userEvent.type(screen.getByLabelText('Monto'), '850.000');
        expect(onValue).toHaveBeenLastCalledWith('850000');
        expect(screen.getByLabelText('Monto')).toHaveProperty('value', '850.000');
        expect(screen.getByTestId('money-note').textContent).toMatch(/850\.000/);
    });

    it('un monto guardado se lee igual, y borrar el campo avisa vacío', async () => {
        const onValue = vi.fn();
        render(<Host initial="1250000.00" onValue={onValue} />);
        expect(screen.getByTestId('money-note').textContent).toMatch(/1\.250\.000/);
        await userEvent.clear(screen.getByLabelText('Monto'));
        expect(onValue).toHaveBeenLastCalledWith('');
        expect(screen.queryByTestId('money-note')).toBeNull();
    });

    it('si no es un monto lo dice y no lo convierte en otro', async () => {
        const onValue = vi.fn();
        render(<Host onValue={onValue} />);
        await userEvent.type(screen.getByLabelText('Monto'), '1.2.3');
        expect(onValue).toHaveBeenLastCalledWith('1.2.3');
        expect(screen.getByLabelText('Monto').getAttribute('aria-invalid')).toBe('true');
        expect(screen.getByTestId('money-note').textContent).toBe('Escribe solo el monto, por ejemplo 850.000.');
        // Y el formulario no se envía hasta corregirlo.
        expect(screen.getByLabelText<HTMLInputElement>('Monto').checkValidity()).toBe(false);
        await userEvent.type(screen.getByLabelText('Monto'), '{Backspace}{Backspace}');
        expect(screen.getByLabelText<HTMLInputElement>('Monto').checkValidity()).toBe(true);
    });

    it('camino a «1.250.000» no marca error; si se queda a medias, sí al salir del campo', async () => {
        render(<Host onValue={vi.fn()} />);
        const field = screen.getByLabelText('Monto');
        await userEvent.type(field, '1.250.0');
        expect(field.getAttribute('aria-invalid')).toBeNull();
        await userEvent.tab();
        expect(field.getAttribute('aria-invalid')).toBe('true');
        await userEvent.type(field, '00');
        expect(field.getAttribute('aria-invalid')).toBeNull();
        expect(screen.getByTestId('money-note').textContent).toMatch(/1\.250\.000/);
    });

    it('como porcentaje un punto nunca son miles, y una cantidad sí los lee sin el signo de pesos', async () => {
        const onValue = vi.fn();
        const { unmount } = render(<Host percent onValue={onValue} />);
        await userEvent.type(screen.getByLabelText('Monto'), '12,5');
        expect(onValue).toHaveBeenLastCalledWith('12.5');
        expect(screen.queryByTestId('money-note')).toBeNull();
        unmount();
        render(<Host currency={null} onValue={onValue} />);
        await userEvent.type(screen.getByLabelText('Monto'), '5.000');
        expect(onValue).toHaveBeenLastCalledWith('5000');
        expect(screen.getByTestId('money-note').textContent).toBe('= 5.000');
    });

    it('el signo menos solo donde se permite', async () => {
        const onValue = vi.fn();
        const { unmount } = render(<Host onValue={onValue} />);
        await userEvent.type(screen.getByLabelText('Monto'), '-5.000');
        expect(onValue).toHaveBeenLastCalledWith('5000');
        unmount();
        render(<Host allowNegative onValue={onValue} />);
        await userEvent.type(screen.getByLabelText('Monto'), '-5.000');
        expect(onValue).toHaveBeenLastCalledWith('-5000');
    });

    it('si el valor cambia por fuera, manda el valor', () => {
        const { rerender } = render(<MoneyInput aria-label="Monto" currency="COP" value="10" onValueChange={() => {}} />);
        rerender(<MoneyInput aria-label="Monto" currency="COP" value="20000" onValueChange={() => {}} />);
        expect(screen.getByLabelText('Monto')).toHaveProperty('value', '20000');
    });
});
