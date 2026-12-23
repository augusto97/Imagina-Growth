import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import { Button } from './button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from './dialog';
import { Field } from './field';
import { Input } from './input';
import { Label } from './label';
import { FieldError } from './misc';
import { Switch } from './switch';

afterEach(cleanup);

const user = () => userEvent.setup({ pointerEventsCheck: 0 });
const box = (name: string) => screen.getByRole('textbox', { name });

/** El formulario de siempre en el panel: etiqueta, campo y error, sin nada más escrito a mano. */
function Person({ save = () => undefined, server, form = true }: { save?: () => void; server?: string; form?: boolean }) {
    const [name, setName] = useState('');
    const [city, setCity] = useState('');
    const [tried, setTried] = useState(false);
    const submit = () => {
        setTried(true);
        if (name !== '' && city !== '') save();
    };
    const fields = (
        <>
            <div>
                <Label htmlFor="p-name">Nombre</Label>
                <Input id="p-name" value={name} onChange={(e) => setName(e.target.value)} />
                <FieldError message={tried && name === '' ? 'Escribe el nombre' : undefined} />
            </div>
            <div>
                <Label htmlFor="p-city">Ciudad</Label>
                <Input id="p-city" value={city} aria-describedby="p-city-help" onChange={(e) => setCity(e.target.value)} />
                <p id="p-city-help">Donde vive</p>
                <FieldError message={tried && city === '' ? 'Escribe la ciudad' : undefined} />
            </div>
            <FieldError message={server} />
        </>
    );
    return form ? (
        <form
            noValidate
            onSubmit={(e) => {
                e.preventDefault();
                submit();
            }}
        >
            {fields}
            <Button type="submit">Guardar</Button>
        </form>
    ) : (
        <div>
            {fields}
            <Button type="button" onClick={submit}>
                Guardar
            </Button>
        </div>
    );
}

describe('FieldError se une a su campo', () => {
    it('al guardar, marca cada campo, lo une a su error y lleva el foco al primero que falla', async () => {
        render(<Person />);
        await user().click(screen.getByRole('button', { name: 'Guardar' }));
        expect(box('Nombre')).toHaveFocus();
        expect(box('Nombre')).toBeInvalid();
        expect(box('Nombre')).toHaveAccessibleDescription('Escribe el nombre');
        // La ayuda que ya tenía sigue ahí, después del error.
        expect(box('Ciudad')).toHaveAccessibleDescription('Escribe la ciudad Donde vive');
    });

    it('también si la pantalla guarda con un botón, sin formulario', async () => {
        render(<Person form={false} />);
        await user().click(screen.getByRole('button', { name: 'Guardar' }));
        expect(box('Nombre')).toHaveFocus();
    });

    it('al corregirlo, el campo deja de estar marcado y el foco sigue donde se escribe', async () => {
        render(<Person />);
        const u = user();
        await u.click(screen.getByRole('button', { name: 'Guardar' }));
        await u.keyboard('Ana');
        expect(box('Nombre')).toHaveFocus();
        expect(box('Nombre')).toBeValid();
        expect(box('Nombre')).not.toHaveAttribute('aria-describedby');
        expect(box('Ciudad')).toBeInvalid();
    });

    it('guardar otra vez sin corregir vuelve a llevar al que falta', async () => {
        render(<Person />);
        const u = user();
        await u.type(box('Nombre'), 'Ana');
        await u.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(box('Ciudad')).toHaveFocus();
        await u.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(box('Ciudad')).toHaveFocus());
    });

    it('con Enter en el mismo campo que falta, el foco ya está ahí: el lector lo dice', async () => {
        render(<Person />);
        const u = user();
        await u.click(box('Nombre'));
        await u.keyboard('{Enter}');
        expect(box('Nombre')).toHaveFocus();
        expect(screen.getByText('Escribe el nombre')).toHaveAttribute('role', 'alert');
    });

    it('un error que llega del servidor para todo el formulario se dice y no culpa al último campo', () => {
        render(<Person server="No se pudo guardar. Intenta de nuevo." />);
        expect(screen.getByRole('alert')).toHaveTextContent('No se pudo guardar');
        expect(box('Ciudad')).toBeValid();
    });

    it('no le quita el foco a quien está escribiendo en otro campo', async () => {
        const { rerender } = render(<Late />);
        const u = user();
        await u.click(screen.getByRole('button', { name: 'Revisar' }));
        await u.type(box('Nota'), 'hola');
        rerender(<Late error="Ese enlace no existe" />);
        expect(box('Nota')).toHaveFocus();
        expect(box('Enlace')).toBeInvalid();
        expect(screen.getByText('Ese enlace no existe')).toHaveAttribute('role', 'alert');
    });

    it('la respuesta del servidor llega después: el foco va al campo aunque el botón se haya desactivado', async () => {
        const { rerender } = render(<Late />);
        await user().click(screen.getByRole('button', { name: 'Revisar' }));
        rerender(<Late busy />);
        (document.activeElement as HTMLElement | null)?.blur();
        rerender(<Late error="Ese enlace no existe" />);
        await waitFor(() => expect(box('Enlace')).toHaveFocus());
    });

    it('cambiar un interruptor no mueve el foco, aunque aparezca un error', async () => {
        render(<Toggle />);
        await user().click(screen.getByRole('switch', { name: 'Descuento' }));
        expect(screen.getByRole('switch', { name: 'Descuento' })).toHaveFocus();
        expect(box('Valor')).toBeInvalid();
    });

    it('una fila que se acaba de agregar no se lleva el foco', async () => {
        render(<Rows />);
        await user().click(screen.getByRole('button', { name: 'Agregar' }));
        expect(screen.getByRole('button', { name: 'Agregar' })).toHaveFocus();
    });

    it('un error detrás de un diálogo no le quita el foco al diálogo', async () => {
        const { rerender } = render(<Behind />);
        await user().click(screen.getByRole('button', { name: 'Confirmar' }));
        rerender(<Behind error="Ese enlace no existe" />);
        expect(screen.getByRole('button', { name: 'Confirmar' })).toHaveFocus();
    });

    it('con `htmlFor` habla de los campos que se le digan', () => {
        render(
            <div>
                <Label htmlFor="r-phone">WhatsApp</Label>
                <Input id="r-phone" />
                <Label htmlFor="r-mail">Correo</Label>
                <Input id="r-mail" />
                <FieldError message="Escribe el WhatsApp o el correo" htmlFor="r-phone r-mail" />
            </div>,
        );
        expect(box('WhatsApp')).toHaveAccessibleDescription('Escribe el WhatsApp o el correo');
        expect(box('Correo')).toBeInvalid();
    });

    it('si la pantalla ya marca el campo, no se mete', () => {
        const { rerender } = render(<Own error="Falta" />);
        expect(box('Valor')).toHaveAttribute('aria-invalid', 'true');
        rerender(<Own />);
        expect(box('Valor')).toHaveAttribute('aria-invalid', 'false');
    });
});

describe('Field', () => {
    it('une etiqueta, control, ayuda y error', () => {
        const { rerender } = render(
            <Field label="Precio" hint="En pesos" optional>
                {(field) => <Input {...field} defaultValue="" />}
            </Field>,
        );
        const price = box('Precio (opcional)');
        expect(price).toHaveAccessibleDescription('En pesos');
        expect(price).toBeValid();
        rerender(
            <Field label="Precio" hint="En pesos" error="Escribe el precio" optional>
                {(field) => <Input {...field} defaultValue="" />}
            </Field>,
        );
        expect(box('Precio (opcional)')).toHaveAccessibleDescription('Escribe el precio En pesos');
        expect(box('Precio (opcional)')).toBeInvalid();
        rerender(
            <Field label="Precio" optional>
                {(field) => <Input {...field} defaultValue="" />}
            </Field>,
        );
        expect(box('Precio (opcional)')).toBeValid();
        expect(box('Precio (opcional)')).not.toHaveAttribute('aria-describedby');
    });
});

function Late({ error, busy = false }: { error?: string; busy?: boolean }) {
    return (
        <div>
            <div>
                <Label htmlFor="l-link">Enlace</Label>
                <Input id="l-link" />
                <FieldError message={error} />
            </div>
            <div>
                <Label htmlFor="l-note">Nota</Label>
                <Input id="l-note" />
            </div>
            <button type="button" disabled={busy}>
                Revisar
            </button>
        </div>
    );
}

function Toggle() {
    const [on, setOn] = useState(false);
    return (
        <div>
            <Switch checked={on} onCheckedChange={setOn} aria-label="Descuento" />
            <div>
                <Label htmlFor="t-value">Valor</Label>
                <Input id="t-value" />
                <FieldError message={on ? 'Escribe el valor' : undefined} />
            </div>
        </div>
    );
}

function Rows() {
    const [rows, setRows] = useState<number[]>([]);
    return (
        <div>
            {rows.map((row) => (
                <div key={row}>
                    <Label htmlFor={`row-${row}`}>Opción</Label>
                    <Input id={`row-${row}`} />
                    <FieldError message="Escribe la opción" />
                </div>
            ))}
            <Button type="button" onClick={() => setRows((all) => [...all, all.length])}>
                Agregar
            </Button>
        </div>
    );
}

function Behind({ error }: { error?: string }) {
    return (
        <>
            <div>
                <Label htmlFor="b-link">Enlace</Label>
                <Input id="b-link" />
                <FieldError message={error} />
            </div>
            <Dialog open>
                <DialogContent>
                    <DialogTitle>¿Seguro?</DialogTitle>
                    <DialogDescription>Confirma</DialogDescription>
                    <Button type="button">Confirmar</Button>
                </DialogContent>
            </Dialog>
        </>
    );
}

function Own({ error }: { error?: string }) {
    return (
        <div>
            <Label htmlFor="o-value">Valor</Label>
            <Input id="o-value" aria-invalid={error !== undefined} />
            <FieldError message={error} />
        </div>
    );
}
