import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { toast, useToasts } from '@/stores/toast';
import { Toaster } from './toaster';

/*
 * Los avisos (0.84.0): dan tiempo de leerlos y de usar su botón, el reloj para mientras alguien los mira, y con el teclado se
 * llega con una sola tecla.
 */

const list = () => screen.getByRole('region', { name: /^Avisos/ });
const wait = (ms: number) => act(() => void vi.advanceTimersByTime(ms));

beforeEach(() => {
    vi.useFakeTimers();
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

function screenWithField() {
    render(
        <>
            <main id="igr-main" tabIndex={-1}>
                <label>
                    Mensaje
                    <input />
                </label>
            </main>
            <Toaster />
        </>,
    );
    return screen.getByLabelText('Mensaje');
}

describe('los avisos', () => {
    it('duran más si traen un botón o mucho texto', () => {
        render(<Toaster />);
        act(() => void toast.success('Guardado'));
        wait(3900);
        expect(screen.getByText('Guardado')).toBeInTheDocument();
        wait(200);
        expect(screen.queryByText('Guardado')).toBeNull();

        act(() => void toast.undo('Chat cerrado', 'Deshacer', () => undefined));
        wait(9800);
        expect(screen.getByRole('button', { name: 'Deshacer' })).toBeInTheDocument();
        wait(400);
        expect(screen.queryByText('Chat cerrado')).toBeNull();

        const long = 'No pudimos enviar el mensaje porque el número del cliente no tiene WhatsApp. Revisa que esté bien escrito, con el código del país, y vuelve a intentarlo.';
        act(() => void toast.error('No se envió', long));
        wait(9000);
        expect(screen.getByText(long)).toBeInTheDocument();
        wait(6000);
        expect(screen.queryByText(long)).toBeNull();
    });

    it('esperan mientras el puntero está encima', () => {
        render(<Toaster />);
        act(() => void toast.success('Guardado'));
        wait(3000);
        fireEvent.pointerEnter(screen.getByText('Guardado').closest('[data-igr-toast]') as Element);
        wait(20_000);
        expect(screen.getByText('Guardado')).toBeInTheDocument();
        fireEvent.pointerLeave(screen.getByText('Guardado').closest('[data-igr-toast]') as Element);
        wait(900);
        expect(screen.getByText('Guardado')).toBeInTheDocument();
        wait(200);
        expect(screen.queryByText('Guardado')).toBeNull();
    });

    it('esperan mientras la pestaña no está a la vista', () => {
        render(<Toaster />);
        act(() => void toast.success('Guardado'));
        const visible = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
        act(() => void document.dispatchEvent(new Event('visibilitychange')));
        wait(20_000);
        expect(screen.getByText('Guardado')).toBeInTheDocument();
        visible.mockReturnValue('visible');
        act(() => void document.dispatchEvent(new Event('visibilitychange')));
        wait(4100);
        expect(screen.queryByText('Guardado')).toBeNull();
        visible.mockRestore();
    });

    it('con F8 se llega al botón del último, espera mientras tiene el foco y al terminar el foco vuelve', () => {
        const undo = vi.fn();
        const field = screenWithField();
        field.focus();
        act(() => void toast.success('Guardado'));
        act(() => void toast.undo('Chat cerrado', 'Deshacer', undo));
        fireEvent.keyDown(field, { key: 'F8' });
        const button = screen.getByRole('button', { name: 'Deshacer' });
        expect(button).toHaveFocus();
        wait(30_000);
        expect(button).toBeInTheDocument();
        fireEvent.click(button);
        expect(undo).toHaveBeenCalledTimes(1);
        expect(screen.queryByText('Chat cerrado')).toBeNull();
        expect(field).toHaveFocus();
    });

    it('Escape cierra el aviso donde está el foco y otra vez F8 lo devuelve sin cerrarlo', () => {
        const field = screenWithField();
        field.focus();
        act(() => void toast.undo('Chat cerrado', 'Deshacer', () => undefined));
        fireEvent.keyDown(field, { key: 'F8' });
        fireEvent.keyDown(document.activeElement as Element, { key: 'F8' });
        expect(field).toHaveFocus();
        expect(screen.getByText('Chat cerrado')).toBeInTheDocument();
        fireEvent.keyDown(field, { key: 'F8' });
        fireEvent.keyDown(document.activeElement as Element, { key: 'Escape' });
        expect(screen.queryByText('Chat cerrado')).toBeNull();
        expect(field).toHaveFocus();
    });

    it('al cerrarlo sin nada enfocado antes, el foco va al contenido y no al comienzo de la página', () => {
        screenWithField();
        act(() => void toast.success('Guardado'));
        const close = within(list()).getByRole('button', { name: 'Cerrar' });
        close.focus();
        fireEvent.click(close);
        expect(document.getElementById('igr-main')).toHaveFocus();
    });

    it('dicen con qué tecla se llega solo a quien usa el teclado', () => {
        const field = screenWithField();
        fireEvent.pointerDown(field);
        act(() => void toast.undo('Chat cerrado', 'Deshacer', () => undefined));
        expect(within(list()).queryByText('F8')).toBeNull();
        fireEvent.keyDown(field, { key: 'Tab' });
        expect(within(list()).getByText('F8')).toBeInTheDocument();
    });

    it('uno que sale al elegir en un menú sube cuando el menú termina de cerrarse', () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: true, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        render(<Toaster />);
        const button = document.createElement('button');
        button.style.position = 'fixed';
        button.getBoundingClientRect = () => new DOMRect(1300, 850, 120, 36);
        document.body.append(button);
        const box = list();
        box.getBoundingClientRect = () => new DOMRect(1060, 830, 360, 50);
        // Con un menú abierto, lo de atrás no recibe el puntero: la página parece vacía.
        document.elementsFromPoint = () => [document.body];
        act(() => void toast.undo('Lo quitaste', 'Deshacer', () => undefined));
        expect(box.style.getPropertyValue('--igr-lift')).toBe('0px');
        const at = (y: number) => y >= 850 && y <= 886;
        document.elementsFromPoint = (_, y) => (at(y) ? [button, document.body] : [document.body]);
        wait(400);
        expect(box.style.getPropertyValue('--igr-lift')).toBe('38px');
        button.remove();
        delete (document as Partial<Document>).elementsFromPoint;
    });

    it('se anuncian una vez, desde una zona que siempre está en la página', () => {
        render(<Toaster />);
        const region = list();
        expect(region).toHaveAttribute('aria-live', 'polite');
        act(() => void toast.success('Guardado'));
        // Un `role="status"` dentro de otra zona viva se lee dos veces.
        expect(within(region).queryByRole('status')).toBeNull();
        expect(within(region).getByText('Guardado')).toBeInTheDocument();
    });
});
