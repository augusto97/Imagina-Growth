import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import { FilterTabs, Tabs, TabsContent, TabsList, TabsTrigger } from './tabs';

/* Unas pestañas llevan a su panel; las que filtran una lista son botones que se marcan (0.84.0). */

afterEach(cleanup);

function Filter() {
    const [value, setValue] = useState('open');
    return (
        <FilterTabs
            label="Estado"
            value={value}
            onChange={setValue}
            options={[
                { value: 'open', label: 'Abiertas' },
                { value: 'done', label: 'Hechas', count: 3 },
            ]}
        />
    );
}

describe('filtrar una lista con la forma de unas pestañas', () => {
    it('son botones en un grupo con nombre: dicen cuál está puesto y no prometen un panel', async () => {
        render(<Filter />);
        expect(screen.queryByRole('tab')).toBeNull();
        expect(screen.getByRole('group', { name: 'Estado' })).toBeInTheDocument();
        const open = screen.getByRole('button', { name: 'Abiertas' });
        const done = screen.getByRole('button', { name: /Hechas/ });
        expect(open).toHaveAttribute('aria-pressed', 'true');
        expect(done).toHaveAttribute('aria-pressed', 'false');
        expect(done).toHaveTextContent('3');
        await userEvent.click(done);
        expect(done).toHaveAttribute('aria-pressed', 'true');
        expect(open).toHaveAttribute('aria-pressed', 'false');
    });

    it('con el teclado se llega a cada una y se elige con Enter o espacio', async () => {
        render(<Filter />);
        await userEvent.tab();
        expect(screen.getByRole('button', { name: 'Abiertas' })).toHaveFocus();
        await userEvent.tab();
        expect(screen.getByRole('button', { name: /Hechas/ })).toHaveFocus();
        await userEvent.keyboard('{Enter}');
        expect(screen.getByRole('button', { name: /Hechas/ })).toHaveAttribute('aria-pressed', 'true');
    });
});

describe('pestañas con panel', () => {
    it('cada una apunta a un panel que existe', () => {
        render(
            <Tabs defaultValue="a">
                <TabsList aria-label="Partes">
                    <TabsTrigger value="a">Uno</TabsTrigger>
                    <TabsTrigger value="b">Dos</TabsTrigger>
                </TabsList>
                <TabsContent value="a">Primero</TabsContent>
                <TabsContent value="b">Segundo</TabsContent>
            </Tabs>,
        );
        for (const tab of screen.getAllByRole('tab')) {
            expect(document.getElementById(tab.getAttribute('aria-controls') ?? '')).not.toBeNull();
        }
    });

    it('el panel recibe el teclado y se nota: no quita la marca de foco', () => {
        render(
            <Tabs defaultValue="a">
                <TabsList aria-label="Partes">
                    <TabsTrigger value="a">Uno</TabsTrigger>
                </TabsList>
                <TabsContent value="a">Primero</TabsContent>
            </Tabs>,
        );
        const panel = screen.getByRole('tabpanel');
        expect(panel).toHaveAttribute('tabindex', '0');
        expect(panel.className).not.toContain('outline-none');
    });
});
