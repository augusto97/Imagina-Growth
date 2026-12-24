import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useKeyboardInset } from './useKeyboardInset';

/* Lo que tapa el teclado del celular (0.92.0): los botones de un cajón de abajo suben con él. */

function view(height: number, { offsetTop = 0, scale = 1 } = {}) {
    return Object.assign(new EventTarget(), { height, offsetTop, scale });
}

afterEach(() => vi.unstubAllGlobals());

describe('useKeyboardInset', () => {
    it('dice cuánto tapa el teclado y vuelve a cero al cerrarlo', () => {
        const now = view(window.innerHeight);
        vi.stubGlobal('visualViewport', now);
        const { result } = renderHook(() => useKeyboardInset());
        expect(result.current).toBe(0);
        act(() => {
            now.height = window.innerHeight - 320;
            now.dispatchEvent(new Event('resize'));
        });
        expect(result.current).toBe(320);
        // La página subió para mostrar el campo: ya no hay que subir tanto.
        act(() => {
            now.offsetTop = 100;
            now.dispatchEvent(new Event('scroll'));
        });
        expect(result.current).toBe(220);
        act(() => {
            Object.assign(now, { height: window.innerHeight, offsetTop: 0 });
            now.dispatchEvent(new Event('resize'));
        });
        expect(result.current).toBe(0);
    });

    it('ni la barra del navegador ni acercar la pantalla cuentan como teclado', () => {
        vi.stubGlobal('visualViewport', view(window.innerHeight - 60));
        expect(renderHook(() => useKeyboardInset()).result.current).toBe(0);
        vi.stubGlobal('visualViewport', view(window.innerHeight / 2, { scale: 2 }));
        expect(renderHook(() => useKeyboardInset()).result.current).toBe(0);
    });

    it('en un navegador que no lo dice, no sube nada', () => {
        vi.stubGlobal('visualViewport', undefined);
        expect(renderHook(() => useKeyboardInset()).result.current).toBe(0);
    });
});
