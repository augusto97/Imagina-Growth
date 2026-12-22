import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { spendDay, SpendNotes, type SpendNote } from './spend-note';

/* Por qué no hay retorno de los anuncios (0.75.0): días de gasto que faltan o sin tasa de cambio. */

afterEach(cleanup);

const meta: SpendNote = { platform: 'meta', since: `${new Date().getFullYear()}-12-12`, until: null, filling: true };
const text = (notes: SpendNote[], missingRate = false) => {
    cleanup();
    render(<SpendNotes notes={notes} missingRate={missingRate} currency="COP" locale="es-CO" />);
    return document.body.textContent;
};

describe('SpendNotes', () => {
    it('dice el día con el año solo si no es el actual', () => {
        const now = new Date('2026-12-22T12:00:00Z');
        expect(spendDay('2026-12-12', 'es-CO', now)).toBe('12 de diciembre');
        expect(spendDay('2025-12-12', 'es-CO', now)).toBe('12 de diciembre de 2025');
    });

    it('dice desde cuándo hay gasto y qué hacer en cada caso', () => {
        expect(text([meta])).toBe('Meta: gasto desde el 12 de diciembre. Estamos trayendo los días que faltan. El retorno aparece cuando terminemos.');
        expect(text([{ ...meta, filling: false }])).toBe('Meta: gasto desde el 12 de diciembre. Para ver el retorno, elige un periodo que empiece ese día o después.');
        expect(text([{ ...meta, platform: 'google', since: null, until: meta.since, filling: false }])).toBe(
            'Google Ads: gasto hasta el 12 de diciembre. Faltan días de este periodo, así que no calculamos el retorno. Revisa la conexión en Anuncios y conversiones.',
        );
        expect(text([{ ...meta, since: null }])).toContain('Meta: todavía no hay gasto. Estamos trayendo');
        expect(text([], true)).toContain('Falta la tasa de cambio de algunos días para pasar el gasto a COP.');
        expect(text([])).toBe('');
    });
});
