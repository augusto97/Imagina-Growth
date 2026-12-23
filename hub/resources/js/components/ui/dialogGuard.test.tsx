import { QueryClient, QueryClientProvider, useMutation } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act, useState, type ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { toast, useToasts } from '@/stores/toast';
import { Button } from './button';
import { ConfirmDialog } from './confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from './dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from './dropdown-menu';
import { Input } from './input';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from './sheet';
import { Toaster } from './toaster';

// Con un diálogo abierto el resto de la página no recibe clics (pointer-events: none en body): lo comprueba el navegador.
const person = () => userEvent.setup({ pointerEventsCheck: 0 });
const overlay = () => document.querySelector('.igr-overlay') as HTMLElement;
const question = () => screen.queryByRole('alertdialog', { name: '¿Cerrar sin guardar?' });
const closeX = (dialog: HTMLElement) => within(dialog).getByRole('button', { name: 'Cerrar' });

afterEach(() => {
    cleanup();
    useToasts.setState({ toasts: [] });
});

/** Un diálogo como los del panel: un botón lo abre y la pantalla decide cuándo se cierra. */
function Screen({ children, dirty, onSave, kind = 'dialog', side }: { children?: ReactNode; dirty?: boolean; onSave?: () => void; kind?: 'dialog' | 'sheet'; side?: 'right' | 'bottom' }) {
    const [open, setOpen] = useState(false);
    const [name, setName] = useState('Ana');
    const fields = children ?? (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onSave?.();
            }}
        >
            <Input aria-label="Nombre" value={name} onChange={(e) => setName(e.target.value)} />
            <button type="submit">Guardar</button>
        </form>
    );
    return (
        <>
            <button type="button" onClick={() => setOpen(true)}>
                Abrir
            </button>
            {kind === 'dialog' ? (
                <Dialog open={open} onOpenChange={setOpen}>
                    <DialogContent dirty={dirty}>
                        <DialogHeader>
                            <DialogTitle>Nueva persona</DialogTitle>
                            <DialogDescription>Los datos</DialogDescription>
                        </DialogHeader>
                        {fields}
                    </DialogContent>
                </Dialog>
            ) : (
                <Sheet open={open} onOpenChange={setOpen}>
                    <SheetContent dirty={dirty} side={side}>
                        <SheetHeader>
                            <SheetTitle>Nueva persona</SheetTitle>
                            <SheetDescription>Los datos</SheetDescription>
                        </SheetHeader>
                        <SheetBody>{fields}</SheetBody>
                    </SheetContent>
                </Sheet>
            )}
            <Toaster />
        </>
    );
}

async function openIt(user: ReturnType<typeof person>) {
    await user.click(screen.getByRole('button', { name: 'Abrir' }));
    return screen.findByRole('dialog', { name: 'Nueva persona' });
}

describe.each(['dialog', 'sheet'] as const)('%s: no bota lo que se escribió (U3)', (kind) => {
    it('tocar un aviso no lo cierra', async () => {
        const user = person();
        render(<Screen kind={kind} />);
        await openIt(user);
        act(() => void toast.error('Esa hora ya está ocupada'));

        await user.click(within(screen.getByRole('region', { name: /^Avisos/ })).getByRole('button', { name: 'Cerrar' }));

        expect(screen.queryByText('Esa hora ya está ocupada')).toBeNull();
        expect(screen.getByRole('dialog', { name: 'Nueva persona' })).toBeInTheDocument();
    });

    it('sin cambios se cierra como siempre: afuera, con la X y con Escape', async () => {
        const user = person();
        render(<Screen kind={kind} />);

        await openIt(user);
        await user.click(overlay());
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        await user.click(closeX(await openIt(user)));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        await openIt(user);
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('con un campo cambiado, tocar afuera no lo cierra', async () => {
        const user = person();
        render(<Screen kind={kind} />);
        await openIt(user);
        await user.type(screen.getByLabelText('Nombre'), ' María');

        await user.click(overlay());

        expect(screen.getByLabelText('Nombre')).toHaveValue('Ana María');
        expect(question()).toBeNull();
    });

    it('con un campo cambiado, la X y Escape preguntan; «Seguir editando» conserva lo escrito y el foco', async () => {
        const user = person();
        render(<Screen kind={kind} />);
        const dialog = await openIt(user);
        const name = screen.getByLabelText('Nombre');
        await user.type(name, ' María');

        await user.keyboard('{Escape}');
        expect(question()).not.toBeNull();
        // La respuesta que no pierde nada es la que tiene el foco.
        expect(within(question() as HTMLElement).getByRole('button', { name: 'Seguir editando' })).toHaveFocus();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(question()).toBeNull());
        expect(name).toHaveValue('Ana María');
        await waitFor(() => expect(name).toHaveFocus());

        await user.click(closeX(dialog));
        expect(question()).not.toBeNull();
        await user.click(within(question() as HTMLElement).getByRole('button', { name: 'Cerrar sin guardar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(question()).toBeNull();
        await waitFor(() => expect(screen.getByRole('button', { name: 'Abrir' })).toHaveFocus());
    });

    it('si todo quedó como estaba, no pregunta', async () => {
        const user = person();
        render(<Screen kind={kind} />);
        const dialog = await openIt(user);
        const name = screen.getByLabelText('Nombre');
        await user.type(name, 'x');
        await user.keyboard('{Backspace}');
        await user.click(closeX(dialog));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(question()).toBeNull();
    });

    it('la pantalla puede decidir: `dirty` pregunta aunque no haya campos y `dirty={false}` no pregunta nunca', async () => {
        const user = person();
        const { unmount } = render(
            <Screen kind={kind} dirty>
                <p>Hora elegida: 10:00</p>
            </Screen>,
        );
        await openIt(user);
        await user.keyboard('{Escape}');
        expect(question()).not.toBeNull();
        unmount();

        render(<Screen kind={kind} dirty={false} />);
        await openIt(user);
        await user.type(screen.getByLabelText('Nombre'), ' María');
        await user.click(overlay());
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });
});

describe('Qué cuenta como algo sin guardar', () => {
    it('un buscador, un campo de solo lectura y lo que no está en un formulario ni en un diálogo con pie no cuentan', async () => {
        const user = person();
        render(
            <Screen>
                <Input type="search" aria-label="Buscar" />
                <select aria-label="Estado" defaultValue="a">
                    <option value="a">A</option>
                    <option value="b">B</option>
                </select>
            </Screen>,
        );
        const dialog = await openIt(user);
        await user.type(screen.getByLabelText('Buscar'), 'ana');
        await user.selectOptions(screen.getByLabelText('Estado'), 'b');
        await user.click(closeX(dialog));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(question()).toBeNull();
    });

    it('sin formulario pero con pie (Cancelar y Guardar), sí: una lista, una casilla y un interruptor', async () => {
        const user = person();
        render(
            <Screen>
                <input type="checkbox" id="casa" />
                <label htmlFor="casa">Es de la casa</label>
                <DialogFooter>
                    <Button>Guardar</Button>
                </DialogFooter>
            </Screen>,
        );
        await openIt(user);
        // Desde el texto de la casilla, que es donde se toca en el celular.
        await user.click(screen.getByText('Es de la casa'));
        expect(screen.getByLabelText('Es de la casa')).toBeChecked();
        await user.keyboard('{Escape}');
        expect(question()).not.toBeNull();
    });

    it('los filtros que se aplican al momento (cajón de abajo, sin formulario) no preguntan', async () => {
        const user = person();
        render(
            <Screen kind="sheet" side="bottom">
                <Input aria-label="Ciudad" />
                <SheetFooter>
                    <Button>Ver 20 personas</Button>
                </SheetFooter>
            </Screen>,
        );
        const dialog = await openIt(user);
        await user.type(screen.getByLabelText('Ciudad'), 'Cali');
        await user.click(closeX(dialog));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('lo que ya se guardó no se pregunta aunque el cajón siga abierto', async () => {
        const user = person();
        const save = vi.fn().mockResolvedValue({ ok: true });
        function Saving() {
            const mutation = useMutation({ mutationFn: save });
            return <Screen kind="sheet" onSave={() => mutation.mutate()} />;
        }
        render(
            <QueryClientProvider client={new QueryClient()}>
                <Saving />
            </QueryClientProvider>,
        );
        const dialog = await openIt(user);
        await user.type(screen.getByLabelText('Nombre'), ' María');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(save).toHaveBeenCalled());
        await act(() => Promise.resolve());

        // Con otro cambio después de guardar, vuelve a preguntar.
        await user.type(screen.getByLabelText('Nombre'), ' P');
        await user.keyboard('{Escape}');
        expect(question()).not.toBeNull();
        await user.click(within(question() as HTMLElement).getByRole('button', { name: 'Seguir editando' }));
        await user.click(screen.getByLabelText('Nombre'));
        await user.keyboard('{Backspace}{Backspace}');

        await user.click(closeX(dialog));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('si guardar falla, lo escrito sigue sin guardar', async () => {
        const user = person();
        const save = vi.fn().mockRejectedValue(new Error('no'));
        function Saving() {
            const mutation = useMutation({ mutationFn: save });
            return <Screen onSave={() => mutation.mutate()} />;
        }
        render(
            <QueryClientProvider client={new QueryClient()}>
                <Saving />
            </QueryClientProvider>,
        );
        await openIt(user);
        await user.type(screen.getByLabelText('Nombre'), ' María');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(save).toHaveBeenCalled());
        await act(() => Promise.resolve());
        await user.keyboard('{Escape}');
        expect(question()).not.toBeNull();
    });

    it('en un diálogo por pasos, lo del paso anterior sigue contando', async () => {
        const user = person();
        function Steps() {
            const [step, setStep] = useState(1);
            return (
                <Screen kind="sheet">
                    {step === 1 ? <Input aria-label="Nombre del servicio" /> : <p>Paso 2</p>}
                    <SheetFooter>
                        <Button onClick={() => setStep(2)}>Siguiente</Button>
                    </SheetFooter>
                </Screen>
            );
        }
        render(<Steps />);
        await openIt(user);
        await user.type(screen.getByLabelText('Nombre del servicio'), 'Limpieza');
        await user.click(screen.getByRole('button', { name: 'Siguiente' }));
        expect(screen.getByText('Paso 2')).toBeInTheDocument();
        await user.keyboard('{Escape}');
        expect(question()).not.toBeNull();
    });

    it('«Cancelar» en una parte del cajón ya es una respuesta: no se vuelve a preguntar al cerrar', async () => {
        const user = person();
        function Inline() {
            const [editing, setEditing] = useState(true);
            return (
                <Screen kind="sheet">
                    {editing ? (
                        <form>
                            <Input aria-label="Ciudad" />
                            <button type="button" onClick={() => setEditing(false)}>
                                Cancelar
                            </button>
                        </form>
                    ) : (
                        <p>Cali</p>
                    )}
                </Screen>
            );
        }
        render(<Inline />);
        const dialog = await openIt(user);
        await user.type(screen.getByLabelText('Ciudad'), 'Bogotá');
        await user.click(screen.getByRole('button', { name: 'Cancelar' }));
        await user.click(closeX(dialog));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(question()).toBeNull();
    });

    it('una confirmación donde se escribe el nombre no pregunta', async () => {
        const user = person();
        const close = vi.fn();
        render(
            <ConfirmDialog open onOpenChange={close} title="¿Borrar a Ana?" confirmLabel="Borrar" onConfirm={() => undefined}>
                <Input aria-label="Escribe el nombre" />
            </ConfirmDialog>,
        );
        await user.type(screen.getByLabelText('Escribe el nombre'), 'Ana');
        await user.keyboard('{Escape}');
        expect(close).toHaveBeenCalledWith(false);
    });
});

describe('El foco vuelve a quien abrió el diálogo (U7)', () => {
    it.each(['dialog', 'sheet'] as const)('al botón (%s)', async (kind) => {
        const user = person();
        render(<Screen kind={kind} />);
        await openIt(user);
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        await waitFor(() => expect(screen.getByRole('button', { name: 'Abrir' })).toHaveFocus());
    });

    it('al botón del menú, si se abrió desde una de sus opciones', async () => {
        const user = person();
        function FromMenu() {
            const [open, setOpen] = useState(false);
            return (
                <>
                    <DropdownMenu>
                        <DropdownMenuTrigger>Más</DropdownMenuTrigger>
                        <DropdownMenuContent>
                            <DropdownMenuItem onSelect={() => setOpen(true)}>Borrar</DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <ConfirmDialog open={open} onOpenChange={setOpen} title="¿Borrar?" confirmLabel="Sí" onConfirm={() => setOpen(false)} />
                </>
            );
        }
        render(<FromMenu />);
        await user.click(screen.getByRole('button', { name: 'Más' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Borrar' }));
        await screen.findByRole('alertdialog', { name: '¿Borrar?' });
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        await waitFor(() => expect(screen.getByRole('button', { name: 'Más' })).toHaveFocus());
    });

    it('al contenido de la página, si lo que lo abrió ya no está (se borró esa fila)', async () => {
        const user = person();
        function Row() {
            const [open, setOpen] = useState(false);
            const [there, setThere] = useState(true);
            return (
                <main id="igr-main" tabIndex={-1}>
                    {there ? (
                        <button type="button" onClick={() => setOpen(true)}>
                            Borrar
                        </button>
                    ) : null}
                    <ConfirmDialog
                        open={open}
                        onOpenChange={setOpen}
                        title="¿Borrar?"
                        confirmLabel="Sí"
                        onConfirm={() => {
                            setThere(false);
                            setOpen(false);
                        }}
                    />
                </main>
            );
        }
        render(<Row />);
        await user.click(screen.getByRole('button', { name: 'Borrar' }));
        await user.click(await screen.findByRole('button', { name: 'Sí' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        await waitFor(() => expect(screen.getByRole('main')).toHaveFocus());
    });

    it('si un diálogo abre otro y se cierra, al cerrar el segundo vuelve a quien abrió el primero', async () => {
        const user = person();
        function Two() {
            const [step, setStep] = useState(0);
            return (
                <>
                    <button type="button" onClick={() => setStep(1)}>
                        Empezar
                    </button>
                    <ConfirmDialog open={step === 1} onOpenChange={() => setStep(0)} title="Uno" confirmLabel="Seguir" onConfirm={() => setStep(2)} />
                    <ConfirmDialog open={step === 2} onOpenChange={() => setStep(0)} title="Dos" confirmLabel="Listo" onConfirm={() => setStep(0)} />
                </>
            );
        }
        render(<Two />);
        await user.click(screen.getByRole('button', { name: 'Empezar' }));
        await user.click(await screen.findByRole('button', { name: 'Seguir' }));
        await user.click(await screen.findByRole('button', { name: 'Listo' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        await waitFor(() => expect(screen.getByRole('button', { name: 'Empezar' })).toHaveFocus());
    });
});

describe('Cabecera y pie fijos (U16)', () => {
    it('solo se desplaza el cuerpo: la cabecera y el pie se pegan a los bordes y la X queda fuera de lo que se desplaza', () => {
        render(
            <Dialog open>
                <DialogContent className="igr:max-w-2xl igr:max-sm:p-4">
                    <DialogHeader>
                        <DialogTitle>Largo</DialogTitle>
                        <DialogDescription>Mucho</DialogDescription>
                    </DialogHeader>
                    <p>Cuerpo</p>
                    <DialogFooter>
                        <Button>Guardar</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>,
        );
        const dialog = screen.getByRole('dialog');
        const scroller = dialog.querySelector('[data-igr-scroll]') as HTMLElement;
        expect(scroller).not.toBeNull();
        expect(scroller.className).toContain('igr:overflow-y-auto');
        expect(dialog.className).toContain('igr:overflow-hidden');
        // El ancho es de la caja y el relleno, de lo que se desplaza.
        expect(dialog.className).toContain('igr:max-w-2xl');
        expect(dialog.className).not.toContain('igr:max-sm:p-4');
        expect(scroller.className).toContain('igr:max-sm:p-4');
        expect(screen.getByText('Largo').parentElement?.className).toMatch(/sticky/);
        expect(screen.getByRole('button', { name: 'Guardar' }).parentElement?.className).toMatch(/sticky/);
        expect(scroller.contains(closeX(dialog))).toBe(false);
        expect(dialog.contains(closeX(dialog))).toBe(true);
    });

    it('en un cajón el cuerpo se desplaza solo y el pie queda a la vista', () => {
        render(
            <Sheet open>
                <SheetContent>
                    <SheetHeader>
                        <SheetTitle>Filtros</SheetTitle>
                        <SheetDescription>Elige</SheetDescription>
                    </SheetHeader>
                    <SheetBody>Cuerpo</SheetBody>
                    <SheetFooter>
                        <Button>Listo</Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>,
        );
        expect(screen.getByText('Cuerpo').className).toContain('igr:overflow-y-auto');
        const dialog = screen.getByRole('dialog');
        expect(dialog.querySelector('[data-igr-scroll]')?.contains(closeX(dialog))).toBe(false);
    });
});

describe('Un botón que está trabajando (U7)', () => {
    it('conserva el foco y no se puede tocar dos veces, con el mouse ni con el teclado', async () => {
        const user = person();
        const click = vi.fn();
        const submit = vi.fn((e: { preventDefault: () => void }) => e.preventDefault());
        function Form() {
            const [saving, setSaving] = useState(false);
            return (
                <form onSubmit={submit}>
                    <Input aria-label="Nombre" />
                    <Button
                        type="submit"
                        loading={saving}
                        disabled={false}
                        onClick={() => {
                            click();
                            setSaving(true);
                        }}
                    >
                        Guardar
                    </Button>
                </form>
            );
        }
        render(<Form />);
        const button = screen.getByRole('button', { name: 'Guardar' });
        button.focus();
        await user.keyboard('{Enter}');
        expect(button).toHaveAttribute('aria-busy', 'true');
        expect(button).toHaveAttribute('aria-disabled', 'true');
        expect(button).toHaveFocus();
        expect(submit).toHaveBeenCalledTimes(1);

        await user.keyboard('{Enter}');
        await user.click(button);
        await user.type(screen.getByLabelText('Nombre'), '{Enter}');
        expect(click).toHaveBeenCalledTimes(1);
        expect(submit).toHaveBeenCalledTimes(1);
    });

    it('desactivado de verdad sigue siendo `disabled`', () => {
        render(
            <Button disabled loading={false}>
                Guardar
            </Button>,
        );
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Guardar' })).not.toHaveAttribute('aria-disabled');
    });
});

describe('mientras se cierra', () => {
    // jsdom no anima: se le dice que el diálogo tiene una animación de salida, como en el navegador.
    const animated = () => {
        const real = window.getComputedStyle.bind(window);
        vi.spyOn(window, 'getComputedStyle').mockImplementation(
            (node, pseudo) =>
                new Proxy(real(node, pseudo), {
                    get: (style, key) => {
                        if (key === 'animationName') return (node as HTMLElement).dataset.state === 'closed' ? 'igr-dialog-out' : 'igr-dialog-in';
                        const value: unknown = Reflect.get(style, key);
                        return typeof value === 'function' ? (value as () => unknown).bind(style) : value;
                    },
                }),
        );
    };
    afterEach(() => vi.restoreAllMocks());

    it('conserva lo que decía: el nombre no se borra antes que el diálogo', async () => {
        animated();
        const user = person();
        function Row() {
            const [item, setItem] = useState<{ name: string } | null>(null);
            return (
                <>
                    <button type="button" onClick={() => setItem({ name: 'Make' })}>
                        Borrar
                    </button>
                    <ConfirmDialog open={item !== null} onOpenChange={(o) => !o && setItem(null)} title={`¿Borrar «${item?.name ?? ''}»?`} confirmLabel="Sí, borrar" onConfirm={() => setItem(null)} />
                </>
            );
        }
        render(<Row />);
        await user.click(screen.getByRole('button', { name: 'Borrar' }));
        await user.click(screen.getByRole('button', { name: 'Cancelar' }));
        const closing = screen.getByRole('alertdialog', { hidden: true });
        expect(closing).toHaveAttribute('data-state', 'closed');
        expect(within(closing).getByRole('heading', { hidden: true })).toHaveTextContent('¿Borrar «Make»?');
        // Al abrirlo otra vez dice lo de ahora.
        await user.click(screen.getByRole('button', { name: 'Borrar', hidden: true }));
        expect(screen.getByRole('alertdialog', { name: '¿Borrar «Make»?' })).toHaveAttribute('data-state', 'open');
    });
});
