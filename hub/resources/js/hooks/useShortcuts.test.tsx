import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useCallback, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useInboxShortcuts } from '@/features/inbox/shortcuts';
import { useShortcuts } from './useShortcuts';

/** El marco de la app: ⌘K y «g x», como en `WorkspaceLayout`. */
function Shell({ onGo, children }: { onGo: (key: string) => boolean; children?: ReactNode }) {
    const noop = useCallback(() => undefined, []);
    useShortcuts({ onPalette: noop, onGo });
    return <>{children}</>;
}

/** Un chat abierto con sus atajos de una letra. */
function Chat({ close, take, next }: { close: () => void; take: () => void; next: () => void }) {
    useInboxShortcuts({ close, take, next });
    return <p>chat</p>;
}

const press = (key: string, target: Element | Window = document.body) => fireEvent.keyDown(target, { key });

beforeEach(() => vi.useFakeTimers({ now: 10_000 }));
afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

describe('«g» y una letra (U1)', () => {
    const chat = () => ({ close: vi.fn(), take: vi.fn(), next: vi.fn() });

    it('con un chat abierto, la letra que sigue a la «g» navega y la bandeja no la toma', () => {
        const onGo = vi.fn(() => true);
        const run = chat();
        // Los efectos de los hijos corren antes: aquí el oyente de la bandeja queda registrado primero.
        render(
            <Shell onGo={onGo}>
                <Chat {...run} />
            </Shell>,
        );
        press('g');
        press('e');
        press('g');
        press('t');
        expect(onGo.mock.calls).toEqual([['e'], ['t']]);
        expect(run.close).not.toHaveBeenCalled();
        expect(run.take).not.toHaveBeenCalled();
    });

    it('da igual cuál de los dos se montó primero', () => {
        const onGo = vi.fn(() => true);
        const run = chat();
        const { rerender } = render(<Shell onGo={onGo} />);
        rerender(
            <Shell onGo={onGo}>
                <Chat {...run} />
            </Shell>,
        );
        press('g');
        press('e');
        expect(onGo).toHaveBeenCalledWith('e');
        expect(run.close).not.toHaveBeenCalled();
    });

    it('si el panel se vuelve a pintar entre las dos teclas, la letra sigue siendo de la navegación', () => {
        const run = chat();
        const go = vi.fn();
        const page = () => (
            <Shell
                onGo={(key) => {
                    go(key);
                    return true;
                }}
            >
                <Chat {...run} />
            </Shell>
        );
        const { rerender } = render(page());
        press('g');
        rerender(page());
        press('e');
        expect(go).toHaveBeenCalledWith('e');
        expect(run.close).not.toHaveBeenCalled();
    });

    it('sin la «g», o cuando ya pasó casi un segundo, la letra es del chat', () => {
        const onGo = vi.fn(() => true);
        const run = chat();
        render(
            <Shell onGo={onGo}>
                <Chat {...run} />
            </Shell>,
        );
        press('e');
        expect(run.close).toHaveBeenCalledTimes(1);
        press('g');
        vi.advanceTimersByTime(950);
        press('e');
        expect(run.close).toHaveBeenCalledTimes(2);
        expect(onGo).not.toHaveBeenCalled();
    });

    it('una letra que no lleva a ninguna parte tampoco es del chat, y una flecha o Enter cancelan la «g»', () => {
        const onGo = vi.fn(() => false);
        const run = chat();
        render(
            <Shell onGo={onGo}>
                <Chat {...run} />
            </Shell>,
        );
        press('g');
        press('j');
        expect(run.next).not.toHaveBeenCalled();
        press('g');
        press('ArrowDown');
        press('e');
        expect(run.close).toHaveBeenCalledTimes(1);
        expect(onGo.mock.calls).toEqual([['j']]);
    });

    it('la letra tampoco llega a los atajos de otras pantallas («o» ordena el lienzo de una automatización)', () => {
        const other = vi.fn();
        window.addEventListener('keydown', other);
        render(<Shell onGo={() => true} />);
        press('g');
        press('o');
        expect(other.mock.calls.map(([e]) => (e as KeyboardEvent).key)).toEqual(['g']);
        window.removeEventListener('keydown', other);
    });

    it('«g g» también navega; sin pantalla para esa tecla, la segunda «g» empieza de nuevo', () => {
        const go = vi.fn((key: string) => key !== 'g');
        render(<Shell onGo={go} />);
        press('g');
        press('g');
        press('c');
        expect(go.mock.calls).toEqual([['g'], ['c']]);
    });

    it.each([
        ['un diálogo abierto', <div key="d" role="dialog" data-state="open" />],
        ['una confirmación abierta', <div key="a" role="alertdialog" />],
        ['un menú abierto', <div key="m" role="menu" data-state="open" />],
        ['una lista abierta', <ul key="l" role="listbox" />],
    ])('con %s no pasa nada: las letras son suyas', (_name, overlay) => {
        const onGo = vi.fn(() => true);
        const run = chat();
        render(
            <Shell onGo={onGo}>
                <Chat {...run} />
                {overlay}
            </Shell>,
        );
        press('g');
        press('a');
        press('e');
        expect(onGo).not.toHaveBeenCalled();
        expect(run.close).not.toHaveBeenCalled();
    });

    it('escribiendo no hay atajos; en una casilla sí', () => {
        const onGo = vi.fn(() => true);
        render(
            <Shell onGo={onGo}>
                <input aria-label="nombre" />
                <div role="textbox" aria-label="nota" tabIndex={0} />
                <input type="checkbox" aria-label="elegir" />
            </Shell>,
        );
        for (const name of ['nombre', 'nota']) {
            press('g', screen.getByLabelText(name));
            press('e', screen.getByLabelText(name));
        }
        expect(onGo).not.toHaveBeenCalled();
        press('g', screen.getByLabelText('elegir'));
        press('e', screen.getByLabelText('elegir'));
        expect(onGo).toHaveBeenCalledWith('e');
    });
});
