import { useMutation } from '@tanstack/react-query';
import type { Impersonation } from '@/api/types';
import { api } from '@/lib/api';
import { dateTimeFormat } from '@/lib/intlCache';
import type { ClientMember } from './api';

/*
 * «Entrar como esta persona» (0.68.0, modulos.md M22): quien administra la plataforma usa la cuenta de una persona de un
 * cliente para ver exactamente su menú, sus permisos y sus pantallas, y hacer ajustes. La regla está en el hub
 * (App\Domain\Platform\Support\Impersonations); aquí, las llamadas y la lógica pura de la ficha y de la franja.
 *
 * Entrar y volver cargan la página completa (`reloadTo`): así no queda en la memoria del navegador nada de la otra cuenta.
 */

/** Lo mismo que Impersonations::IDLE_MINUTES y MAX_HOURS. */
export const IMPERSONATION_IDLE_MINUTES = 30;
export const IMPERSONATION_MAX_HOURS = 2;

/** Lo que deja `lib/api.ts` cuando el hub dice que la entrada terminó: la franja lo avisa después de recargar. */
export const IMPERSONATION_ENDED_FLAG = 'igr:impersonation-ended';

export interface ImpersonateResult {
    redirect: string;
    expires_at: string;
}

/** Carga la página completa en esa ruta del panel (solo rutas propias, nunca otro sitio). */
export function reloadTo(path: string): void {
    window.location.assign(safePath(path));
}

/** Una ruta del panel: empieza con «/» y no con «//». Cualquier otra cosa va al inicio. */
export function safePath(path: string): string {
    return path.startsWith('/') && !path.startsWith('//') ? path : '/';
}

/** ¿Se ofrece «Entrar como…» para esta persona? (nunca otra persona que administra la plataforma). */
export function canImpersonate(member: Pick<ClientMember, 'can_impersonate'>): boolean {
    return member.can_impersonate === true;
}

/** El primer nombre para el botón («Entrar como Mayerli»); el correo si no hay nombre. */
export function firstName(name: string, fallback = ''): string {
    const first = name.trim().split(/\s+/)[0] ?? '';
    return first !== '' ? first : fallback;
}

/** Hasta cuándo dura como máximo la entrada (aunque haya actividad): `started_at` + `IMPERSONATION_MAX_HOURS`. */
export function impersonationEndsAt(impersonation: Pick<Impersonation, 'started_at'>): Date | null {
    const started = new Date(impersonation.started_at);
    if (Number.isNaN(started.getTime())) {
        return null;
    }
    return new Date(started.getTime() + IMPERSONATION_MAX_HOURS * 3_600_000);
}

/** «5:40 p. m.» en el idioma de la persona. */
export function clockTime(date: Date, locale = 'es-CO'): string {
    return dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit' }).format(date);
}

/** ¿El hub dijo que la entrada terminó? (401 con `reason: impersonation_ended`). */
export function isImpersonationEnded(status: number, body: unknown): boolean {
    return status === 401 && typeof body === 'object' && body !== null && (body as { reason?: unknown }).reason === 'impersonation_ended';
}

/** Lee y borra el aviso de que la entrada terminó (una sola vez después de recargar). */
export function takeEndedFlag(storage: Pick<Storage, 'getItem' | 'removeItem'> | null = safeSession()): boolean {
    if (storage === null || storage.getItem(IMPERSONATION_ENDED_FLAG) === null) {
        return false;
    }
    storage.removeItem(IMPERSONATION_ENDED_FLAG);
    return true;
}

function safeSession(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        return null;
    }
}

/** Entra como la persona con un motivo; al responder, la página se carga completa como ella. */
export function useImpersonate() {
    return useMutation({
        mutationFn: ({ user, reason, workspace }: { user: string; reason: string; workspace?: string }) =>
            api.post<ImpersonateResult>(`/api/platform/users/${encodeURIComponent(user)}/impersonate`, {
                reason: reason.trim(),
                workspace_id: workspace ?? null,
            }),
        onSuccess: (res) => reloadTo(res.redirect),
    });
}

/** «Volver a mi cuenta»: cierra la entrada y carga la página completa como quien entró (Plataforma). */
export function useLeaveImpersonation() {
    return useMutation({
        mutationFn: () => api.post<{ redirect: string }>('/api/impersonation/leave'),
        onSuccess: (res) => reloadTo(res.redirect),
    });
}
