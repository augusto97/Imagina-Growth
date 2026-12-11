import { Plus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { localTime, minutesOfDay, placeDay, slotStartUtc } from './model';
import type { Appointment, AppointmentStatus } from './types';

/** Alto de una hora en la rejilla (px). */
export const HOUR_PX = 48;

type Group = 'pending' | 'confirmed' | 'completed' | 'no_show' | 'cancelled';

const groupOf = (status: AppointmentStatus): Group => (status === 'booked' || status === 'rescheduled' ? 'pending' : status);

const BLOCK: Record<Group, string> = {
    pending: 'igr:border-l-warning igr:bg-warning/10',
    confirmed: 'igr:border-l-info igr:bg-info/10',
    completed: 'igr:border-l-success igr:bg-success/10',
    no_show: 'igr:border-l-destructive igr:bg-destructive/10',
    cancelled: 'igr:border-l-muted-foreground/40 igr:bg-muted igr:opacity-70',
};

/**
 * La agenda por horas (0.33.0, revisión de módulos K10): una columna por día (uno en la vista de día, siete en la de
 * semana) con una fila por hora. Las citas van en su hora y con su largo, lado a lado si se cruzan; tocar una hora
 * libre que no pasó crea la cita a esa hora. Sin citas, la rejilla queda vacía: no hay siete tarjetas «Sin citas».
 */
export function HourGrid({
    days,
    byDay,
    tz,
    today,
    hours,
    now,
    canBook,
    staffName,
    onSlot,
    onOpen,
    onOpenDay,
}: {
    days: string[];
    byDay: Record<string, Appointment[]>;
    tz: string;
    today: string;
    hours: { start: number; end: number };
    now: number;
    canBook: boolean;
    staffName: (id: string | null) => string | null;
    onSlot: (start: string) => void;
    onOpen: (appointment: Appointment) => void;
    onOpenDay?: (day: string) => void;
}) {
    const { t, i18n } = useTranslation();
    const rows = Array.from({ length: hours.end - hours.start }, (_, i) => hours.start + i);
    const week = days.length > 1;
    const columns = { gridTemplateColumns: `3.5rem repeat(${days.length}, minmax(0, 1fr))` };
    const fmtDay = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    const hourLabel = (h: number) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', hour: 'numeric' }).format(new Date(Date.UTC(2000, 0, 1, h)));
    const nowIso = new Date(now).toISOString();
    const nowMinutes = minutesOfDay(nowIso, tz) - hours.start * 60;

    return (
        <div className="igr:max-h-[70dvh] igr:overflow-auto igr:rounded-xl igr:border igr:bg-card" role="region" aria-label={t('agenda.calendar.grid')} tabIndex={0}>
            <div className={cn(week && 'igr:min-w-[46rem]')}>
                {week ? (
                    <div className="igr:sticky igr:top-0 igr:z-20 igr:grid igr:border-b igr:bg-card" style={columns}>
                        <span aria-hidden />
                        {days.map((d) => {
                            const n = (byDay[d] ?? []).length;
                            return (
                                <button
                                    key={d}
                                    type="button"
                                    onClick={() => onOpenDay?.(d)}
                                    aria-label={t('agenda.calendar.openDay', { day: fmtDay(d, { weekday: 'long', day: 'numeric', month: 'long' }) })}
                                    className={cn(
                                        'igr:flex igr:items-baseline igr:justify-center igr:gap-1.5 igr:border-l igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:hover:bg-accent igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-inset igr:focus-visible:ring-ring/40',
                                        d === today && 'igr:text-primary',
                                    )}
                                >
                                    <span className="igr:first-letter:uppercase">{fmtDay(d, { weekday: 'short' }).replace('.', '')}</span>
                                    <span className={cn('igr:text-body igr:font-semibold igr:tabular-nums', d === today ? 'igr:text-primary' : 'igr:text-foreground')}>{fmtDay(d, { day: 'numeric' })}</span>
                                    {n > 0 ? <span className="igr:rounded-full igr:bg-muted igr:px-1.5 igr:tabular-nums">{n}</span> : null}
                                </button>
                            );
                        })}
                    </div>
                ) : null}
                <div className="igr:grid" style={columns}>
                    <div aria-hidden>
                        {rows.map((h) => (
                            <div key={h} className="igr:relative igr:pr-2 igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums" style={{ height: HOUR_PX }}>
                                <span className="igr:relative igr:-top-2">{h === hours.start ? '' : hourLabel(h)}</span>
                            </div>
                        ))}
                    </div>
                    {days.map((d) => {
                        const placed = placeDay(byDay[d] ?? [], tz, hours.start);
                        const dayName = fmtDay(d, { weekday: 'long', day: 'numeric', month: 'long' });
                        return (
                            <div key={d} className="igr:relative igr:border-l" role="group" aria-label={dayName} data-day={d}>
                                {rows.map((h) => {
                                    const start = slotStartUtc(d, h, tz);
                                    const open = canBook && Date.parse(start) + 3_600_000 > now;
                                    const time = localTime(start, tz, i18n.language);
                                    return open ? (
                                        <button
                                            key={h}
                                            type="button"
                                            onClick={() => onSlot(start)}
                                            aria-label={t('agenda.calendar.newAt', { day: dayName, time })}
                                            className="igr:group igr:flex igr:w-full igr:items-start igr:border-b igr:border-border/60 igr:px-1.5 igr:pt-1 igr:text-left igr:text-caption igr:text-transparent igr:hover:bg-accent/60 igr:hover:text-muted-foreground igr:focus-visible:bg-accent/60 igr:focus-visible:text-muted-foreground igr:focus-visible:outline-none"
                                            style={{ height: HOUR_PX }}
                                        >
                                            <Plus aria-hidden className="igr:mr-0.5 igr:size-3.5" />
                                            {time}
                                        </button>
                                    ) : (
                                        <div key={h} className={cn('igr:border-b igr:border-border/60', Date.parse(start) + 3_600_000 <= now && 'igr:bg-muted/30')} style={{ height: HOUR_PX }} />
                                    );
                                })}
                                {d === today && nowMinutes >= 0 && nowMinutes <= rows.length * 60 ? (
                                    <div aria-hidden className="igr:pointer-events-none igr:absolute igr:inset-x-0 igr:z-10 igr:h-0.5 igr:bg-destructive/70" style={{ top: (nowMinutes / 60) * HOUR_PX }} />
                                ) : null}
                                {placed.map(({ appointment: a, top, height, lane, lanes }) => {
                                    const staff = staffName(a.staff_id);
                                    const who = a.contact ? (a.contact.name ?? a.contact.phone ?? a.contact.email) : null;
                                    const label = [localTime(a.starts_at, tz, i18n.language), a.service?.name, who, staff ? t('agenda.calendar.with', { name: staff }) : null, t(`agenda.status.${a.status}`)]
                                        .filter(Boolean)
                                        .join(' · ');
                                    const px = (height / 60) * HOUR_PX;
                                    return (
                                        <button
                                            key={a.id}
                                            type="button"
                                            onClick={() => onOpen(a)}
                                            aria-label={label}
                                            data-testid={`appt-${a.id}`}
                                            className={cn(
                                                'igr:absolute igr:z-10 igr:overflow-hidden igr:rounded-md igr:border igr:border-l-4 igr:px-1.5 igr:py-0.5 igr:text-left igr:text-caption igr:shadow-xs igr:transition-shadow igr:hover:shadow-md igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/50',
                                                BLOCK[groupOf(a.status)],
                                            )}
                                            style={{ top: (top / 60) * HOUR_PX, height: Math.max(px - 2, 18), left: `calc(${(lane / lanes) * 100}% + 2px)`, width: `calc(${100 / lanes}% - 4px)` }}
                                        >
                                            <span className="igr:block igr:truncate igr:font-semibold igr:tabular-nums">
                                                {localTime(a.starts_at, tz, i18n.language)}
                                                {who ? <span className="igr:font-medium"> {who}</span> : null}
                                            </span>
                                            {px >= 36 ? <span className="igr:block igr:truncate igr:text-muted-foreground">{a.service?.name ?? '—'}</span> : null}
                                        </button>
                                    );
                                })}
                            </div>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}
