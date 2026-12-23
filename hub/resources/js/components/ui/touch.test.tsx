import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { Button } from './button';
import { Chip } from './chip';
import { Checkbox, Input, Select, Textarea } from './input';
import { SegmentedControl } from './segmented';
import { Switch } from './switch';
import { TOUCH_LINE } from './touch';

/* 40 px para el dedo (0.84.0, U15). jsdom no mide: aquí se cuidan las clases y el tamaño real se mide en el navegador. */

afterEach(cleanup);

const TALL = 'igr:pointer-coarse:min-h-10';
const WIDE = 'igr:pointer-coarse:min-w-10';

describe('lo que se toca mide 40 px en una pantalla táctil', () => {
    it('los botones, también el que la pantalla pidió más chico', () => {
        render(
            <>
                <Button>Guardar</Button>
                <Button size="sm">Ver</Button>
                <Button size="sm" className="igr:h-7">
                    Editar
                </Button>
                <Button size="icon" aria-label="Más" />
                <Button size="icon" className="igr:size-7" aria-label="Mover" />
                <Button size="sm" className="igr:size-8 igr:px-0" aria-label="Atajos" />
            </>,
        );
        for (const button of screen.getAllByRole('button')) expect(button).toHaveClass(TALL);
        for (const name of ['Más', 'Mover', 'Atajos']) expect(screen.getByRole('button', { name })).toHaveClass(WIDE);
        // Con texto manda su ancho: con un mínimo propio se encogía al lado de un párrafo largo y el texto se salía.
        for (const name of ['Guardar', 'Ver', 'Editar']) expect(screen.getByRole('button', { name })).not.toHaveClass(WIDE);
        // Con mouse nada cambia.
        expect(screen.getByRole('button', { name: 'Editar' })).toHaveClass('igr:h-7');
    });

    it('un botón metido en un renglón no lo separa: crece solo lo que se toca', () => {
        render(
            <>
                <Button variant="link" className="igr:h-auto igr:p-0">
                    Cambiar
                </Button>
                <Button size="sm" className="igr:h-auto igr:min-h-7 igr:py-1 igr:whitespace-normal">
                    ¿Qué dirías si preguntan por el precio?
                </Button>
            </>,
        );
        const inline = screen.getByRole('button', { name: 'Cambiar' });
        expect(inline).not.toHaveClass(TALL);
        for (const c of TOUCH_LINE.split(' ')) expect(inline).toHaveClass(c);
        // El que solo crece con su texto sí llega a 40.
        expect(screen.getByRole('button', { name: /^¿Qué dirías/ })).toHaveClass(TALL);
    });

    it('la pantalla puede decir otra cosa para el dedo', () => {
        render(<Button size="icon" className="igr:size-7 igr:pointer-coarse:min-h-8 igr:pointer-coarse:min-w-8" aria-label="Quitar" />);
        expect(screen.getByRole('button')).not.toHaveClass(TALL);
        expect(screen.getByRole('button')).not.toHaveClass(WIDE);
    });

    it('los campos y las listas, sin tocar el alto de un texto largo', () => {
        render(
            <>
                <Input aria-label="Nombre" className="igr:h-8" />
                <Select aria-label="País" />
                <Textarea aria-label="Nota" className="igr:min-h-16" />
            </>,
        );
        expect(screen.getByLabelText('Nombre')).toHaveClass(TALL);
        expect(screen.getByLabelText('País')).toHaveClass(TALL);
        expect(screen.getByLabelText('Nota')).not.toHaveClass(TALL);
    });

    it('los chips, el control segmentado, las casillas y los interruptores', () => {
        render(
            <>
                <Chip pressed={false}>Hoy</Chip>
                <SegmentedControl label="Vista" value="dia" onChange={() => undefined} options={[{ value: 'dia', label: 'Día' }]} size="sm" />
                <Checkbox aria-label="Elegir" />
                <Switch checked onCheckedChange={() => undefined} aria-label="Activo" />
                <Switch checked onCheckedChange={() => undefined} aria-label="Chico" size="sm" />
            </>,
        );
        expect(screen.getByRole('button', { name: 'Hoy' })).toHaveClass(TALL);
        // 36 px dentro de una caja de 40, y la zona llega hasta los bordes.
        expect(screen.getByRole('radio')).toHaveClass('igr:pointer-coarse:min-h-9', 'igr:pointer-coarse:after:-inset-y-0.5');
        expect(screen.getByRole('checkbox')).toHaveClass('igr:pointer-coarse:after:-inset-[13px]');
        for (const control of screen.getAllByRole('switch')) expect(control.className).toMatch(/pointer-coarse:after:-inset-y-/);
    });
});
