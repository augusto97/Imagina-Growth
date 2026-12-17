import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { api } from '@/lib/api';

/**
 * Sesiones activas (0.34.0, revisión de módulos A14, modulos.md M01): las sesiones abiertas de la persona en Seguridad,
 * con cerrar una o todas las demás. Lógica pura y hooks; la tarjeta está en `SessionsCard.tsx`.
 */

export type DeviceType = 'desktop' | 'mobile' | 'tablet';

export interface UserSessionRow {
    id: string;
    device_type: DeviceType;
    os: string;
    browser: string;
    ip_hint: string | null;
    created_at: string;
    last_seen_at: string;
    current: boolean;
}

export const sessionsKey = ['me', 'sessions'] as const;

export function useSessions() {
    return useQuery({ queryKey: sessionsKey, queryFn: ({ signal }) => api.get<{ sessions: UserSessionRow[] }>('/api/me/sessions', signal) });
}

export function useCloseSession() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ closed: number }>(`/api/me/sessions/${encodeURIComponent(id)}`),
        onSuccess: () => qc.invalidateQueries({ queryKey: sessionsKey }),
    });
}

export function useCloseOtherSessions() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ closed: number; apps?: number }>('/api/me/sessions/close-others'),
        onSuccess: () => qc.invalidateQueries({ queryKey: sessionsKey }),
    });
}

/** «Chrome en Windows»; sin datos, «Un navegador en un equipo». */
export function deviceName(t: TFunction, s: Pick<UserSessionRow, 'browser' | 'os'>): string {
    const browser = s.browser !== '' && s.browser !== 'Otro' ? s.browser : t('security.sessions.someBrowser');
    const os = s.os !== '' && s.os !== 'Otro' ? s.os : t('security.sessions.someDevice');
    return t('security.sessions.device', { browser, os });
}

/** La sesión de este equipo primero y después la más reciente. */
export function sortSessions(rows: UserSessionRow[]): UserSessionRow[] {
    return [...rows].sort((a, b) => (a.current === b.current ? b.last_seen_at.localeCompare(a.last_seen_at) : a.current ? -1 : 1));
}

/** Las que se pueden cerrar desde aquí (todas menos la de este equipo). */
export function othersOf(rows: UserSessionRow[]): UserSessionRow[] {
    return rows.filter((s) => !s.current);
}
