import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import '@/lib/i18n';
import { WaitingForMetaBadge } from './WaitingForMeta';

afterEach(cleanup);

describe('automatización que espera a Meta (0.28.0, M1)', () => {
    it('no pinta nada si no espera', () => {
        const { container } = render(<WaitingForMetaBadge waiting={null} />);
        expect(container.textContent).toBe('');
    });

    it('dice que espera a Meta y que se activa sola', () => {
        render(<WaitingForMetaBadge waiting={{ since: '2026-12-01T10:00:00-05:00', reason: null }} />);
        expect(screen.getByText('Esperando a Meta')).toBeTruthy();
        expect(document.body.textContent).toContain('Se activa sola cuando los apruebe');
    });

    it('si Meta rechazó un mensaje, lo dice con el motivo en palabras', () => {
        render(<WaitingForMetaBadge waiting={{ since: '2026-12-01T10:00:00-05:00', reason: 'Meta rechazó la plantilla «Carrito abandonado».' }} />);
        expect(screen.getByText('Meta rechazó un mensaje')).toBeTruthy();
        expect(document.body.textContent).toContain('«Carrito abandonado»');
    });
});
