import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FilterTabs, Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { revealAt } from './useHorizontalScroll';

/*
 * Las filas que se desplazan de lado (0.84.0): la elegida se ve con sus vecinas al llegar o al elegir otra, y después la fila se
 * queda donde la deja la persona. Antes volvía sola a la elegida en cuanto se movía, y lo de la derecha no se alcanzaba.
 */

describe('dónde queda la fila', () => {
    // Diez pestañas de 100 px en una vista de 360.
    const spot = (i: number) => ({ left: i * 100, right: i * 100 + 100 });
    const at = (active: number, now = 0) => revealAt({ at: now, view: 360, width: 1000, active: spot(active), before: active > 0 ? spot(active - 1) : null, after: active < 9 ? spot(active + 1) : null });

    it('muestra la elegida con sus dos vecinas enteras, sin que el borde que se desvanece las tape', () => {
        // La primera y la segunda se ven sin mover nada.
        expect(at(0)).toBe(0);
        expect(at(1)).toBe(0);
        // La sexta: de la quinta a la séptima (400–700), con aire a cada lado.
        const left = at(5);
        expect(left).toBeLessThanOrEqual(400 - 20);
        expect(left + 360).toBeGreaterThanOrEqual(700 + 20);
        // La última llega al final de la fila.
        expect(at(9)).toBe(640);
    });

    it('no se mueve si ya se ve así', () => {
        expect(at(5, 370)).toBe(370);
        const wide = (now: number) => revealAt({ at: now, view: 420, width: 1000, active: spot(4), before: spot(3), after: spot(5) });
        expect(wide(240)).toBe(240);
        // Y si hay que moverse, lo justo.
        expect(wide(0)).toBe(600 + 32 - 420);
        expect(wide(500)).toBe(300 - 32);
    });

    it('si las tres no caben, la elegida va en el centro', () => {
        const left = revealAt({ at: 0, view: 300, width: 900, active: { left: 300, right: 500 }, before: { left: 100, right: 300 }, after: { left: 500, right: 700 } });
        expect(left).toBe(400 - 150);
    });
});

/** jsdom no mide: la fila dice que se ven 300 px de ocho pestañas de 100, y cada una dice dónde está. */
function measured(row: HTMLElement, view = () => 300) {
    let left = 0;
    const items = () => [...row.querySelectorAll('button')];
    Object.defineProperty(row, 'scrollWidth', { configurable: true, get: () => items().length * 100 });
    Object.defineProperty(row, 'clientWidth', { configurable: true, get: view });
    Object.defineProperty(row, 'scrollLeft', { configurable: true, get: () => left, set: (v: number) => (left = v) });
}

const names = ['Resumen', 'Citas', 'Mensajes', 'Actividad', 'Notas', 'Datos', 'Dispositivos', 'Privacidad'];

beforeEach(() => {
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(100);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        const row = this.closest<HTMLElement>('[role="tablist"], [role="group"]');
        const index = row ? [...row.querySelectorAll('button')].indexOf(this as HTMLButtonElement) : -1;
        const x = index < 0 || !row ? 0 : index * 100 - row.scrollLeft;
        return { left: x, right: x + 100, width: 100, top: 0, bottom: 40, height: 40, x, y: 0, toJSON: () => ({}) };
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function scrollTo(row: HTMLElement, left: number) {
    act(() => {
        row.scrollLeft = left;
        fireEvent.scroll(row);
    });
}

describe('la fila de pestañas', () => {
    const Page = ({ value, shown = names }: { value: string; shown?: string[] }) => (
        <Tabs value={value}>
            <TabsList aria-label="Perfil">
                {shown.map((n) => (
                    <TabsTrigger key={n} value={n}>
                        {n}
                    </TabsTrigger>
                ))}
            </TabsList>
        </Tabs>
    );

    it('se queda donde la deja la persona: lo de la derecha se alcanza', () => {
        const { rerender } = render(<Page value="Resumen" />);
        const row = screen.getByRole('tablist');
        measured(row);
        rerender(<Page value="Resumen" />);
        scrollTo(row, 240);
        expect(row.scrollLeft).toBe(240);
        // Tampoco la devuelve otra pintada de la pantalla.
        rerender(<Page value="Resumen" />);
        expect(row.scrollLeft).toBe(240);
        scrollTo(row, 500);
        expect(row.scrollLeft).toBe(500);
    });

    it('al elegir otra, la muestra con sus vecinas; y también si aparece una pestaña antes', () => {
        const { rerender } = render(<Page value="Resumen" />);
        const row = screen.getByRole('tablist');
        measured(row);
        rerender(<Page value="Datos" />);
        // «Datos» (500–600) no cabe con sus vecinas y el aire en 300 px: va en el centro.
        expect(row.scrollLeft).toBe(400);
        scrollTo(row, 0);
        rerender(<Page value="Datos" shown={['Resumen', 'Pedidos', ...names.slice(1)]} />);
        expect(row.scrollLeft).toBe(500);
    });

    it('si a la última, que es la elegida, le llega su número, se ve entera (0.87.0)', () => {
        const { rerender } = render(<Page value="Privacidad" />);
        const row = screen.getByRole('tablist');
        measured(row);
        rerender(<Page value="Privacidad" />);
        expect(row.scrollLeft).toBe(500);
        // «Privacidad» pasa de 100 a 140 px: la fila mide 840 y lo nuevo quedaba tapado.
        Object.defineProperty(row, 'scrollWidth', { configurable: true, get: () => 840 });
        Object.defineProperty(screen.getByRole('tab', { name: 'Privacidad' }), 'offsetWidth', { configurable: true, get: () => 140 });
        rerender(<Page value="Privacidad" />);
        expect(row.scrollLeft).toBe(540);
    });

    it('al llegar aparece en su lugar y al elegir otra se desliza, menos para quien pidió menos movimiento', () => {
        const slide = vi.fn();
        const { rerender } = render(<Page value="Resumen" />);
        const row = screen.getByRole('tablist');
        measured(row);
        Object.defineProperty(row, 'scrollTo', { configurable: true, value: slide });
        rerender(<Page value="Datos" />);
        expect(slide).toHaveBeenCalledWith({ left: 400, behavior: 'smooth' });
        slide.mockClear();
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('reduce'), media: query }));
        rerender(<Page value="Notas" />);
        expect(slide).not.toHaveBeenCalled();
        expect(row.scrollLeft).toBe(300);
    });

    it('al cambiar el ancho (girar el celular) vuelve a mostrar la elegida', () => {
        const sizes: (() => void)[] = [];
        vi.stubGlobal(
            'ResizeObserver',
            class {
                constructor(run: () => void) {
                    sizes.push(run);
                }
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );
        let view = 300;
        const { rerender } = render(<Page value="Resumen" />);
        const row = screen.getByRole('tablist');
        measured(row, () => view);
        rerender(<Page value="Notas" />);
        scrollTo(row, 0);
        // El navegador avisa una vez al empezar a mirar: el ancho es el mismo y no se mueve nada.
        act(() => sizes.forEach((run) => run()));
        view = 250;
        act(() => sizes.forEach((run) => run()));
        expect(row.scrollLeft).toBe(325);
    });

    it('los filtros en forma de pestañas hacen lo mismo', () => {
        const options = names.map((n) => ({ value: n, label: n }));
        const { rerender } = render(<FilterTabs label="Estado" value="Resumen" onChange={() => undefined} options={options} />);
        const row = screen.getByRole('group', { name: 'Estado' });
        measured(row);
        rerender(<FilterTabs label="Estado" value="Resumen" onChange={() => undefined} options={options} />);
        scrollTo(row, 300);
        expect(row.scrollLeft).toBe(300);
        rerender(<FilterTabs label="Estado" value="Privacidad" onChange={() => undefined} options={options} />);
        expect(row.scrollLeft).toBe(500);
    });
});
