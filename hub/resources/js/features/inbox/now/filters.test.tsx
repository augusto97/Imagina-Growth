import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { inboxQualityFilter } from '@/features/agent/quality';
import i18n from '@/lib/i18n';
import { type ListFilters, listQuery } from '../api';
import { chosen, narrowed, narrowedBesidesSearch, withoutFigure } from '../calm';
import { FigureChips } from './FigureChips';

/* La lista de chats que abre una cifra de «Ahora» (0.88.0): dice qué está filtrando y se quita con un toque. */

const base: ListFilters = { view: 'all', status: 'open', q: '', label: '', intent: '', channel: '' };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('los filtros de una cifra', () => {
    it('van en la consulta con los nombres del hub', () => {
        expect(listQuery({ ...base, view: 'needs_person', sort: 'waiting', waited: 15, assignee: 'usr_1', assigneeName: 'Laura Gómez' })).toBe('?view=needs_person&status=open&sort=waiting&assignee=usr_1&waited=15');
        expect(listQuery({ ...base, assignee: 'none', ai_alone: true })).toBe('?status=open&assignee=none&ai_alone=1');
        expect(listQuery(base)).toBe('?status=open');
    });

    it('recortan la lista: vacía ofrece quitarlos', () => {
        for (const patch of [{ assignee: 'usr_1' }, { waited: 15 }, { ai_alone: true }]) {
            expect(narrowed({ ...base, ...patch })).toBe(true);
            expect(narrowedBesidesSearch({ ...base, ...patch, q: 'ana' })).toBe(true);
        }
        expect(narrowed(base)).toBe(false);
    });

    it('elegir otra vista u otro estado los quita, para no buscar un chat en una lista recortada sin saberlo', () => {
        const late: ListFilters = { ...base, view: 'needs_person', sort: 'waiting', waited: 15, assignee: 'usr_1', assigneeName: 'Laura' };
        expect(chosen(late, { view: 'all' })).toEqual({ ...base, sort: 'waiting', assignee: 'usr_1', assigneeName: 'Laura' });
        expect(chosen(late, { view: 'needs_person' })).toEqual({ ...base, view: 'needs_person', sort: 'waiting', assignee: 'usr_1', assigneeName: 'Laura' });
        // «Mías» y «Sin asignar» ya dicen de quién son.
        expect(chosen(late, { view: 'mine' })).toEqual({ ...base, view: 'mine', sort: 'waiting' });
        expect(chosen({ ...base, assignee: 'none' }, { view: 'unassigned' })).toEqual({ ...base, view: 'unassigned' });
        expect(chosen({ ...base, ai_alone: true }, { status: 'closed' })).toEqual({ ...base, status: 'closed' });
        // Otro equipo en «Filtros»: el nombre de la cola ya no es ese.
        expect(chosen({ ...base, assignee: 'none', team: 'itm_1', teamName: 'Ventas' }, { team: 'itm_2' })).toEqual({ ...base, assignee: 'none', team: 'itm_2' });
        // Lo demás no los toca.
        expect(chosen(late, { channel: 'whatsapp' })).toEqual({ ...late, channel: 'whatsapp' });
        expect(chosen(late, { unread: true })).toEqual({ ...late, unread: true });
    });
});

describe('«Ver todos los que esperan»', () => {
    it('son todos, no los de la persona o la cola que se estaba mirando', () => {
        const waiting = { view: 'needs_person', status: 'open' } as const;
        expect(chosen(withoutFigure({ ...base, assignee: 'usr_1', assigneeName: 'Laura' }), waiting)).toEqual({ ...base, view: 'needs_person' });
        expect(withoutFigure({ ...base, view: 'needs_person', assignee: 'none', team: 'itm_1', teamName: 'Ventas', waited: 15, ai_alone: true })).toEqual({ ...base, view: 'needs_person' });
        // Lo que se eligió en «Filtros» se queda.
        expect(withoutFigure({ ...base, team: 'itm_1', channel: 'web', label: 'vip' })).toEqual({ ...base, team: 'itm_1', channel: 'web', label: 'vip' });
    });
});

describe('los que se ven encima de la lista', () => {
    function Harness({ start, onChange }: { start: ListFilters; onChange: (f: ListFilters) => void }) {
        const [filters, setFilters] = useState(start);
        return (
            <FigureChips
                filters={filters}
                onChange={(patch) => {
                    const next = { ...filters, ...patch };
                    setFilters(next);
                    onChange(next);
                }}
            />
        );
    }

    it('dicen qué lista es y cada uno se quita', async () => {
        const user = userEvent.setup();
        const change = vi.fn();
        render(<Harness start={{ ...base, view: 'needs_person', waited: 60, assignee: 'usr_1', assigneeName: 'Laura Gómez' }} onChange={change} />);
        expect(screen.getByText('Chats de Laura Gómez')).toBeInTheDocument();
        expect(screen.getByText('Esperan hace más de 1 hora')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Quitar el filtro «Chats de Laura Gómez»' }));
        expect(screen.queryByText('Chats de Laura Gómez')).toBeNull();
        expect(change.mock.lastCall?.[0]).toMatchObject({ view: 'needs_person', waited: 60, assignee: undefined, assigneeName: undefined });
        await user.click(screen.getByRole('button', { name: 'Quitar el filtro «Esperan hace más de 1 hora»' }));
        expect(change.mock.lastCall?.[0]).toMatchObject({ view: 'needs_person', waited: undefined });
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('la cola de un equipo es una sola cosa: se quita entera', async () => {
        const user = userEvent.setup();
        const change = vi.fn();
        render(<Harness start={{ ...base, view: 'needs_person', assignee: 'none', team: 'itm_1', teamName: 'Ventas' }} onChange={change} />);
        expect(screen.queryByText('Sin asignar')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Quitar el filtro «En la cola de Ventas»' }));
        expect(listQuery(change.mock.lastCall?.[0] as ListFilters)).toBe('?view=needs_person&status=open');
    });

    it('los que nadie tiene y los de la IA; sin ninguno, nada', () => {
        const { rerender, container } = render(<FigureChips filters={{ ...base, assignee: 'none' }} onChange={() => undefined} />);
        expect(screen.getByText('Sin asignar')).toBeInTheDocument();
        rerender(<FigureChips filters={{ ...base, ai_alone: true }} onChange={() => undefined} />);
        expect(screen.getByText('La IA los atiende sola')).toBeInTheDocument();
        rerender(<FigureChips filters={base} onChange={() => undefined} />);
        expect(container).toBeEmptyDOMElement();
    });
});

describe('los enlaces de los avisos', () => {
    it('«Te pasaron 3 chats de Laura» abre los míos', () => {
        expect(inboxQualityFilter(new URLSearchParams('vista=mios'))).toEqual({ view: 'mine' });
    });
});
