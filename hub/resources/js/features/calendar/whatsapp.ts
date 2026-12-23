import type { TFunction } from 'i18next';
import type { CalendarMoment, DateWhatsApp } from './types';

/*
 * El WhatsApp propio de cada fecha comercial grande (0.85.0, modulos.md M10), en palabras: en qué va, a cuáles les falta y cuántas revisa
 * Meta. Lógica pura con pruebas en whatsapp.test.ts; la pintan DateWhatsApp.tsx y PrepareWhatsAppDialog.tsx.
 */

/** Una fecha que tiene su propio WhatsApp. */
export type OwnDate = CalendarMoment & { whatsapp: DateWhatsApp };

/** Las que tienen uno propio y todavía no tienen su campaña: con ella, el mensaje ya se eligió. */
function open(moments: CalendarMoment[]): OwnDate[] {
    return moments.filter((m): m is OwnDate => m.whatsapp != null && m.campaign_id === null);
}

/** Una por plantilla, la primera que llega: la prima de junio y la de diciembre comparten la suya. */
function onePerTemplate(dates: OwnDate[]): OwnDate[] {
    const seen = new Set<string>();
    return dates.filter((m) => !seen.has(m.whatsapp.template_key) && seen.add(m.whatsapp.template_key));
}

/** Las fechas a las que les falta su WhatsApp, en el orden en que llegan. */
export function datesToPrepare(moments: CalendarMoment[]): OwnDate[] {
    return onePerTemplate(open(moments).filter((m) => m.whatsapp.status === 'missing'));
}

/** Cuántos está revisando Meta. */
export function waitingForMeta(moments: CalendarMoment[]): number {
    return onePerTemplate(open(moments).filter((m) => m.whatsapp.status === 'review')).length;
}

export interface DateLine {
    tone: 'muted' | 'warning' | 'danger' | 'success';
    text: string;
    /** Lo que se puede hacer: prepararlo, corregir el texto que Meta rechazó o ver la plantilla. */
    action: 'prepare' | 'fix' | 'open' | null;
}

/** En qué va el WhatsApp de una fecha. `meanwhile`: también con qué mensaje saldría su campaña si se crea hoy. */
export function dateWhatsAppLine(t: TFunction, moment: CalendarMoment, meanwhile = false): DateLine | null {
    const [date] = open([moment]);
    if (!date) return null;
    const { status, reason } = date.whatsapp;
    if (status === 'approved') return { tone: 'success', text: t('campaigns.dateWa.approved'), action: null };
    const line: DateLine = {
        missing: { tone: 'muted' as const, text: t('campaigns.dateWa.missing'), action: 'prepare' as const },
        review: { tone: 'warning' as const, text: t('campaigns.dateWa.review'), action: null },
        rejected: { tone: 'danger' as const, text: reason === null ? t('campaigns.dateWa.rejectedNoReason') : t('campaigns.dateWa.rejected', { reason }), action: 'fix' as const },
        paused: { tone: 'warning' as const, text: t('campaigns.dateWa.paused'), action: 'open' as const },
    }[status];
    return meanwhile && date.campaign.template_name ? { ...line, text: `${line.text} ${t('campaigns.dateWa.meanwhile', { name: date.campaign.template_name })}` } : line;
}
