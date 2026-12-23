import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Table, TBody, TD, TH, THead, TR } from './table';

/* Una tabla que no cabe lo dice, no pierde de vista de quién es la fila y se desplaza con el teclado (0.84.0). */

/** Anchos de mentira: jsdom no mide. La caja, la tabla y cada columna. */
function sizes({ room, table, columns }: { room: number; table: number; columns: number[] }) {
    vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(room);
    vi.spyOn(HTMLElement.prototype, 'scrollWidth', 'get').mockReturnValue(table);
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockImplementation(function (this: HTMLElement) {
        return this instanceof HTMLTableCellElement ? (columns[this.cellIndex] ?? 80) : room;
    });
}

function Sample({ check = false, actions = false }: { check?: boolean; actions?: boolean }) {
    return (
        <Table>
            <THead>
                <TR>
                    {check ? (
                        <TH>
                            <input type="checkbox" aria-label="Elegir todos" />
                        </TH>
                    ) : null}
                    <TH>Vendedor</TH>
                    <TH>Leads</TH>
                    <TH>Ventas en el chat</TH>
                    {actions ? <TH /> : null}
                </TR>
            </THead>
            <TBody>
                <TR>
                    {check ? (
                        <TD>
                            <input type="checkbox" aria-label="Elegir a Ana" />
                        </TD>
                    ) : null}
                    <TD>Ana</TD>
                    <TD>12</TD>
                    <TD>$ 500.000</TD>
                    {actions ? (
                        <TD>
                            <button type="button">Entrar</button>
                        </TD>
                    ) : null}
                </TR>
            </TBody>
        </Table>
    );
}

const frame = () => screen.getByRole('table').closest('[data-igr-table]') as HTMLElement;

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            constructor(private readonly tell: () => void) {}
            observe() {
                this.tell();
            }
            disconnect() {}
            unobserve() {}
        },
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('una tabla más ancha que la pantalla', () => {
    it('se puede enfocar y dice que sigue; al deslizar, también que quedó algo atrás', () => {
        sizes({ room: 356, table: 1084, columns: [120, 80, 140] });
        render(<Sample />);
        const region = screen.getByRole('region', { name: /columnas/ });
        expect(region).toHaveAttribute('tabindex', '0');
        expect(frame()).toHaveAttribute('data-more-end');
        expect(frame()).not.toHaveAttribute('data-more-start');
        region.scrollLeft = 200;
        fireEvent.scroll(region);
        expect(frame()).toHaveAttribute('data-more-start');
        region.scrollLeft = 1084 - 356;
        fireEvent.scroll(region);
        expect(frame()).not.toHaveAttribute('data-more-end');
    });

    it('deja quieta la columna del nombre, aunque antes haya una casilla', () => {
        sizes({ room: 356, table: 1084, columns: [120, 80, 140] });
        render(<Sample />);
        expect(frame()).toHaveAttribute('data-pin', '1');
        cleanup();
        sizes({ room: 356, table: 1084, columns: [40, 120, 80, 140] });
        render(<Sample check />);
        expect(frame()).toHaveAttribute('data-pin', '2');
    });

    it('si el nombre ocupa más de la mitad, se desliza todo', () => {
        sizes({ room: 356, table: 1084, columns: [260, 80, 140] });
        render(<Sample />);
        expect(frame()).not.toHaveAttribute('data-pin');
    });

    it('los botones del final quedan a la vista si caben con el nombre', () => {
        sizes({ room: 1126, table: 1399, columns: [140, 200, 200, 110] });
        render(<Sample actions />);
        expect(frame()).toHaveAttribute('data-pin-end');
        cleanup();
        // En el celular no queda espacio para ver lo del medio.
        sizes({ room: 356, table: 1399, columns: [140, 200, 200, 110] });
        render(<Sample actions />);
        expect(frame()).not.toHaveAttribute('data-pin-end');
    });
});

it('la columna de los botones no lleva título a la vista, pero el lector la oye como «Acciones»', () => {
    render(<Sample actions />);
    expect(screen.getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual(['Vendedor', 'Leads', 'Ventas en el chat', 'Acciones']);
    expect(screen.getByText('Acciones')).toHaveClass('igr:sr-only');
});

describe('una tabla que cabe', () => {
    it('no suma una parada al teclado ni fija nada', () => {
        sizes({ room: 1126, table: 1126, columns: [140, 200, 200, 110] });
        render(<Sample actions />);
        expect(screen.queryByRole('region')).toBeNull();
        expect(frame()).not.toHaveAttribute('data-pin');
        expect(frame()).not.toHaveAttribute('data-pin-end');
        expect(frame()).not.toHaveAttribute('data-more-end');
        expect(document.querySelector('[tabindex="0"]')).toBeNull();
    });
});
