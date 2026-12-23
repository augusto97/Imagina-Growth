import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import { FieldGroup } from './field-group';
import { FileField } from './file-field';
import { Label } from './label';

/* Dos piezas de los formularios (0.84.0): un grupo con su título adentro y el selector de archivos con el acabado de los demás campos. */

const FILES = import.meta.glob<string>(['../../**/*.tsx', '!../../**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });

afterEach(cleanup);

describe('FieldGroup', () => {
    it('el grupo tiene nombre y apaga todo lo que lleva dentro', () => {
        render(
            <FieldGroup title="Cuando te escriban" disabled>
                <input aria-label="Crear un lead" type="checkbox" />
            </FieldGroup>,
        );
        expect(screen.getByRole('group', { name: 'Cuando te escriban' })).toBeInTheDocument();
        expect(screen.getByLabelText('Crear un lead')).toBeDisabled();
    });

    it('ningún recuadro lleva el título montado sobre su borde: eso lo hace FieldGroup', () => {
        const bad = Object.entries(FILES).flatMap(([file, code]) =>
            [...code.matchAll(/<fieldset\b([^>]*)>\s*<legend([^>]*)>/g)]
                .filter(([, box = '', legend = '']) => /igr:border(\s|")/.test(box) && !/sr-only|float-left/.test(legend))
                .map((m) => `${file.replace('../../', '')}:${code.slice(0, m.index).split('\n').length}`),
        );
        expect(bad.filter((b) => !b.startsWith('./field-group'))).toEqual([]);
    });
});

describe('FileField', () => {
    function Sample() {
        const [file, setFile] = useState<File | null>(null);
        return (
            <>
                <Label htmlFor="archivo">Lista de precios</Label>
                <FileField id="archivo" accept=".csv" file={file} onChange={setFile} />
            </>
        );
    }

    it('invita a elegir y después dice qué archivo quedó', async () => {
        const user = userEvent.setup();
        render(<Sample />);
        expect(screen.getByText('Elegir archivo…')).toBeInTheDocument();
        await user.upload(screen.getByLabelText(/Lista de precios/), new File(['a,b'], 'precios.csv', { type: 'text/csv' }));
        expect(screen.getByText('precios.csv')).toBeInTheDocument();
        expect(screen.queryByText('Elegir archivo…')).toBeNull();
    });

    it('ninguna pantalla muestra el selector del navegador, que sale en otro idioma', () => {
        const bad = Object.entries(FILES)
            .filter(([, code]) => /<Input\b[^>]*type="file"/.test(code))
            .map(([file]) => file);
        expect(bad).toEqual([]);
    });
});
