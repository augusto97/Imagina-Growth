import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { SegmentedControl } from '@/components/ui/segmented';
import { useRadioGroup } from './useRadioGroup';

/*
 * Un grupo de opciones hecho con botones se usa como uno nativo (0.84.0): una sola parada del tabulador, y flechas, Inicio y Fin.
 * Antes había once grupos que se anunciaban como «botón de opción» y las flechas no hacían nada.
 */

const places = ['Presencial', 'En línea', 'Por teléfono', 'A domicilio'];

function Places({ start = 'En línea', onPick = () => undefined, disabled = false, follow = true }: { start?: string | null; onPick?: (v: string) => void; disabled?: boolean; follow?: boolean }) {
    const [value, setValue] = useState<string | null>(start);
    const where = useRadioGroup({
        value,
        options: places,
        disabled,
        follow,
        onChange: (v) => {
            setValue(v);
            onPick(v);
        },
    });
    return (
        <>
            <button type="button">Antes</button>
            <div {...where.group} aria-label="Dónde es">
                {places.map((p) => (
                    <button key={p} {...where.option(p)}>
                        {p}
                    </button>
                ))}
            </div>
            <button type="button">Después</button>
        </>
    );
}

const radio = (name: string) => screen.getByRole('radio', { name });

afterEach(cleanup);

describe('useRadioGroup', () => {
    it('Tab entra una sola vez, a la elegida, y sale del grupo', async () => {
        const user = userEvent.setup();
        render(<Places />);
        await user.tab();
        await user.tab();
        expect(radio('En línea')).toHaveFocus();
        expect(radio('En línea')).toBeChecked();
        await user.tab();
        expect(screen.getByRole('button', { name: 'Después' })).toHaveFocus();
        await user.tab({ shift: true });
        expect(radio('En línea')).toHaveFocus();
    });

    it('sin ninguna elegida, Tab entra a la primera', async () => {
        const user = userEvent.setup();
        render(<Places start={null} />);
        await user.tab();
        await user.tab();
        expect(radio('Presencial')).toHaveFocus();
        expect(radio('Presencial')).not.toBeChecked();
        await user.keyboard(' ');
        expect(radio('Presencial')).toBeChecked();
    });

    it('las flechas, Inicio y Fin pasan de una a otra, la eligen y dan la vuelta', async () => {
        const user = userEvent.setup();
        const picked: string[] = [];
        render(<Places onPick={(v) => picked.push(v)} />);
        await user.tab();
        await user.tab();
        await user.keyboard('{ArrowRight}{ArrowDown}{ArrowRight}{ArrowLeft}{ArrowUp}{Home}{End}');
        expect(picked).toEqual(['Por teléfono', 'A domicilio', 'Presencial', 'A domicilio', 'Por teléfono', 'Presencial', 'A domicilio']);
        expect(radio('A domicilio')).toHaveFocus();
        expect(radio('A domicilio')).toBeChecked();
        // Otras teclas y los atajos del navegador (Alt + flecha: atrás) no se tocan.
        expect(fireEvent.keyDown(radio('A domicilio'), { key: 'ArrowLeft', altKey: true })).toBe(true);
        expect(fireEvent.keyDown(radio('A domicilio'), { key: 'a' })).toBe(true);
        // La flecha no desplaza la página.
        expect(fireEvent.keyDown(radio('A domicilio'), { key: 'ArrowDown' })).toBe(false);
    });

    it('si elegir hace algo más grande (pasar de paso, cerrar), las flechas solo mueven el foco y se elige con Enter o Espacio', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        render(<Places follow={false} onPick={pick} />);
        await user.tab();
        await user.tab();
        await user.keyboard('{ArrowRight}{ArrowRight}');
        expect(radio('A domicilio')).toHaveFocus();
        expect(pick).not.toHaveBeenCalled();
        // Sigue siendo una sola parada: desde ahí, Tab sale del grupo hacia los dos lados.
        await user.tab({ shift: true });
        expect(screen.getByRole('button', { name: 'Antes' })).toHaveFocus();
        await user.tab();
        expect(radio('En línea')).toHaveFocus();
        await user.keyboard('{End}{Enter}');
        expect(pick).toHaveBeenCalledWith('A domicilio');
    });

    it('un grupo que no se puede cambiar no recibe el foco ni cambia', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const pick = vi.fn();
        render(<Places disabled onPick={pick} />);
        await user.tab();
        await user.tab();
        expect(screen.getByRole('button', { name: 'Después' })).toHaveFocus();
        await user.click(radio('Presencial'));
        expect(pick).not.toHaveBeenCalled();
    });

    it('el control segmentado usa lo mismo', async () => {
        const user = userEvent.setup();
        const change = vi.fn();
        const days = ['7', '30', '90'].map((value) => ({ value, label: `${value} días` }));
        render(<SegmentedControl label="Periodo" value="30" onChange={change} options={days} />);
        await user.tab();
        expect(within(screen.getByRole('radiogroup', { name: 'Periodo' })).getByRole('radio', { name: '30 días' })).toHaveFocus();
        await user.keyboard('{End}');
        expect(change).toHaveBeenLastCalledWith('90');
        await user.keyboard('{Home}');
        expect(change).toHaveBeenLastCalledWith('7');
    });
});

const sources = import.meta.glob<string>(['../features/**/*.{ts,tsx}', '../components/**/*.{ts,tsx}', '!**/*.test.*'], { query: '?raw', import: 'default', eager: true });

describe('en todo el panel', () => {
    const files = Object.entries(sources).map(([path, code]) => ({ path: path.replace('../', ''), code }));

    it('nadie escribe un botón de opción a mano: con `useRadioGroup`, `ChoiceCard` o un <input type="radio">', () => {
        expect(files.length).toBeGreaterThan(300);
        const byHand = files.filter((f) => /\srole=(?:\{\s*)?['"]radio['"]|\brole:\s*['"]radio['"]/.test(f.code)).map((f) => f.path);
        expect(byHand).toEqual([]);
    });

    it('un role="radiogroup" escrito a mano solo agrupa opciones nativas', () => {
        // Las piezas que pintan un <input type="radio"> (`ChoiceCard`, la fila de opción de Campañas…).
        const pieces = files.filter((f) => f.code.includes('type="radio"')).flatMap((f) => [...f.code.matchAll(/export (?:const|function) ([A-Z]\w+)/g)].map((m) => m[1] ?? ''));
        const hasOption = (code: string) => code.includes('type="radio"') || pieces.some((name) => new RegExp(`<${name}\\b`).test(code));
        const empty = files.filter((f) => /\srole="radiogroup"/.test(f.code) && !hasOption(f.code)).map((f) => f.path);
        expect(empty).toEqual([]);
    });
});
