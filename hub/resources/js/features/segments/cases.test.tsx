import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { isComplete } from './ast';
import { BuilderContext } from './builder/context';
import { AddConditionMenu, GroupEditor } from './builder/GroupEditor';
import { summarize } from './humanize';
import type { Condition, Group, SegmentOptions } from './types';

/* Grupos por casos (0.94.0): «Tiene un caso abierto» y «Abrió un caso en los últimos N días». Se ofrecen solo si el negocio usa los casos. */

const t = i18n.t.bind(i18n);

const options: SegmentOptions = {
    attributes: [{ key: 'city', type: 'string', operators: ['in'], values: null }],
    purchase_fields: [],
    predictions: [],
    custom_attributes: [],
    events: [],
    event_columns: [],
    rfm_segments: [],
    values: { city: [], region_code: [], country: [], payment_method: [], brand: [], hdyhau: [] },
    segments: [],
    message_actions: [],
    message_channels: [],
    engagement_days: 90,
    flows: [],
    campaigns: [],
    lead_fields: [],
    service_fields: [],
    loyalty_fields: [],
    loyalty_tiers: [],
    cases: true,
    case_fields: [
        { key: 'has_open', type: 'bool', operators: ['is_true', 'is_false'], values: null },
        { key: 'opened_at', type: 'date', operators: ['within_last_days'], values: null },
    ],
};

function Builder({ cases, initial = [], readOnly = false }: { cases: boolean; initial?: Condition[]; readOnly?: boolean }) {
    const [root, setRoot] = useState<Group>({ op: 'and', conditions: initial });
    return (
        <BuilderContext.Provider value={{ ws: 'ws_1', options: { ...options, cases }, readOnly, errors: {}, currency: 'COP', locale: 'es-CO' }}>
            <GroupEditor group={root} path={[]} root={root} setRoot={setRoot} />
            <output data-testid="ast">{JSON.stringify(root.conditions)}</output>
        </BuilderContext.Provider>
    );
}

const ast = () => (JSON.parse(screen.getByTestId('ast').textContent) as Condition[])[0] as Condition;
const open = () => fireEvent.keyDown(screen.getByRole('button', { name: 'Agregar condición' }), { key: 'Enter' });

describe('grupos por casos', () => {
    beforeEach(() => void i18n.changeLanguage('es-CO'));
    afterEach(cleanup);

    it('se eligen en el constructor: si tiene uno abierto, o si abrió uno en los últimos días', () => {
        render(<Builder cases />);
        open();
        const item = screen.getByRole('menuitem', { name: /^Casos/ });
        expect(item).toHaveTextContent('Tiene un caso abierto o abrió uno hace poco');
        fireEvent.click(item);
        expect(ast()).toEqual({ type: 'case', field: 'has_open', operator: 'is_true' });
        expect(isComplete(ast())).toBe(true);
        fireEvent.change(screen.getByRole('combobox', { name: 'Operador' }), { target: { value: 'is_false' } });
        expect(ast()).toMatchObject({ operator: 'is_false' });

        const field = screen.getByRole('combobox', { name: 'Campo' });
        expect([...field.querySelectorAll('option')].map((o) => o.textContent)).toEqual(['Tiene un caso abierto', 'Abrió un caso']);
        fireEvent.change(field, { target: { value: 'opened_at' } });
        expect(ast()).toEqual({ type: 'case', field: 'opened_at', operator: 'within_last_days', value: 30 });
        fireEvent.change(screen.getByLabelText('Días'), { target: { value: '15' } });
        expect(ast()).toMatchObject({ value: 15 });
        expect(isComplete({ type: 'case', field: 'opened_at', operator: 'within_last_days' })).toBe(false);
    });

    it('a quien no usa los casos no se le ofrecen, pero un grupo que ya los tenga se entiende', () => {
        render(<Builder cases={false} />);
        open();
        expect(screen.queryByRole('menuitem', { name: /^Casos/ })).toBeNull();
        expect(screen.getByRole('menuitem', { name: /^Perfil/ })).toBeInTheDocument();
        cleanup();
        // El que armó la IA con «los que tienen un reclamo sin resolver».
        render(<Builder cases={false} initial={[{ type: 'case', field: 'has_open', operator: 'is_true' }]} />);
        expect(screen.getByText('Casos')).toBeInTheDocument();
        expect(screen.getByRole('combobox', { name: 'Campo' })).toHaveDisplayValue('Tiene un caso abierto');
    });

    it('se dicen en palabras: en la lista, en su detalle y en la condición de una automatización', () => {
        const say = (field: string, operator: string, value?: number) => summarize(t, { op: 'and', conditions: [{ type: 'case', field, operator, value }] });
        expect(say('has_open', 'is_true')).toBe('Tiene un caso abierto');
        expect(say('has_open', 'is_false')).toBe('No tiene un caso abierto');
        expect(say('opened_at', 'within_last_days', 30)).toBe('Abrió un caso en los últimos 30 días');
        expect(say('opened_at', 'within_last_days', 1)).toBe('Abrió un caso en el último día');
    });

    it('«Agregar condición» fuera del constructor de grupos sigue la misma regla', () => {
        render(
            <BuilderContext.Provider value={{ ws: 'ws_1', options: { ...options, cases: false }, readOnly: false, errors: {}, currency: 'COP', locale: 'es-CO', types: ['attribute', 'case'] }}>
                <AddConditionMenu onAdd={() => undefined} />
            </BuilderContext.Provider>,
        );
        open();
        expect(screen.getAllByRole('menuitem')).toHaveLength(1);
    });
});
