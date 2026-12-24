import { QueryClient, QueryClientProvider, useMutation } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { useEffect, useState } from 'react';
import { createMemoryRouter, Link, Outlet, RouterProvider, useNavigate, useSearchParams } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useUnsaved } from '@/hooks/useUnsaved';
import { dropUnsaved, hasUnsaved, leaveFor } from '@/lib/unsaved';
import { UnsavedHost } from './UnsavedHost';

/* Salir de una pantalla con algo escrito pregunta antes, con la misma pregunta en todas (0.84.0). */

const user = userEvent.setup({ pointerEventsCheck: 0 });

function Editor({ request, then, within }: { request?: () => Promise<unknown>; then?: string; within?: string[] }) {
    const [saved, setSaved] = useState('Hola');
    const [text, setText] = useState('Hola');
    const [other, setOther] = useState(false);
    const [params, setParams] = useSearchParams();
    const navigate = useNavigate();
    const save = useMutation({ mutationFn: () => request?.() ?? Promise.resolve(), retry: false });
    const submit = () => {
        // Sin texto hay algo por corregir: no se envía nada.
        if (text.trim() === '') return;
        save.mutate(undefined, {
            onSuccess: () => {
                if (!then) return setSaved(text);
                dropUnsaved();
                void navigate(then);
            },
        });
    };
    useUnsaved(text !== saved, submit, { within });
    return (
        <>
            <h1>Editor</h1>
            <input aria-label="Texto" value={text} onChange={(e) => setText(e.target.value)} />
            <button type="button" onClick={submit}>
                Guardar
            </button>
            <button type="button" onClick={() => setParams({ tab: 'otra' })}>
                Otra pestaña
            </button>
            <button type="button" onClick={() => setParams({ filtro: 'x' })}>
                Filtrar
            </button>
            <button type="button" onClick={() => leaveFor(() => setOther(true))}>
                Otra persona
            </button>
            <p>pestaña: {params.get('tab') ?? 'primera'}</p>
            {other ? <p>Horario de otra persona</p> : null}
        </>
    );
}

function open(props: Parameters<typeof Editor>[0] = {}) {
    const router = createMemoryRouter(
        [
            {
                element: (
                    <>
                        <Link to="/clientes">Clientes</Link>
                        <Outlet />
                        <UnsavedHost />
                    </>
                ),
                children: [
                    { path: '/', element: <h1>Inicio</h1> },
                    { path: '/editor', element: <Editor {...props} /> },
                    { path: '/clientes', element: <h1>Lista de clientes</h1> },
                    { path: '/grupo/1', element: <h1>Detalle</h1> },
                ],
            },
        ],
        { initialEntries: ['/', '/editor'], initialIndex: 1 },
    );
    render(
        <QueryClientProvider client={new QueryClient()}>
            <RouterProvider router={router} />
        </QueryClientProvider>,
    );
    return router;
}

const write = () => user.type(screen.getByLabelText('Texto'), ' a todos');
const question = () => screen.findByRole('alertdialog', { name: 'Tienes cambios sin guardar' });

afterEach(cleanup);

describe('ir a otra pantalla con algo escrito', () => {
    it('sin cambios, pasa de una', async () => {
        open();
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        expect(await screen.findByRole('heading', { name: 'Lista de clientes' })).toBeInTheDocument();
    });

    it('con cambios pregunta: «Seguir editando» deja todo como estaba y «Salir sin guardar» sigue', async () => {
        open();
        await write();
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Seguir editando' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.getByLabelText('Texto')).toHaveValue('Hola a todos');
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Salir sin guardar' }));
        expect(await screen.findByRole('heading', { name: 'Lista de clientes' })).toBeInTheDocument();
    });

    it('el botón «Atrás» del navegador también pregunta', async () => {
        const router = open();
        await write();
        await act(() => router.navigate(-1));
        await question();
        expect(screen.getByLabelText('Texto')).toHaveValue('Hola a todos');
        await user.click(screen.getByRole('button', { name: 'Salir sin guardar' }));
        expect(await screen.findByRole('heading', { name: 'Inicio' })).toBeInTheDocument();
    });

    it('«Guardar y salir» guarda con lo mismo que el botón de la pantalla y sigue adonde iba', async () => {
        const request = vi.fn(() => Promise.resolve());
        open({ request });
        await write();
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Guardar y salir' }));
        expect(await screen.findByRole('heading', { name: 'Lista de clientes' })).toBeInTheDocument();
        expect(request).toHaveBeenCalledTimes(1);
    });

    it('si no se pudo guardar, se queda con lo escrito', async () => {
        open({ request: () => Promise.reject(new Error('sin conexión')) });
        await write();
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Guardar y salir' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.getByLabelText('Texto')).toHaveValue('Hola a todos');
        // Y sigue preguntando.
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
    });

    it('si algo falta por corregir, tampoco sale', async () => {
        const request = vi.fn(() => Promise.resolve());
        open({ request });
        await user.clear(screen.getByLabelText('Texto'));
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Guardar y salir' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.getByRole('heading', { name: 'Editor' })).toBeInTheDocument();
        expect(request).not.toHaveBeenCalled();
    });

    it('una pantalla que al guardar abre otra no cambia adonde iba la persona, ni pregunta al guardar con su botón', async () => {
        const router = open({ then: '/grupo/1' });
        await write();
        await user.click(screen.getByRole('link', { name: 'Clientes' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Guardar y salir' }));
        expect(await screen.findByRole('heading', { name: 'Lista de clientes' })).toBeInTheDocument();
        await act(() => router.navigate('/editor'));
        await write();
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByRole('heading', { name: 'Detalle' })).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

describe('formularios dentro de una pestaña', () => {
    it('cambiar de pestaña pregunta; filtrar, no', async () => {
        open({ within: ['tab'] });
        await write();
        await user.click(screen.getByRole('button', { name: 'Filtrar' }));
        expect(screen.queryByRole('alertdialog')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Otra pestaña' }));
        await question();
        expect(screen.getByText('pestaña: primera')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Salir sin guardar' }));
        expect(await screen.findByText('pestaña: otra')).toBeInTheDocument();
    });
});

describe('cambiar de cosa en la misma pantalla', () => {
    it('sin cambios sigue; con cambios pregunta, y al guardar también sigue', async () => {
        open();
        await user.click(screen.getByRole('button', { name: 'Otra persona' }));
        expect(screen.getByText('Horario de otra persona')).toBeInTheDocument();
        cleanup();
        const request = vi.fn(() => Promise.resolve());
        open({ request });
        await write();
        await user.click(screen.getByRole('button', { name: 'Otra persona' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Seguir editando' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(screen.queryByText('Horario de otra persona')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Otra persona' }));
        await question();
        await user.click(screen.getByRole('button', { name: 'Guardar y salir' }));
        expect(await screen.findByText('Horario de otra persona')).toBeInTheDocument();
        expect(request).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

describe('cerrar o recargar la pestaña del navegador', () => {
    it('una hoja que se abre encima suelta solo lo suyo: lo escrito atrás se sigue cuidando (0.92.0)', () => {
        let sheet: () => void = () => undefined;
        function Both() {
            useUnsaved(true);
            const free = useUnsaved(true);
            useEffect(() => {
                sheet = free;
            }, [free]);
            return null;
        }
        const view = render(<Both />);
        act(() => sheet());
        expect(hasUnsaved()).toBe(true);
        view.unmount();
        expect(hasUnsaved()).toBe(false);
        // Con una sola cosa escrita, soltarla deja salir.
        function Only() {
            const free = useUnsaved(true);
            useEffect(() => {
                sheet = free;
            }, [free]);
            return null;
        }
        render(<Only />);
        expect(hasUnsaved()).toBe(true);
        act(() => sheet());
        expect(hasUnsaved()).toBe(false);
    });

    it('avisa solo mientras hay cambios', async () => {
        open();
        const close = () => {
            const e = new Event('beforeunload', { cancelable: true });
            window.dispatchEvent(e);
            return e.defaultPrevented;
        };
        expect(close()).toBe(false);
        await write();
        expect(close()).toBe(true);
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(close()).toBe(false));
    });
});

describe('las pantallas que saben si hay cambios', () => {
    /** Las que no lo necesitan, con el motivo. */
    const ELSEWHERE: Record<string, string> = {
        'agent/ActionEditor.tsx': 'es un diálogo: lo cuida `DialogContent`',
        'agent/AgentParts.tsx': 'es el formulario; lo anota `AgentPage`',
        'agent/apps/ToolForm.tsx': 'va en el cajón de una app: al cerrarlo pregunta `AppSheet`, y al volver a la lista, él mismo',
        'campaigns/MessageEditor.tsx': 'es el editor; lo pregunta `MessageStep`',
        'copilot/ProposalViews.tsx': 'una propuesta dentro del chat con la IA, que se queda ahí',
        'settings/BrandKitCard.tsx': 'un solo color',
    };

    it('preguntan antes de salir', () => {
        const root = resolve(__dirname, '../../features');
        const files = (readdirSync(root, { recursive: true }) as string[]).filter((f) => f.endsWith('.tsx') && !f.includes('.test.'));
        const silent = files.filter((f) => {
            const code = readFileSync(join(root, f), 'utf8');
            return /const dirty\b|\.isDirty\b/.test(code) && !/useUnsaved\(|useBlocker\(/.test(code);
        });
        expect(silent.filter((f) => !(f in ELSEWHERE))).toEqual([]);
        // Y la lista no guarda excepciones que ya no hacen falta.
        expect(Object.keys(ELSEWHERE).filter((f) => !silent.includes(f))).toEqual([]);
    });

    it('los asistentes por pasos también: lo de los pasos de antes no se pierde sin preguntar', () => {
        const root = resolve(__dirname, '../../features');
        const files = (readdirSync(root, { recursive: true }) as string[]).filter((f) => f.endsWith('.tsx') && !f.includes('.test.'));
        const silent = files.filter((f) => {
            const code = readFileSync(join(root, f), 'utf8');
            // En un diálogo lo cuida `DialogContent` o `SheetContent`.
            return /useStepFocus[<(]/.test(code) && !/useUnsaved\(|<DialogContent|<SheetContent/.test(code);
        });
        // La verificación en dos pasos no tiene nada escrito que perder; en Consumo e Informes, el «paso» es el mes o el informe que se abre.
        // En Campañas lo guarda cada paso al cambiar (`StepGuard`), y pregunta al salir. El de las acciones del agente es solo el marco: va en el
        // cajón de `ActionStudio`, que pregunta al cerrarse y al volver a la lista. En «Traer mi embudo» cada paso se guarda al seguir y pregunta él mismo.
        // Al conectar una web solo se escribe su dirección, y queda guardada al seguir.
        expect(silent.sort()).toEqual(['agent/gallery/Wizard.tsx', 'any-web/ConnectWeb.tsx', 'any-web/PlatformStep.tsx', 'campaigns/CampaignWizardPage.tsx', 'consumption/ConsumptionPage.tsx', 'intelligence/InformesPage.tsx', 'intelligence/ReportsPage.tsx', 'leads/import/ImportRunPage.tsx', 'security/SecurityPage.tsx']);
    });
});
