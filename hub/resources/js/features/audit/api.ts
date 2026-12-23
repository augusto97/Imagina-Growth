import { useInfiniteQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { type AuditFilters, auditQuery } from './logic';

/* Registro de actividad (0.31.0, A8). Formas de hub/app/Http/Controllers/Spa/AuditLogController.php. */

export type AuditActorKind = 'user' | 'agency_support' | 'platform_support' | 'impersonation' | 'ai' | 'api' | 'system';

export interface AuditActor {
    kind: AuditActorKind;
    /** `usr_…` de una persona; null para la IA, lo automático o alguien que ya no está. */
    id: string | null;
    name: string;
}

export interface AuditChange {
    field: string;
    label: string;
    before: string;
    after: string;
}

/** Qué se tocó (0.84.0): una cosa del negocio con su nombre, alguien del equipo o, de un cliente, solo dónde verlo. */
export interface AuditSubject {
    name: string | null;
    /** La pantalla donde se abre, dentro del negocio; null si ya no existe o no tiene pantalla propia. */
    path: string | null;
    kind: 'thing' | 'team' | 'client' | 'chat';
}

export interface AuditEntry {
    id: number;
    action: string;
    /** Qué hizo, en palabras (el texto sale del hub: lang/es/audit.php). */
    label: string;
    group: string;
    group_label: string;
    actor: AuditActor;
    subject: AuditSubject | null;
    changes: AuditChange[];
    more_changes: number;
    details: { label: string; value: string }[];
    created_at: string | null;
}

export interface AuditPerson {
    id: string;
    name: string;
    /** `platform_support`: entró como soporte de la plataforma (0.44.0). */
    kind: 'user' | 'agency_support' | 'platform_support';
}

export interface AuditMeta {
    people: AuditPerson[];
    machines: { id: string; name: string }[];
    types: { key: string; label: string }[];
    can_export: boolean;
    export_max: number;
}

export interface AuditPage {
    data: AuditEntry[];
    next_cursor: string | null;
    meta: AuditMeta;
}

export const auditKeys = {
    all: (ws: string) => ['ws', ws, 'audit'] as const,
    list: (ws: string, filters: AuditFilters) => ['ws', ws, 'audit', filters] as const,
};

export function useAuditLog(ws: string, filters: AuditFilters) {
    return useInfiniteQuery({
        queryKey: auditKeys.list(ws, filters),
        initialPageParam: null as string | null,
        queryFn: ({ pageParam, signal }) => {
            const query = auditQuery(filters, pageParam);
            return api.get<AuditPage>(`${wsPath(ws)}/audit-logs${query !== '' ? `?${query}` : ''}`, signal);
        },
        getNextPageParam: (last) => last.next_cursor,
    });
}

/** La descarga en CSV con los mismos filtros (un enlace: la sesión va en la cookie). */
export function auditExportUrl(ws: string, filters: AuditFilters): string {
    const query = auditQuery(filters, null);
    return `${wsPath(ws)}/audit-logs/export${query !== '' ? `?${query}` : ''}`;
}
