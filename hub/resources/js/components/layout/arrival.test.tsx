import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect, useState } from 'react';
import { createMemoryRouter, Link, Outlet, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { applyPanelBrand } from '@/lib/brand';
import { setRouteName } from '@/lib/pageTitle';
import { Arrival } from './Arrival';
import { SkipLinks } from './SkipLinks';

/* Llegar a otra pantalla (0.84.0, U14): la pestaña dice cuál es, el foco va a su título y la página empieza arriba. */

const user = userEvent.setup();

/** Una pantalla que tarda: primero sin título, como mientras cargan los datos. */
let finish: () => void = () => undefined;
function Slow() {
    const [ready, setReady] = useState(false);
    useEffect(() => {
        finish = () => setReady(true);
    }, []);
    return ready ? <h1>Carlos Osorio</h1> : <button type="button">Cargando</button>;
}

function Frame() {
    return (
        <>
            <SkipLinks />
            <nav>
                <Link to="/leads">Leads</Link>
                <Link to="/persona">Persona</Link>
                <Link to="/buscar">Buscar</Link>
                <Link to="/bandeja/2">Otro chat</Link>
                <Link to="/planes#planes">Ver planes</Link>
            </nav>
            <main id="igr-main" tabIndex={-1}>
                <Outlet />
            </main>
            <Arrival />
        </>
    );
}

function open(path: string) {
    const router = createMemoryRouter(
        [
            {
                element: <Frame />,
                children: [
                    { path: '/', element: <h1>Buenos días</h1> },
                    { path: '/leads', element: <h1>Tus leads</h1> },
                    { path: '/persona', element: <Slow /> },
                    {
                        path: '/buscar',
                        element: (
                            <>
                                <h1>Personas</h1>
                                <input aria-label="Buscar a alguien" autoFocus />
                            </>
                        ),
                    },
                    { path: '/bandeja/:chat', element: <h1>Bandeja</h1> },
                    {
                        path: '/planes',
                        element: (
                            <>
                                <h1>Plan y facturación</h1>
                                <section id="planes">
                                    <h2>Los planes</h2>
                                </section>
                            </>
                        ),
                    },
                ],
            },
        ],
        { initialEntries: [path] },
    );
    render(<RouterProvider router={router} />);
    return router;
}

const brand = { key: 'platform', css: '', name: 'Imagina Growth', favicon: '/favicon.svg' };
const follow = (name: string) => user.click(screen.getByRole('link', { name }));
const title = (name: string) => screen.findByRole('heading', { level: 1, name });
const main = () => document.getElementById('igr-main') as HTMLElement;

beforeEach(() => {
    document.title = 'Imagina Growth';
    applyPanelBrand(brand);
    setRouteName(null);
});

afterEach(() => {
    cleanup();
    setRouteName(null);
});

describe('llegar a otra pantalla', () => {
    it('la pestaña dice cuál es, conserva el número de chats y el foco va a su título', async () => {
        open('/');
        await waitFor(() => expect(document.title).toBe('Buenos días · Imagina Growth'));
        // La primera pantalla no mueve el foco: el navegador empieza por el comienzo.
        expect(document.body).toHaveFocus();

        document.title = `(3) ${document.title}`;
        await follow('Leads');
        expect(await title('Tus leads')).toHaveFocus();
        expect(document.title).toBe('(3) Tus leads · Imagina Growth');
    });

    it('con el nombre del menú usa ese; en un detalle, el título de la pantalla en cuanto llega', async () => {
        open('/');
        act(() => setRouteName({ name: 'Inicio', detail: false }));
        expect(document.title).toBe('Inicio · Imagina Growth');

        await follow('Persona');
        act(() => setRouteName({ name: 'Personas', detail: true }));
        expect(document.title).toBe('Personas · Imagina Growth');
        act(() => finish());
        const name = await title('Carlos Osorio');
        await waitFor(() => expect(document.title).toBe('Carlos Osorio · Imagina Growth'));
        expect(name).toHaveFocus();
    });

    it('si la persona ya empezó a usar la pantalla, no le quita el foco', async () => {
        open('/');
        await follow('Persona');
        const loading = await screen.findByRole('button', { name: 'Cargando' });
        await user.click(loading);
        act(() => finish());
        expect(await title('Carlos Osorio')).not.toHaveFocus();
    });

    it('si la pantalla pone el foco en un campo, ahí se queda y se dice a dónde se llegó', async () => {
        open('/');
        await follow('Buscar');
        await title('Personas');
        expect(screen.getByLabelText('Buscar a alguien')).toHaveFocus();
        await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Personas'));
    });

    it('dentro de la misma pantalla (otro chat) no mueve nada', async () => {
        open('/bandeja/1');
        await title('Bandeja');
        main().scrollTop = 300;
        await follow('Otro chat');
        expect(screen.getByRole('link', { name: 'Otro chat' })).toHaveFocus();
        expect(main().scrollTop).toBe(300);
    });

    it('empieza arriba y, al volver, donde estaba', async () => {
        const router = open('/leads');
        await title('Tus leads');
        main().scrollTop = 480;
        main().dispatchEvent(new Event('scroll'));
        await follow('Buscar');
        await title('Personas');
        expect(main().scrollTop).toBe(0);
        await act(() => router.navigate(-1));
        await title('Tus leads');
        expect(main().scrollTop).toBe(480);
    });

    it('un enlace a una parte de la pantalla lleva a esa parte', async () => {
        open('/');
        await follow('Ver planes');
        expect(await screen.findByRole('heading', { name: 'Los planes' })).toHaveFocus();
    });

    it('«Saltar al contenido» es lo primero y lleva al título', async () => {
        open('/leads');
        await title('Tus leads');
        await user.tab();
        expect(screen.getByRole('link', { name: 'Saltar al contenido' })).toHaveFocus();
        await user.keyboard('{Enter}');
        expect(await title('Tus leads')).toHaveFocus();
    });
});
