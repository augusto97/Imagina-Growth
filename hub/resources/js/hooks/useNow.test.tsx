import { act, cleanup, render, screen } from '@testing-library/react';
import { memo } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useNow } from './useNow';

/* El reloj de los textos con tiempo (0.84.0): una fila que no cambia se quedaba en «hace un momento» hasta recargar. */

const Clock = memo(function Clock({ label }: { label: string }) {
    return <p>{`${label} ${useNow().toISOString().slice(11, 16)}`}</p>;
});

function visibility(state: 'visible' | 'hidden') {
    Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-23T15:00:00Z'));
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    Reflect.deleteProperty(document, 'visibilityState');
});

describe('useNow', () => {
    it('vuelve a pintar cada minuto lo que está en pantalla, aunque sus datos no cambien', () => {
        render(
            <>
                <Clock label="a" />
                <Clock label="b" />
            </>,
        );
        expect(screen.getByText('a 15:00')).toBeInTheDocument();
        act(() => void vi.advanceTimersByTime(60_000));
        expect(screen.getByText('a 15:01')).toBeInTheDocument();
        expect(screen.getByText('b 15:01')).toBeInTheDocument();
        act(() => void vi.advanceTimersByTime(120_000));
        expect(screen.getByText('a 15:03')).toBeInTheDocument();
    });

    it('usa un solo temporizador para toda la app y lo quita cuando nadie lo necesita', () => {
        const view = render(
            <>
                <Clock label="a" />
                <Clock label="b" />
                <Clock label="c" />
            </>,
        );
        expect(vi.getTimerCount()).toBe(1);
        view.unmount();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('al volver a la pestaña se pone al día sin esperar el minuto', () => {
        render(<Clock label="a" />);
        // Escondida, el navegador frena los temporizadores: aquí pasa el tiempo sin que corra ninguno.
        act(() => visibility('hidden'));
        vi.setSystemTime(new Date('2026-12-23T15:42:00Z'));
        expect(screen.getByText('a 15:00')).toBeInTheDocument();
        act(() => visibility('visible'));
        expect(screen.getByText('a 15:42')).toBeInTheDocument();
    });
});
