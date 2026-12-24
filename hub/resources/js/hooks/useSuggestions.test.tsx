import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ProductPicker } from '@/features/recommendations/ProductPicker';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { useSuggestions } from './useSuggestions';

/*
 * Un campo con su lista de opciones debajo se usa sin mouse (0.84.0): flechas, Enter y Escape, y el lector de pantalla dice la
 * resaltada. Antes no se podía elegir un producto con el teclado: al salir del campo la lista se cerraba.
 */

const cities = ['Bogotá', 'Bucaramanga', 'Buga'];

function City({ onPick, ready, free, first, onEnter }: { onPick: (city: string) => void; ready?: boolean; free?: boolean; first?: number; onEnter?: () => void }) {
    const [q, setQ] = useState('');
    const found = cities.filter((c) => c.toLowerCase().startsWith(q.toLowerCase()));
    const pick = (i: number) => {
        const city = found[i];
        if (city !== undefined) onPick(city);
    };
    const list = useSuggestions({ count: found.length, onPick: pick, ready, free, first });
    return (
        <>
            <input
                aria-label="Ciudad"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                {...list.field}
                onKeyDown={(e) => {
                    list.field.onKeyDown(e);
                    if (e.key === 'Enter' && !e.defaultPrevented) onEnter?.();
                }}
            />
            {list.open ? (
                <ul {...list.list} aria-label="Ciudades">
                    {found.map((c, i) => (
                        <li key={c} {...list.option(i)}>
                            {c}
                        </li>
                    ))}
                </ul>
            ) : null}
        </>
    );
}

const field = () => screen.getByRole('combobox', { name: 'Ciudad' });
/** Lo que oye quien usa un lector: la opción que el campo dice que está resaltada. */
const spoken = (input = field()) => document.getElementById(input.getAttribute('aria-activedescendant') ?? '')?.textContent ?? null;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('useSuggestions', () => {
    it('las flechas pasan de una opción a otra sin salir del campo, y Enter elige la resaltada', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        render(<City onPick={pick} />);
        expect(field()).toHaveAttribute('aria-expanded', 'false');
        await user.tab();
        expect(field()).toHaveAttribute('aria-expanded', 'true');
        expect(field()).toHaveAttribute('aria-controls', screen.getByRole('listbox').id);
        expect(spoken()).toBe('Bogotá');
        await user.keyboard('{ArrowDown}{ArrowDown}{ArrowDown}');
        expect(spoken()).toBe('Buga');
        await user.keyboard('{ArrowUp}');
        expect(field()).toHaveFocus();
        expect(screen.getByRole('option', { selected: true })).toHaveTextContent('Bucaramanga');
        await user.keyboard('{Enter}');
        expect(pick).toHaveBeenCalledWith('Bucaramanga');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
    });

    it('al escribir se resalta la primera de las que quedan; sin ninguna, Enter no elige', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        render(<City onPick={pick} />);
        await user.tab();
        await user.keyboard('{ArrowDown}{ArrowDown}');
        await user.keyboard('bu');
        expect(spoken()).toBe('Bucaramanga');
        await user.keyboard('x{Enter}');
        expect(spoken()).toBeNull();
        expect(pick).not.toHaveBeenCalled();
    });

    it('Escape cierra la lista y no el diálogo donde está; la flecha la vuelve a abrir', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const close = vi.fn();
        render(
            <Dialog open onOpenChange={close}>
                <DialogContent aria-describedby={undefined}>
                    <DialogTitle>Nuevo premio</DialogTitle>
                    <City onPick={() => undefined} />
                </DialogContent>
            </Dialog>,
        );
        await user.click(field());
        expect(screen.getByRole('listbox')).toBeInTheDocument();
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(close).not.toHaveBeenCalled();
        await user.keyboard('{ArrowDown}');
        expect(screen.getByRole('listbox')).toBeInTheDocument();
        await user.keyboard('{Escape}{Escape}');
        expect(close).toHaveBeenCalledTimes(1);
    });

    it('si todavía no hay nada que mostrar, Escape cierra el diálogo a la primera', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const close = vi.fn();
        render(
            <Dialog open onOpenChange={close}>
                <DialogContent aria-describedby={undefined}>
                    <DialogTitle>Nuevo chat</DialogTitle>
                    <City ready={false} onPick={() => undefined} />
                </DialogContent>
            </Dialog>,
        );
        await user.click(field());
        expect(field()).toHaveAttribute('aria-expanded', 'false');
        await user.keyboard('{Escape}');
        expect(close).toHaveBeenCalledTimes(1);
    });

    it('con el mouse o el dedo también se elige, sin que el campo pierda el foco', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        render(<City onPick={pick} />);
        await user.click(field());
        await user.click(screen.getByRole('option', { name: 'Buga' }));
        expect(pick).toHaveBeenCalledWith('Buga');
        expect(field()).toHaveFocus();
    });
});

describe('un campo donde también vale lo que se escriba (`free`)', () => {
    it('no se abre al llegar ni resalta nada: Enter es del campo hasta que se usan las flechas', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        const enter = vi.fn();
        render(<City free onPick={pick} onEnter={enter} />);
        await user.tab();
        expect(field()).toHaveAttribute('aria-expanded', 'false');
        await user.keyboard('bu');
        expect(screen.getAllByRole('option')).toHaveLength(2);
        expect(spoken()).toBeNull();
        await user.keyboard('{Enter}');
        expect(enter).toHaveBeenCalledTimes(1);
        expect(pick).not.toHaveBeenCalled();
        await user.keyboard('{ArrowDown}');
        expect(spoken()).toBe('Bucaramanga');
        // Hacia arriba vuelve al campo: otra vez no hay ninguna resaltada.
        await user.keyboard('{ArrowUp}');
        expect(spoken()).toBeNull();
        await user.keyboard('{ArrowDown}{ArrowDown}{Enter}');
        expect(pick).toHaveBeenCalledWith('Buga');
        expect(enter).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
    });

    it('con `first` llega con esa resaltada: Enter la elige, y subiendo se vuelve a lo escrito', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        const enter = vi.fn();
        render(<City free first={0} onPick={pick} onEnter={enter} />);
        await user.tab();
        expect(field()).toHaveAttribute('aria-expanded', 'false');
        await user.keyboard('bu');
        expect(spoken()).toBe('Bucaramanga');
        await user.keyboard('{ArrowUp}');
        expect(spoken()).toBeNull();
        await user.keyboard('{Enter}');
        expect(enter).toHaveBeenCalledTimes(1);
        expect(pick).not.toHaveBeenCalled();
        // Al seguir escribiendo se vuelve a resaltar la primera.
        await user.keyboard('g{Enter}');
        expect(pick).toHaveBeenCalledWith('Buga');
    });
});

describe('buscar un producto con el teclado', () => {
    const workspace = { id: 'ws_1', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: [] } as unknown as Workspace;
    const wrap = (node: ReactNode) => (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as unknown as Me }}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>
    );
    beforeEach(() => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [
                { id: 11, name: 'Café Huila', in_stock: true, sold_90d: 4 },
                { id: 12, name: 'Café Nariño', in_stock: true, sold_90d: 2 },
            ],
        });
    });

    it('se elige con las flechas y Enter, y el lector dice cuál es', async () => {
        const user = userEvent.setup();
        const change = vi.fn();
        render(wrap(<ProductPicker site="site_1" value={null} onChange={change} label="Producto" />));
        await user.tab();
        await user.keyboard('caf');
        await waitFor(() => expect(screen.getAllByRole('option')).toHaveLength(2));
        const input = screen.getByRole('combobox', { name: 'Producto' });
        await waitFor(() => expect(spoken(input)).toContain('Café Huila'));
        await user.keyboard('{ArrowDown}');
        expect(spoken(input)).toContain('Café Nariño');
        // Una opción no lleva otro control adentro.
        expect(document.querySelector('[role="option"] button')).toBeNull();
        await user.keyboard('{Enter}');
        expect(change).toHaveBeenCalledWith(expect.objectContaining({ id: 12 }));
    });
});

const sources = import.meta.glob<string>(['../features/**/*.tsx', '../components/**/*.tsx', '!**/*.test.*'], { query: '?raw', import: 'default', eager: true });

describe('en todo el panel', () => {
    it('un campo con lista escrito a mano dice cuál opción está resaltada', () => {
        const silent = Object.entries(sources).filter(([, code]) => /\srole="combobox"/.test(code) && !code.includes('aria-activedescendant'));
        expect(silent.map(([path]) => path.replace('../', ''))).toEqual([]);
    });

    it('una lista de botones no se anuncia como una lista de opciones (que promete las flechas)', () => {
        const wrong = Object.entries(sources).filter(([, code]) => /<(?:button|a|Link)\b[^>]*?\srole="option"/s.test(code) || /role="option"[^>]*>\s*<(?:button|a)\b(?![^>]*tabIndex=\{-1\})/s.test(code));
        expect(wrong.map(([path]) => path.replace('../', ''))).toEqual([]);
    });
});
