import type { TFunction } from 'i18next';
import type { CampaignStatus, SendMode } from '@/features/campaigns/types';
import { dateTimeFormat } from '@/lib/intlCache';
import type { ApprovalNeed, CampaignApproval } from './types';

/*
 * Cómo va la aprobación de una campaña (0.94.0) dicho igual en la lista, el calendario, el asistente y la ficha, y qué botones tocan en la
 * revisión. Solo mientras la campaña es un borrador: después manda su propio estado (programada, esperando a Meta, enviada).
 */

type Row = { status: CampaignStatus; send_mode: SendMode; approval?: CampaignApproval | null; approval_need?: ApprovalNeed | null };

export type LineTone = 'info' | 'success' | 'warning';

/** Una línea: «Esperando que Laura la apruebe». null si no se ha pedido o si la campaña ya va en camino. */
export function approvalLine(t: TFunction, c: Row): { tone: LineTone; text: string } | null {
    const a = c.approval;
    if (!a || c.status !== 'draft') return null;
    const say = (tone: LineTone, key: string) => ({ tone, text: t(`approvals.line.${key}`, { who: a.who }) });
    switch (a.status) {
        case 'waiting':
            return say('info', 'waiting');
        case 'approved':
            return a.outcome === 'held' ? say('warning', 'held') : say('success', a.outcome === null ? 'approved' : 'ready');
        case 'changes':
            return say('warning', 'changes');
        case 'outdated':
            return say('warning', 'outdated');
        case 'expired':
            return say('warning', c.send_mode === 'now' ? 'unanswered' : 'expired');
        default:
            return null;
    }
}

/** Lo mismo en pocas palabras, para el resumen del último paso del asistente. null si no hay nada que decir de la aprobación. */
export function approvalStep(t: TFunction, c: Row): string | null {
    const a = c.approval;
    if (c.status !== 'draft') return null;
    if (!a || a.status === 'cancelled') return c.approval_need === 'ask' ? t('approvals.step.toAsk') : null;
    return t(`approvals.step.${a.status === 'approved' && a.outcome === 'held' ? 'held' : a.status}`, { who: a.who });
}

/** Los botones de la revisión. `signs`: al programarla queda aprobada por quien la programa. */
export interface ReviewBar {
    schedule: boolean;
    /** `main`: es el botón principal, porque sin eso no sale. */
    ask: 'main' | 'side' | null;
    /** Ya se pidió antes: «Pedirla otra vez». */
    again: boolean;
    signs: boolean;
    approved: boolean;
}

export function reviewBar(c: Row): ReviewBar {
    const need = c.approval_need ?? null;
    const status = c.approval?.status;
    const asked = status === 'waiting' || status === 'approved';
    return { schedule: need !== 'ask', ask: asked ? null : need === 'ask' ? 'main' : 'side', again: !asked && status !== undefined, signs: need === 'sign', approved: status === 'approved' };
}

/** ¿El pedido se puede anular o quitar? Lo que ya se aprobó se queda: es la prueba. */
export function stillAsked(a: CampaignApproval | null | undefined): a is CampaignApproval {
    return !!a && a.request !== null && a.status !== 'approved' && a.status !== 'cancelled';
}

/** «jueves, 7 de enero a las 10:00 a. m.» */
export function dayAndTime(t: TFunction, iso: string, locale: string, timeZone: string): string {
    const at = new Date(iso);
    return t('approvals.at', {
        day: dateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', timeZone }).format(at),
        time: dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone }).format(at),
    });
}

export interface MonthGroup<T> {
    /** `2027-01`; vacío, los que salen apenas se aprueben. */
    key: string;
    /** «enero de 2027» */
    label: string | null;
    rows: T[];
}

/** Los borradores por el mes en que salen, en orden; al final, los que no tienen fecha. */
export function byMonth<T extends { send_at: string | null }>(rows: readonly T[], locale: string, timeZone: string): MonthGroup<T>[] {
    const groups = new Map<string, MonthGroup<T>>();
    for (const row of [...rows].sort((a, b) => (a.send_at ?? '9').localeCompare(b.send_at ?? '9'))) {
        const at = row.send_at === null ? null : new Date(row.send_at);
        const key = at === null ? '' : dateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', timeZone }).format(at);
        const group = groups.get(key) ?? { key, label: at === null ? null : dateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone }).format(at), rows: [] };
        group.rows.push(row);
        groups.set(key, group);
    }
    return [...groups.values()];
}
