import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { HelpTip } from './help-tip';
import { Tooltip, TooltipProvider } from './tooltip';

/* La ayuda «?» (0.84.0, U10): abre con el dedo, con un clic o con Enter, no solo al pasar el puntero. */

beforeEach(() => {
    // jsdom no trae ResizeObserver y el tooltip lo usa para ubicarse.
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const HOW = 'Lo que pagaron tus clientes en el periodo.';
const tip = () => screen.queryByRole('tooltip');

function page(onDelete = vi.fn()) {
    render(
        <TooltipProvider>
            <p>Otra parte de la pantalla</p>
            <HelpTip content={HOW} label="Cómo se calcula Ventas" />
            <Tooltip content="Borrar">
                <button type="button" aria-label="Borrar" onClick={onDelete} />
            </Tooltip>
            <Tooltip content="Quedó registrado el 3 de mayo">
                <span tabIndex={0}>Acepta WhatsApp</span>
            </Tooltip>
        </TooltipProvider>,
    );
    return { help: screen.getByRole('button', { name: 'Cómo se calcula Ventas' }), onDelete };
}

const tap = (user: ReturnType<typeof userEvent.setup>, target: Element) => user.pointer([{ keys: '[TouchA>]', target }, { keys: '[/TouchA]', target }]);

describe('la ayuda «?»', () => {
    it('abre con un toque y se cierra al tocar otra parte o al tocarla de nuevo', async () => {
        const user = userEvent.setup();
        const { help } = page();
        await tap(user, help);
        expect(await screen.findByRole('tooltip')).toHaveTextContent(HOW);
        await tap(user, screen.getByText('Otra parte de la pantalla'));
        await waitFor(() => expect(tip()).toBeNull());

        await tap(user, help);
        expect(await screen.findByRole('tooltip')).toBeInTheDocument();
        await tap(user, help);
        await waitFor(() => expect(tip()).toBeNull());
    });

    it('con un clic se queda aunque el puntero se vaya, hasta Escape', async () => {
        const user = userEvent.setup();
        const { help } = page();
        await user.click(help);
        expect(await screen.findByRole('tooltip')).toHaveTextContent(HOW);
        await user.hover(screen.getByText('Otra parte de la pantalla'));
        await new Promise((r) => setTimeout(r, 400));
        expect(tip()).not.toBeNull();
        await user.keyboard('{Escape}');
        await waitFor(() => expect(tip()).toBeNull());
    });

    it('con el teclado sale al llegar; Escape la cierra y Enter la vuelve a abrir', async () => {
        const user = userEvent.setup();
        const { help } = page();
        await user.tab();
        expect(help).toHaveFocus();
        expect(await screen.findByRole('tooltip')).toHaveTextContent(HOW);
        await user.keyboard('{Escape}');
        await waitFor(() => expect(tip()).toBeNull());
        await user.keyboard('{Enter}');
        expect(await screen.findByRole('tooltip')).toBeInTheDocument();
        // Al seguir con Tab se cierra sola.
        await user.tab();
        await waitFor(() => expect(tip()).toHaveTextContent('Borrar'));
    });

    it('un lector de pantalla la lee sin abrirla', () => {
        const { help } = page();
        expect(help).toHaveAccessibleDescription(HOW);
    });

    it('lo que solo explica también abre con un toque; un botón que hace algo, no', async () => {
        const user = userEvent.setup();
        const { onDelete } = page();
        await tap(user, screen.getByText('Acepta WhatsApp'));
        expect(await screen.findByRole('tooltip')).toHaveTextContent('Quedó registrado el 3 de mayo');
        await tap(user, screen.getByText('Otra parte de la pantalla'));
        await waitFor(() => expect(tip()).toBeNull());

        await tap(user, screen.getByRole('button', { name: 'Borrar' }));
        expect(onDelete).toHaveBeenCalledTimes(1);
        await new Promise((r) => setTimeout(r, 300));
        expect(tip()).toBeNull();
    });

    it('no sale sola cuando el foco vuelve a un botón sin que se use el teclado', async () => {
        page();
        const button = screen.getByRole('button', { name: 'Borrar' });
        const matches = vi.spyOn(button, 'matches').mockImplementation((selector) => selector !== ':focus-visible');
        act(() => button.focus());
        await new Promise((r) => setTimeout(r, 300));
        expect(tip()).toBeNull();
        matches.mockRestore();
        act(() => button.blur());
        // Con el teclado, sí.
        await userEvent.setup().tab();
        expect(await screen.findByRole('tooltip')).toBeInTheDocument();
    });
});
