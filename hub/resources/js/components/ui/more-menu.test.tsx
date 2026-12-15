import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { DropdownMenuItem } from './dropdown-menu';
import { MoreMenu } from './more-menu';

afterEach(cleanup);

describe('MoreMenu (0.59.0)', () => {
    it('es un botón con nombre que abre sus acciones', async () => {
        const user = userEvent.setup();
        const onPick = vi.fn();
        render(
            <MoreMenu label="Más acciones">
                <DropdownMenuItem onSelect={onPick}>Importar contactos</DropdownMenuItem>
            </MoreMenu>,
        );

        const button = screen.getByRole('button', { name: 'Más acciones' });
        expect(button).toHaveAttribute('title', 'Más acciones');
        expect(screen.queryByRole('menuitem', { name: 'Importar contactos' })).toBeNull();
        await user.click(button);
        await user.click(await screen.findByRole('menuitem', { name: 'Importar contactos' }));
        expect(onPick).toHaveBeenCalledTimes(1);
    });

    it('en tamaño pequeño queda del alto de los botones de una barra', () => {
        render(
            <MoreMenu label="Más acciones" size="sm">
                <DropdownMenuItem>Algo</DropdownMenuItem>
            </MoreMenu>,
        );
        expect(screen.getByRole('button', { name: 'Más acciones' }).className).toContain('igr:size-8');
    });
});
