import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { TFunction } from 'i18next';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { SessionsCard } from './SessionsCard';
import { deviceName, othersOf, sessionsKey, sortSessions, type UserSessionRow } from './sessions';

/*
 * Sesiones abiertas (0.34.0, revisión de módulos A14, modulos.md M01): Seguridad lista dónde está abierta la cuenta y
 * cierra una o todas las demás, siempre con confirmación; la de este equipo no tiene «Cerrar».
 */

function row(over: Partial<UserSessionRow>): UserSessionRow {
    return {
        id: 'uss_1',
        device_type: 'desktop',
        os: 'Windows',
        browser: 'Chrome',
        ip_hint: '190.85.x.x',
        created_at: '2027-01-10T15:00:00Z',
        last_seen_at: '2027-01-12T15:00:00Z',
        current: false,
        ...over,
    };
}

const t = ((key: string, opts?: Record<string, unknown>) =>
    key === 'security.sessions.device' ? `${String(opts?.browser)} en ${String(opts?.os)}` : key) as unknown as TFunction;

function renderCard(sessions: UserSessionRow[]) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(sessionsKey, { sessions });
    render(
        <QueryClientProvider client={client}>
            <SessionsCard />
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('reglas de las sesiones', () => {
    it('nombra el equipo y cubre lo que no se sabe', () => {
        expect(deviceName(t, { browser: 'Safari', os: 'iOS' })).toBe('Safari en iOS');
        expect(deviceName(t, { browser: 'Otro', os: '' })).toBe('security.sessions.someBrowser en security.sessions.someDevice');
    });

    it('pone primero la de este equipo y deja fuera de «las demás» a esa', () => {
        const rows = [row({ id: 'a', last_seen_at: '2027-01-11T10:00:00Z' }), row({ id: 'b', current: true, last_seen_at: '2027-01-10T10:00:00Z' }), row({ id: 'c' })];
        expect(sortSessions(rows).map((r) => r.id)).toEqual(['b', 'c', 'a']);
        expect(othersOf(rows).map((r) => r.id)).toEqual(['a', 'c']);
    });
});

describe('tarjeta de sesiones abiertas', () => {
    it('muestra cada equipo sin la IP completa y no ofrece cerrar la de este equipo', () => {
        renderCard([row({ id: 'uss_me', current: true }), row({ id: 'uss_cel', device_type: 'mobile', os: 'Android', ip_hint: '181.49.x.x' })]);

        expect(screen.getByText('Este equipo')).toBeTruthy();
        expect(screen.getByText('Chrome en Android')).toBeTruthy();
        expect(screen.getByText(/Red 181\.49\.x\.x/)).toBeTruthy();
        expect(screen.getAllByRole('button', { name: /^Cerrar la sesión de/ })).toHaveLength(1);
        // Con una sola sesión más no hace falta «Cerrar las demás».
        expect(screen.queryByRole('button', { name: 'Cerrar las demás sesiones' })).toBeNull();
    });

    it('«hace 2 minutos» sigue corriendo con la pantalla abierta (0.84.0)', () => {
        vi.useFakeTimers();
        try {
            vi.setSystemTime(new Date('2027-01-12T15:02:00Z'));
            renderCard([row({ id: 'uss_me', current: true }), row({ id: 'uss_cel', os: 'Android' })]);
            expect(screen.getByText(/hace 2 minutos/)).toBeTruthy();
            act(() => void vi.advanceTimersByTime(180_000));
            expect(screen.getByText(/hace 5 minutos/)).toBeTruthy();
        } finally {
            cleanup();
            vi.useRealTimers();
        }
    });

    it('con muchas sesiones muestra las últimas y «Ver las 6 sesiones» abre el resto (0.84.0)', async () => {
        renderCard([row({ id: 'uss_me', current: true }), ...['a', 'b', 'c', 'd', 'e'].map((id) => row({ id: `uss_${id}` }))]);
        expect(screen.getAllByRole('listitem')).toHaveLength(3);
        await userEvent.click(screen.getByRole('button', { name: 'Ver las 6 sesiones' }));
        expect(screen.getAllByRole('listitem')).toHaveLength(6);
        expect(screen.queryByRole('button', { name: 'Ver las 6 sesiones' })).toBeNull();
    });

    function inDialog(name: string): HTMLElement {
        const [button] = within(screen.getByRole('alertdialog')).getAllByRole('button', { name });
        if (!button) throw new Error(`Falta el botón ${name}`);
        return button;
    }

    it('cierra una sesión solo después de confirmar', async () => {
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ closed: 1 });
        vi.spyOn(api, 'get').mockResolvedValue({ sessions: [] });
        renderCard([row({ id: 'uss_me', current: true }), row({ id: 'uss_cel', os: 'Android' })]);

        await userEvent.click(screen.getByRole('button', { name: 'Cerrar la sesión de Chrome en Android' }));
        expect(del).not.toHaveBeenCalled();
        expect(screen.getByText('¿Cerrar esta sesión?')).toBeTruthy();
        // En el diálogo, el primero es el botón de confirmar; el último, la X.
        await userEvent.click(inDialog('Cerrar'));

        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/me/sessions/uss_cel'));
    });

    it('cierra todas las demás con una confirmación que dice cuántas', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ closed: 2 });
        vi.spyOn(api, 'get').mockResolvedValue({ sessions: [] });
        renderCard([row({ id: 'uss_me', current: true }), row({ id: 'uss_a' }), row({ id: 'uss_b', os: 'iOS', browser: 'Safari' })]);

        await userEvent.click(screen.getByRole('button', { name: 'Cerrar las demás sesiones' }));
        expect(screen.getByText('¿Cerrar las otras 2 sesiones?')).toBeTruthy();
        await userEvent.click(inDialog('Cerrar las demás sesiones'));

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/me/sessions/close-others'));
    });

    it('dice cuántas aplicaciones conectadas también se desconectaron (0.67.0, A19)', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ closed: 1, apps: 2 });
        vi.spyOn(api, 'get').mockResolvedValue({ sessions: [] });
        renderCard([row({ id: 'uss_me', current: true }), row({ id: 'uss_a' }), row({ id: 'uss_b', os: 'iOS', browser: 'Safari' })]);

        await userEvent.click(screen.getByRole('button', { name: 'Cerrar las demás sesiones' }));
        await userEvent.click(inDialog('Cerrar las demás sesiones'));

        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('También desconectamos 2 aplicaciones conectadas a tu cuenta'));
    });
});
