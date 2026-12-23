import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { loadTexts } from '@/lib/i18n';
import { DeadlineField, deadlineProblem, MetaLimitNotice } from './SendLimits';
import { MessageIssues } from './TemplateIssues';

beforeAll(async () => {
    await loadTexts(['campaigns']);
});
afterEach(cleanup);

describe('hasta cuándo sale una campaña', () => {
    const now = new Date('2026-12-04T15:00:00Z');
    it('la hora límite tiene que ser en el futuro y después del envío', () => {
        expect(deadlineProblem('2026-12-04T23:00:00.000Z', null, true, now)).toBeNull();
        expect(deadlineProblem('2026-12-04T14:00:00.000Z', null, true, now)).toBe('past');
        expect(deadlineProblem('2026-12-05T14:00:00.000Z', '2026-12-05T15:00:00.000Z', true, now)).toBe('before');
        expect(deadlineProblem(null, null, false, now)).toBe('empty');
    });

    it('la fecha solo se pide si se marca la casilla', () => {
        const toggle = vi.fn();
        const { rerender } = render(<DeadlineField enabled={false} onToggle={toggle} wall="" onChange={() => undefined} problem={null} />);
        expect(screen.queryByLabelText('No enviar después de')).toBeNull();
        fireEvent.click(screen.getByRole('checkbox'));
        expect(toggle).toHaveBeenCalledWith(true);
        rerender(<DeadlineField enabled onToggle={toggle} wall="2026-12-05T10:00" onChange={() => undefined} problem="before" />);
        expect(screen.getByLabelText('No enviar después de')).toBeTruthy();
        expect(screen.getByText('Tiene que ser después de la hora de envío.')).toBeTruthy();
    });
});

describe('el límite diario de Meta en la revisión', () => {
    it('propone repartirla y deja volver a enviarla de una vez', () => {
        const change = vi.fn();
        const limit = { limit: 1000, recipients: 2500, per_day: 900, days: 3, spread: false };
        const { rerender } = render(<MetaLimitNotice limit={limit} locale="es-CO" saving={false} onChange={change} />);
        expect(screen.getByText(/Meta solo te deja escribirle a 1\.000/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Repartir en 3 días' }));
        expect(change).toHaveBeenLastCalledWith(900);
        rerender(<MetaLimitNotice limit={{ ...limit, spread: true }} locale="es-CO" saving={false} onChange={change} />);
        fireEvent.click(screen.getByRole('button', { name: 'Enviarla de una vez' }));
        expect(change).toHaveBeenLastCalledWith(null);
    });
});

describe('un mensaje al que le falta algo', () => {
    it('dice qué y lleva a corregirlo en su versión', () => {
        const fix = vi.fn();
        render(<MessageIssues issues={[{ variant: 'B', code: 'subject_missing', message: 'Falta el asunto.' }]} onFix={fix} />);
        expect(screen.getByRole('alert').textContent).toContain('Falta el asunto.');
        fireEvent.click(screen.getByRole('button', { name: 'Corregir el mensaje' }));
        expect(fix).toHaveBeenCalledWith('B');
    });
});
