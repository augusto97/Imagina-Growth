import type { TFunction } from 'i18next';
import { dateTimeFormat } from '@/lib/intlCache';

/*
 * En qué anda cada persona que atiende (0.88.0, docs/diseno/equipo-en-orden.md §6). La regla es `Support\TeamStatus` del hub; aquí, cómo se
 * dice en todas las pantallas: al asignar un chat, en los equipos, en Equipo y en «Ahora». Dice a qué hora dijo que volvía, nunca desde
 * cuándo está en pausa (docs/cumplimiento.md §10.10). Lógica pura, con pruebas en `teamStatus.test.ts`.
 */

export type TeamStatus = 'available' | 'pause' | 'lunch' | 'meeting' | 'off' | 'absent';

/** Lo que se puede elegir, en el orden del menú. «Ausente» lo pone la app. */
export const STATUS_CHOICES = ['available', 'pause', 'lunch', 'meeting', 'off'] as const;
export type StatusChoice = (typeof STATUS_CHOICES)[number];

/** Los que piden hasta cuándo, con los minutos que se proponen (`TeamStatus::TIMED`): con un toque basta. */
const PROPOSED: Partial<Record<TeamStatus, number>> = { pause: 15, lunch: 60, meeting: 30 };

export function proposedMinutes(status: TeamStatus | null): number | null {
    return status === null ? null : (PROPOSED[status] ?? null);
}

/** Una persona como la ve su equipo (`InboxPresence::people`). */
export interface PersonStatus {
    /** null: ya no atiende la bandeja. */
    status: TeamStatus | null;
    back_at: string | null;
    /** Puede recibir un chat ahora: «Disponible» y con la app abierta. */
    online: boolean;
}

/** Cómo se escriben las horas: el idioma y la zona del negocio, y la hora de ahora. */
export interface ClockContext {
    t: TFunction;
    locale: string;
    timeZone: string | undefined;
    now: Date;
}

/** «2:00 p. m.», en la hora del negocio. */
export function timeText(iso: string, { locale, timeZone }: Pick<ClockContext, 'locale' | 'timeZone'>): string {
    const at = new Date(iso);
    return Number.isNaN(at.getTime()) ? '' : dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone }).format(at);
}

/** «a las 2:00 p. m.», «a la 1:15 p. m.» o «mañana a las 12:10 a. m.» (como `TeamStatus::clock` del hub). */
export function clockText(iso: string, clock: ClockContext): string {
    const time = timeText(iso, clock);
    if (time === '') return '';
    const { t, locale, timeZone, now } = clock;
    const when = t(/^0?1\D/.test(time) ? 'inboxNow.clock.atOne' : 'inboxNow.clock.at', { time });
    const day = (at: Date) => dateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(at);
    const at = new Date(iso);
    const near = (days: number) => day(new Date(now.getTime() + days * 86_400_000));
    if (day(at) === near(0)) return when;
    if (day(at) === near(1)) return t('inboxNow.clock.tomorrow', { when });
    if (day(at) === near(-1)) return t('inboxNow.clock.yesterday', { when });
    return t('inboxNow.clock.date', { date: dateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', timeZone }).format(at), when });
}

/** «Disponible», «Almuerzo, vuelve a las 2:00 p. m.», «Con la app cerrada» o «Ya no atiende». */
export function statusText(person: PersonStatus, clock: ClockContext): string {
    const { t, now } = clock;
    if (person.status === null) return t('inboxNow.status.gone');
    if (person.status === 'available' && !person.online) return t('inboxNow.status.closed');
    const status = t(`inboxNow.status.${person.status}`);
    if (person.back_at === null || proposedMinutes(person.status) === null) return status;
    return t(new Date(person.back_at).getTime() > now.getTime() ? 'inboxNow.status.back' : 'inboxNow.status.wasBack', { status, when: clockText(person.back_at, clock) });
}
