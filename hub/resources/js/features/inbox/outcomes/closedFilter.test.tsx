import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { inboxKeys, type ListFilters, listQuery } from '../api';
import { activeFilterCount, chosen, narrowed, withoutFigure, withSearch } from '../calm';
import { FigureChips } from '../now/FigureChips';
import { OutcomeFilter } from './OutcomeFilter';
import type { CloseSettings } from './types';

/* La lista por cómo terminaron los chats (0.88.0): el filtro y lo que abre una cifra de Métricas. */

const base: ListFilters = { view: 'all', status: 'open', q: '', label: '', intent: '', channel: '' };
/** Lo que abre «Cotizado» de Laura en noviembre. */
const figure: ListFilters = { ...base, status: 'all', widened: true, outcome: 'quoted', outcomeName: 'Cotizado', closed_by: 'usr_1', closedByName: 'Laura Gómez', closed_from: '2026-11-01', closed_to: '2026-11-30' };

const CLOSE: CloseSettings = {
    mode: 'ask',
    outcomes: [
        { key: 'sold', name: 'Vendido', color: 'green' },
        { key: 'quoted', name: 'Cotizado', color: 'blue' },
        { key: 'resolved', name: 'Resuelto', color: 'purple' },
    ],
    archived: [
        { key: 'expensive', name: 'Muy caro', color: 'orange' },
        { key: 'unavailable', name: 'No lo tenemos', color: 'yellow' },
    ],
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('los filtros de cómo terminaron', () => {
    it('van en la consulta con los nombres del hub', () => {
        expect(listQuery(figure)).toBe('?status=all&outcome=quoted&closed_by=usr_1&closed_from=2026-11-01&closed_to=2026-11-30');
        expect(listQuery({ ...base, status: 'all', outcome: 'none' })).toBe('?status=all&outcome=none');
    });

    it('recortan la lista, y el elegido cuenta como un filtro puesto', () => {
        for (const patch of [{ outcome: 'sold' }, { closed_by: 'ai' }, { closed_from: '2026-11-01', closed_to: '2026-11-30' }]) expect(narrowed({ ...base, ...patch })).toBe(true);
        expect(activeFilterCount(figure)).toBe(1);
    });

    it('elegir uno muestra también los cerrados, y al quitarlo vuelve a las abiertas', () => {
        const picked = chosen(base, { outcome: 'quoted' });
        expect(picked).toMatchObject({ outcome: 'quoted', status: 'all', widened: true });
        // Otro resultado, otra vista: sigue igual.
        expect(chosen(picked, { outcome: 'sold' })).toMatchObject({ outcome: 'sold', status: 'all', widened: true });
        expect(chosen(picked, { view: 'mine' })).toMatchObject({ view: 'mine', outcome: 'quoted', status: 'all' });
        expect(chosen(picked, { outcome: undefined })).toMatchObject({ status: 'open' });
        expect(chosen(picked, { outcome: undefined }).widened).toBeUndefined();
        // El estado que eligió la persona se respeta.
        expect(chosen({ ...base, status: 'closed' }, { outcome: 'quoted' }).status).toBe('closed');
        expect(chosen(chosen({ ...base, status: 'closed' }, { outcome: 'quoted' }), { outcome: undefined }).status).toBe('closed');
    });

    it('con algo escrito en el buscador sigue viendo todo, y al borrarlo también si falta quitar el resultado', () => {
        const both = withSearch(chosen(base, { outcome: 'quoted' }), 'ana');
        expect(both).toMatchObject({ q: 'ana', outcome: 'quoted', status: 'all' });
        expect(withSearch(both, '')).toMatchObject({ q: '', outcome: 'quoted', status: 'all', widened: true });
        expect(chosen(both, { outcome: undefined })).toMatchObject({ q: 'ana', status: 'all', widened: true });
        expect(withSearch(chosen(both, { outcome: undefined }), '').status).toBe('open');
    });

    it('elegir otra vista u otro estado quita quién y cuándo, que solo pone una cifra', () => {
        const mine = chosen(figure, { view: 'mine' });
        expect(listQuery(mine)).toBe('?view=mine&status=all&outcome=quoted');
        // La cifra de todos los cerrados no tenía resultado: la lista vuelve a las abiertas.
        const total: ListFilters = { ...base, status: 'all', widened: true, closed_from: '2026-11-01', closed_to: '2026-11-30' };
        expect(listQuery(chosen(total, { view: 'mine' }))).toBe('?view=mine&status=open');
        expect(listQuery(chosen(total, { status: 'pending', widened: undefined }))).toBe('?status=pending');
    });

    it('«Ver todos los que esperan» los quita: uno que espera no ha terminado', () => {
        expect(listQuery({ ...withoutFigure(figure), view: 'needs_person', status: 'open' })).toBe('?view=needs_person&status=open');
        expect(withoutFigure(figure).widened).toBeUndefined();
    });
});

describe('encima de la lista', () => {
    function Harness({ start }: { start: ListFilters }) {
        const [filters, setFilters] = useState(start);
        return (
            <>
                <FigureChips filters={filters} onChange={(patch) => setFilters((f) => chosen(f, patch))} />
                <output>{listQuery(filters)}</output>
            </>
        );
    }

    it('dice cómo terminaron, quién los cerró y cuándo; cada cosa se quita con un toque', async () => {
        render(<Harness start={figure} />);
        expect(screen.getByText('Terminaron así: Cotizado')).toBeInTheDocument();
        expect(screen.getByText('Los cerró Laura Gómez')).toBeInTheDocument();
        // Mes corto y sin el año de hoy: cabe en la lista.
        expect(screen.getByText(/^Cerrados del 1 de nov\.?( de 2026)? al 30 de nov\.?( de 2026)?$/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Quitar el filtro «Los cerró Laura Gómez»' }));
        expect(screen.getByRole('status')).toHaveTextContent('?status=all&outcome=quoted&closed_from=2026-11-01&closed_to=2026-11-30');
        await userEvent.click(screen.getByRole('button', { name: 'Quitar el filtro «Terminaron así: Cotizado»' }));
        await userEvent.click(screen.getByRole('button', { name: /Quitar el filtro «Cerrados del/ }));
        expect(screen.getByRole('status')).toHaveTextContent('?status=open');
    });

    it('la IA, la inactividad y los que se cerraron sin decirlo se nombran en palabras', () => {
        const { rerender } = render(<FigureChips filters={{ ...figure, closed_by: 'ai', closedByName: undefined, outcome: 'none', outcomeName: undefined }} onChange={() => undefined} />);
        expect(screen.getByText('Los cerró la IA')).toBeInTheDocument();
        expect(screen.getByText('Sin resultado')).toBeInTheDocument();
        rerender(<FigureChips filters={{ ...figure, closed_by: 'system', closed_from: '2026-11-07', closed_to: '2026-11-07' }} onChange={() => undefined} />);
        expect(screen.getByText('Se cerraron por inactividad')).toBeInTheDocument();
        rerender(<FigureChips filters={{ ...figure, closed_by: 'flow', closed_from: '2026-11-07', closed_to: '2026-11-07' }} onChange={() => undefined} />);
        expect(screen.getByText('Los cerró una automatización')).toBeInTheDocument();
        expect(screen.getByText(/^Cerrados el 7 de nov/)).toBeInTheDocument();
    });

    it('el que se elige en «Filtros» no repite su etiqueta', () => {
        const { container } = render(<FigureChips filters={chosen(base, { outcome: 'quoted' })} onChange={() => undefined} />);
        expect(container).toBeEmptyDOMElement();
    });
});

describe('el filtro «Cómo terminó»', () => {
    const ws = { id: 'ws_1', locale: 'es-CO', abilities: [] } as unknown as Workspace;
    function show(available: string[] | undefined, value?: string) {
        const onChange = vi.fn();
        const client = new QueryClient();
        client.setQueryData(inboxKeys.settings('ws_1'), { auto_assign: false, rules: [], close: CLOSE });
        const view = render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace: ws } as never}>
                    <OutcomeFilter value={value} available={available} onChange={onChange} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        return { onChange, ...view };
    }

    it('ofrece solo los que ya tiene algún chat, y aparte los que ya no se usan', async () => {
        const { onChange } = show(['unavailable', 'quoted', 'none']);
        const select = screen.getByRole('combobox', { name: 'Cómo terminó' });
        expect([...select.querySelectorAll('option')].map((o) => o.textContent)).toEqual(['Cualquier resultado', 'Cotizado', 'Sin resultado', 'No lo tenemos']);
        expect(screen.getByRole('group', { name: 'Archivados' })).toBeInTheDocument();
        await userEvent.selectOptions(select, 'Sin resultado');
        expect(onChange).toHaveBeenLastCalledWith('none');
        await userEvent.selectOptions(select, 'Cualquier resultado');
        expect(onChange).toHaveBeenLastCalledWith(undefined);
    });

    it('sin ningún chat con resultado no aparece, salvo que ya esté puesto', () => {
        expect(show([]).container).toBeEmptyDOMElement();
        cleanup();
        expect(show(undefined).container).toBeEmptyDOMElement();
        cleanup();
        show([], 'sold');
        expect(screen.getByRole('combobox', { name: 'Cómo terminó' })).toHaveValue('sold');
    });
});
