import { create } from 'zustand';
import type { NoticeGroup, NoticeLogRow } from './api';

/*
 * Centro de avisos (lote 0.4.0, docs/avisos.md): si la campana está abierta y lógica pura de las secciones «Avisos».
 * Este archivo lo importa el marco de la app (la barra lateral): sin textos de un módulo aquí.
 */

interface NoticeCenterState {
    open: boolean;
    /** La pestaña que se ve: los avisos o «Mis avisos» (la bandeja abre directo en «Mis avisos», 0.9.0). */
    tab: 'inbox' | 'preferences';
    /** Con qué avisos se abre «Mis avisos»; null, desde el principio. */
    at: NoticeGroup | null;
    setOpen: (open: boolean) => void;
    setTab: (tab: 'inbox' | 'preferences') => void;
    openPreferences: () => void;
    /** «Mis avisos» en el resumen de la mañana: lo que pide «Cambiar la hora o apagarlo» de ese correo (0.89.0). */
    openSummary: () => void;
}

export const useNoticeCenter = create<NoticeCenterState>((set) => ({
    open: false,
    tab: 'inbox',
    at: null,
    setOpen: (open) => set(open ? { open } : { open, tab: 'inbox', at: null }),
    setTab: (tab) => set({ tab }),
    openPreferences: () => set({ open: true, tab: 'preferences', at: null }),
    openSummary: () => set({ open: true, tab: 'preferences', at: 'daily_summary' }),
}));

/** Lo que dice el globo de la campana: nada sin avisos, el número hasta 9 y «9+» después. */
export function unreadBadge(count: number | null | undefined): string | null {
    if (count === null || count === undefined || count <= 0) return null;
    return count > 9 ? '9+' : String(count);
}

/** Las horas de un recordatorio de cita («reminder_48» → 48): cada negocio elige las suyas (0.78.0). */
export function reminderHours(event: string): number | null {
    const match = /^reminder_(\d+)$/.exec(event);
    return match ? Number(match[1]) : null;
}

export type NoticeTone = 'success' | 'info' | 'warning' | 'destructive';

/** El color del estado de un aviso: salió, en camino, aplazado o no salió. */
export function noticeTone(status: NoticeLogRow['status']): NoticeTone {
    switch (status) {
        case 'sent':
            return 'success';
        case 'queued':
            return 'info';
        case 'deferred':
        case 'skipped':
            return 'warning';
        default:
            return 'destructive';
    }
}

/**
 * Dónde se arregla un aviso que no salió (ruta dentro del espacio de trabajo), o null si no hay nada que hacer en el
 * panel (p. ej. el cliente no dejó su WhatsApp). `platformAdmin`: el correo de la plataforma solo lo arregla quien la
 * administra.
 */
export function reasonFix(reason: string | null, channel: NoticeLogRow['channel'], platformAdmin: boolean): string | null {
    switch (reason) {
        case 'no_whatsapp_channel':
            return 'conexiones?tarjeta=whatsapp';
        case 'no_whatsapp_template':
            return 'agenda?pestana=pagina';
        case 'no_email':
            return 'agenda?pestana=pagina';
        case 'channel_unavailable':
            return channel === 'whatsapp' ? 'conexiones?tarjeta=whatsapp' : 'conexiones?tarjeta=email';
        case 'plan_no_platform_email':
            return 'facturacion';
        case 'platform_mail_off':
        case 'platform_mail':
            return platformAdmin ? 'plataforma?pestana=ajustes&seccion=mail' : null;
        case 'no_phone':
            return null;
        default:
            return null;
    }
}

/** Los renglones de la sección «Avisos» separados: al cliente y al equipo, en orden. */
export function splitByAudience(rows: NoticeLogRow[]): { customer: NoticeLogRow[]; team: NoticeLogRow[] } {
    return { customer: rows.filter((r) => r.audience === 'customer'), team: rows.filter((r) => r.audience === 'team') };
}

/** ¿El cliente ya lo sabe? Algún aviso que salió o está en camino, o la confirmación que vio en el chat (0.80.0). */
export function customerReached(rows: NoticeLogRow[]): boolean {
    return rows.some((r) => r.audience === 'customer' && (r.status === 'sent' || r.status === 'queued'));
}
