import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import i18n from '@/lib/i18n';
import { STUDIO_SECTIONS, type StudioSection } from './logic';
import { StudioNav } from './Studio';

/*
 * La fila de secciones del agente en el celular (C33, 0.84.0): abrir «Pruébalo» o «Lo que sabe» deja su botón a la vista. Antes la
 * fila se quedaba en el principio y no se veía ninguna marcada.
 */

/** jsdom no mide: se ven 320 px de nueve botones de 100. */
function measured(row: HTMLElement) {
    let left = 0;
    Object.defineProperty(row, 'scrollWidth', { configurable: true, get: () => 900 });
    Object.defineProperty(row, 'clientWidth', { configurable: true, get: () => 320 });
    Object.defineProperty(row, 'scrollLeft', { configurable: true, get: () => left, set: (v: number) => (left = v) });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(100);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        const row = this.closest<HTMLElement>('ul');
        const index = row ? [...row.querySelectorAll('button')].indexOf(this as HTMLButtonElement) : -1;
        const x = index < 0 || !row ? 0 : index * 100 - row.scrollLeft;
        return { left: x, right: x + 100, width: 100, top: 0, bottom: 40, height: 40, x, y: 0, toJSON: () => ({}) };
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const nav = (value: StudioSection, badges = {}) => <StudioNav sections={STUDIO_SECTIONS} value={value} onChange={() => undefined} badges={badges} />;

describe('la fila de secciones del agente', () => {
    it('trae a la vista la sección abierta, y se nota que hay más a los lados', () => {
        const { rerender } = render(nav('resumen'));
        const row = screen.getByRole('list');
        measured(row);
        rerender(nav('conectar'));
        // La última de nueve: la fila llega al final.
        expect(screen.getByRole('button', { name: 'Claude y ChatGPT' })).toHaveAttribute('aria-current', 'page');
        expect(row.scrollLeft).toBe(580);
        // «Lo que sabe» es la cuarta (300–400): sus dos vecinas no caben con ella y va en el centro.
        rerender(nav('conocimiento'));
        expect(row.scrollLeft).toBe(190);
        rerender(nav('conocimiento'));
        expect(row.className).toContain('mask-image');
    });

    it('cada sección es solo su nombre y, si algo espera, cuántas cosas', () => {
        render(nav('resumen', { revisar: 3 }));
        expect(screen.getByRole('button', { name: 'Lo que sabe' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /^Por revisar/ })).toHaveTextContent('3 por responder');
        expect(screen.queryByText('Ficha, biblioteca, reglas e instrucciones')).toBeNull();
    });
});
