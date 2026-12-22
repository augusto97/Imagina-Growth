import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { AlertsDot } from './PlatformPage';

/* El punto rojo de «Instalación» (0.77.0): copias, colas u Horizon con un problema, también para un lector de pantalla. */

afterEach(cleanup);

describe('El punto rojo de Instalación', () => {
    it('aparece con un problema y lo dice con palabras', () => {
        render(<AlertsDot alerts={[{ key: 'backups', reason: 'old', title: 'No hay copias de seguridad recientes', detail: 'x', tab: 'backups' }, { key: 'queues', reason: 'stuck', title: 'Las colas están atascadas', detail: 'x', tab: 'doctor' }]} />);
        expect(screen.getByText('No hay copias de seguridad recientes. Las colas están atascadas')).toBeTruthy();
    });

    it('sin problemas, o con un hub anterior, no hay punto', () => {
        expect(render(<AlertsDot alerts={[]} />).container.innerHTML).toBe('');
        cleanup();
        expect(render(<AlertsDot alerts={undefined} />).container.innerHTML).toBe('');
    });
});
