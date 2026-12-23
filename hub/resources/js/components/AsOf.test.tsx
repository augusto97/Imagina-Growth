import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { AsOf } from './AsOf';

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
const show = (node: React.ReactNode) => render(<WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>{node}</WorkspaceContext.Provider>);

describe('AsOf: de cuándo es lo que se ve (0.84.0, M2)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-23T14:00:00Z'));
    });
    afterEach(() => {
        cleanup();
        vi.useRealTimers();
    });

    it('dice el día y la hora del negocio', () => {
        show(<AsOf at="2026-12-23T02:30:00+00:00" />);
        const line = screen.getByText(/^Cifras al 22 de dic, 9:30/);
        expect(line.closest('[data-late]')).toBeNull();
    });

    it('lo que se calcula de noche avisa si pasan más de 36 horas, y dice que se repite solo', () => {
        const { rerender } = show(<AsOf at="2026-12-22T03:00:00+00:00" nightly />);
        expect(screen.queryByText(/no salió/)).toBeNull(); // 35 horas: es la de anoche
        rerender(
            <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                <AsOf at="2026-12-21T02:30:00+00:00" nightly />
            </WorkspaceContext.Provider>,
        );
        expect(screen.getByText(/Cifras al 20 de dic, 9:30.*La actualización de anoche no salió; se repite sola\./)).toHaveAttribute('data-late');
        // Una fecha de la base, sin zona, también es UTC.
        rerender(
            <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                <AsOf at="2026-12-21 02:30:00" nightly of="review" />
            </WorkspaceContext.Provider>,
        );
        expect(screen.getByText(/Última revisión: 20 de dic, 9:30/)).toBeInTheDocument();
    });

    it('sin fecha no dice nada', () => {
        const { container } = show(<AsOf at={null} nightly />);
        expect(container).toBeEmptyDOMElement();
        show(<AsOf at="no es una fecha" />);
        expect(screen.queryByText(/Cifras/)).toBeNull();
    });
});
