import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { type FxMeta, FxNote, fxDate, fxNoteKey, fxRate } from './fx-note';

/* La nota de la tasa de cambio junto a un monto convertido (revisión 2026-12). */

afterEach(cleanup);

const auto: FxMeta = {
    currency: 'COP',
    fx: { rate: 4000, date: '2026-12-01', source: 'open.er-api.com', manual: false, stale: false },
    attribution_url: 'https://www.exchangerate-api.com',
};

describe('FxNote', () => {
    it('elige el texto según la tasa y la escribe como en la app', () => {
        expect(fxNoteKey(auto)).toBe('ui.fx.note');
        expect(fxNoteKey({ ...auto, fx: { ...auto.fx, manual: true } })).toBe('ui.fx.noteManual');
        expect(fxNoteKey({ ...auto, fx: { ...auto.fx, rate: null } })).toBe('ui.fx.noRate');
        expect(fxRate(4000, 'es-CO')).toBe('4.000');
        expect(fxRate(4123.456, 'es-CO')).toBe('4.123,46');
        expect(fxRate(0.91234, 'es-CO')).toBe('0,9123');
        expect(fxRate(null, 'es-CO')).toBe('');
        expect(fxDate('2026-12-01', 'es-CO')).toBe('1 de dic de 2026');
        expect(fxDate(null, 'es-CO')).toBe('');
    });

    it('cita la tasa automática con el enlace de la fuente', () => {
        render(<FxNote meta={auto} locale="es-CO" perDay />);
        expect(document.body.textContent).toMatch(/^Convertido con la tasa de cambio del 1 de dic de 2026: 1 USD = 4\.000 COP\. Cada monto usa la tasa de su día\. Tasas de Exchange Rate API$/);
        const link = screen.getByRole('link', { name: 'Tasas de Exchange Rate API' });
        expect(link.getAttribute('href')).toBe('https://www.exchangerate-api.com');
        expect(link.getAttribute('target')).toBe('_blank');
        expect(link.getAttribute('rel')).toBe('noreferrer');
        expect(document.querySelector('p')).not.toBeNull();
    });

    it('con la tasa manual no hay fuente que citar y avisa si la automática está vieja', () => {
        render(<FxNote meta={{ ...auto, fx: { ...auto.fx, manual: true }, attribution_url: null }} locale="es-CO" />);
        expect(document.body.textContent).toMatch(/^Convertido con la tasa fijada por la plataforma desde el 1 de dic de 2026: 1 USD = 4\.000 COP\.$/);
        expect(screen.queryByRole('link')).toBeNull();
        cleanup();

        render(<FxNote meta={{ ...auto, fx: { ...auto.fx, stale: true } }} locale="es-CO" />);
        expect(document.body.textContent).toContain('La tasa no se ha actualizado en los últimos días.');
    });

    it('sin tasa lo dice, sin nota no pinta nada y dentro de un texto va como span', () => {
        render(<FxNote meta={{ ...auto, fx: { ...auto.fx, rate: null, date: null } }} locale="es-CO" perDay />);
        expect(document.body.textContent).toBe('Todavía no hay tasa de cambio para COP. Tasas de Exchange Rate API');
        cleanup();

        const { container } = render(<FxNote meta={null} locale="es-CO" />);
        expect(container.innerHTML).toBe('');
        cleanup();

        render(
            <p>
                Costo <FxNote meta={auto} locale="es-CO" as="span" />
            </p>,
        );
        expect(document.querySelectorAll('p')).toHaveLength(1);
        expect(document.querySelector('p > span.igr\\:block')).not.toBeNull();
    });
});
