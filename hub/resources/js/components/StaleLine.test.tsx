import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { ApiError } from '@/lib/api';
import { STALE_RETRY_MS, StaleLine } from './StaleLine';

const NOW = new Date('2026-12-23T15:00:00');
const at = (iso: string) => new Date(iso).getTime();
type Query = Exclude<Parameters<typeof StaleLine>[0]['query'], unknown[]>;
const query = (over: Partial<Query> = {}) => ({
    isError: false,
    data: { total: 1 } as unknown,
    error: null as unknown,
    dataUpdatedAt: at('2026-12-23T09:41:00'),
    refetch: vi.fn(),
    ...over,
});
const failing = { isError: true, error: new ApiError(502, 'server_error', 'falló') };

describe('StaleLine', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(NOW);
    });
    afterEach(() => {
        cleanup();
        vi.useRealTimers();
    });

    it('no muestra nada si la consulta va bien ni si nunca hubo datos (ahí va el error)', () => {
        const { container, rerender } = render(<StaleLine query={query()} />);
        expect(container).toBeEmptyDOMElement();
        rerender(<StaleLine query={query({ ...failing, data: undefined })} />);
        expect(container).toBeEmptyDOMElement();
    });

    it('dice que se perdió la conexión y de qué hora es lo que se ve', () => {
        render(<StaleLine query={query(failing)} />);
        expect(screen.getByRole('status')).toHaveTextContent('Sin conexión, reintentando…');
        expect(screen.getByText(/^Ves lo de las 9:41/)).toBeInTheDocument();
    });

    it('con el día si lo que se ve no es de hoy', () => {
        render(<StaleLine query={query({ ...failing, dataUpdatedAt: at('2026-12-22T21:30:00') })} />);
        expect(screen.getByText(/22/)).toBeInTheDocument();
    });

    it('vuelve a pedirla cada medio minuto y se detiene al llegar', () => {
        const q = query(failing);
        const { rerender } = render(<StaleLine query={q} />);
        act(() => void vi.advanceTimersByTime(STALE_RETRY_MS));
        expect(q.refetch).toHaveBeenCalledTimes(1);
        const ok = query();
        rerender(<StaleLine query={ok} />);
        act(() => void vi.advanceTimersByTime(STALE_RETRY_MS * 2));
        expect(q.refetch).toHaveBeenCalledTimes(1);
        expect(ok.refetch).not.toHaveBeenCalled();
    });

    it('una pantalla con varias consultas avisa una sola vez, con la hora de la más vieja', () => {
        const [one, two] = [query(failing), query({ ...failing, dataUpdatedAt: at('2026-12-23T08:05:00') })];
        render(<StaleLine query={[one, two, query()]} />);
        expect(screen.getAllByRole('status')).toHaveLength(1);
        expect(screen.getByText(/^Ves lo de las 8:05/)).toBeInTheDocument();
        act(() => void vi.advanceTimersByTime(STALE_RETRY_MS));
        expect(one.refetch).toHaveBeenCalledTimes(1);
        expect(two.refetch).toHaveBeenCalledTimes(1);
    });
});
