import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ListChecks } from 'lucide-react';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { createRef } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { BoxFold, Fold, InlineFold } from './fold';

/* Lo plegado (0.84.0): una sola pieza con tres formas; se abre con el nombre y dice qué hay adentro sin abrirla. */

afterEach(cleanup);

const isOpen = (text: string) => screen.getByText(text).closest('details')?.open;

describe('Fold, BoxFold e InlineFold', () => {
    it('empiezan cerrados y se abren tocando su nombre', async () => {
        const user = userEvent.setup();
        render(
            <>
                <Fold label="Más detalles" hint="Lo que casi nunca hace falta">
                    <p>uno</p>
                </Fold>
                <BoxFold icon={ListChecks} label="Otras reglas" hint="Cuándo pasa el chat" aside={<span>3 activas</span>}>
                    <p>dos</p>
                </BoxFold>
                <InlineFold label="Ver el mensaje técnico">
                    <p>tres</p>
                </InlineFold>
            </>,
        );
        for (const [name, body] of [
            ['Más detalles', 'uno'],
            ['Otras reglas', 'dos'],
            ['Ver el mensaje técnico', 'tres'],
        ] as const) {
            expect(isOpen(body)).toBe(false);
            await user.click(screen.getByText(name));
            expect(isOpen(body)).toBe(true);
        }
        // Lo que se ve sin abrirla va dentro del nombre.
        expect(screen.getByText('3 activas').closest('summary')).toBeTruthy();
        expect(screen.getByText('Cuándo pasa el chat').closest('summary')).toBeTruthy();
    });

    it('pueden empezar abiertos, llevar su id y entregar el elemento para moverlo a la vista', () => {
        const ref = createRef<HTMLDetailsElement>();
        render(
            <>
                <BoxFold ref={ref} defaultOpen label="Qué revisar">
                    <p>dos</p>
                </BoxFold>
                <InlineFold id="plantillas" defaultOpen label="Plantillas">
                    <p>tres</p>
                </InlineFold>
            </>,
        );
        expect(ref.current?.open).toBe(true);
        expect(document.getElementById('plantillas')).toHaveProperty('open', true);
    });

    it('`Fold` avisa solo al abrirse, para leer de nuevo lo que muestra', async () => {
        const user = userEvent.setup();
        const onOpen = vi.fn();
        render(
            <Fold label="Qué tan rápida va" onOpen={onOpen}>
                <p>uno</p>
            </Fold>,
        );
        await user.click(screen.getByText('Qué tan rápida va'));
        await waitFor(() => expect(onOpen).toHaveBeenCalledTimes(1));
        await user.click(screen.getByText('Qué tan rápida va'));
        await waitFor(() => expect(isOpen('uno')).toBe(false));
        await new Promise((done) => setTimeout(done, 20));
        expect(onOpen).toHaveBeenCalledTimes(1);
    });
});

describe('ninguna pantalla arma a mano su plegable', () => {
    const root = resolve(__dirname, '../..');
    const walk = (dir: string): string[] =>
        readdirSync(dir).flatMap((name) => {
            const path = join(dir, name);
            if (statSync(path).isDirectory()) return walk(path);
            return /\.tsx$/.test(name) && !/\.test\.tsx$/.test(name) ? [path] : [];
        });
    const byHand = ['components', 'features', 'app']
        .flatMap((dir) => walk(join(root, dir)))
        .filter((path) => /<details\b/.test(readFileSync(path, 'utf8')))
        .map((path) => relative(root, path))
        .filter((path) => path !== 'components/ui/fold.tsx');

    it('todas usan `Fold`, `BoxFold` o `InlineFold`', () => {
        expect(byHand).toEqual([]);
    });
});
