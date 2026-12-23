import { Clock, HandCoins } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { dayName, dueText, holdText, monthGrid, shortTime, statusGroup } from './model';
import type { Appointment, AppointmentDays } from './types';

/**
 * La vista del mes (rediseño 0.59.0): seis semanas como Google Calendar. En el escritorio cada día muestra sus primeras
 * citas con el color y la hora, y «+N más» abre el día; en el celular cada día lleva puntos y al tocarlo se ve su lista
 * debajo (`compact`). `byDay` trae solo las primeras de cada día y `totals` dice cuántas hay (0.84.0).
 */
export function MonthGrid({
    date,
    today,
    byDay,
    totals = {},
    tz,
    compact,
    colorOf,
    onOpen,
    onPickDay,
    max = 3,
}: {
    date: string;
    today: string;
    byDay: Record<string, Appointment[]>;
    totals?: AppointmentDays['days'];
    tz: string;
    compact: boolean;
    colorOf: (a: Appointment) => string;
    onOpen: (a: Appointment) => void;
    onPickDay: (date: string) => void;
    max?: number;
}) {
    const { t, i18n } = useTranslation();
    const weeks = monthGrid(date);
    const month = date.slice(0, 7);
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    const weekdays = (weeks[0] ?? []).map((d) => fmt(d, { weekday: compact ? 'narrow' : 'short' }).replace('.', ''));

    return (
        <div className="igr:flex igr:h-full igr:min-h-0 igr:flex-col">
            <div className="igr:grid igr:shrink-0 igr:grid-cols-7 igr:border-b" aria-hidden>
                {weekdays.map((w, i) => (
                    <span key={i} className="igr:py-1.5 igr:text-center igr:text-caption igr:font-medium igr:text-muted-foreground igr:first-letter:uppercase">
                        {w}
                    </span>
                ))}
            </div>
            <div className={cn('igr:grid igr:min-h-0 igr:flex-1 igr:grid-cols-7', compact ? 'igr:auto-rows-[3.25rem]' : 'igr:auto-rows-fr')}>
                {weeks.flat().map((d) => {
                    const items = byDay[d] ?? [];
                    const { count, holds } = totals[d] ?? { count: 0, holds: 0 };
                    const total = Math.max(items.length, count + holds);
                    const inMonth = d.slice(0, 7) === month;
                    const isToday = d === today;
                    const selected = compact && d === date;
                    const label = `${dayName(d, i18n.language, 'number')}: ${total > 0 ? t('agenda.calendar.count', { count }) : t('agenda.calendar.free')}`;
                    const number = (
                        <span
                            className={cn(
                                'igr:flex igr:size-6 igr:items-center igr:justify-center igr:rounded-full igr:text-caption igr:font-medium igr:tabular-nums',
                                isToday ? 'igr:bg-primary igr:text-primary-foreground' : selected ? 'igr:bg-foreground igr:text-background' : inMonth ? 'igr:text-foreground' : 'igr:text-muted-foreground',
                            )}
                        >
                            {Number(d.slice(8))}
                        </span>
                    );
                    if (compact) {
                        return (
                            <button
                                key={d}
                                type="button"
                                onClick={() => onPickDay(d)}
                                aria-label={label}
                                aria-pressed={selected}
                                className="igr:flex igr:flex-col igr:items-center igr:gap-1 igr:border-b igr:pt-1.5 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 igr:focus-visible:ring-inset"
                            >
                                {number}
                                <span className="igr:flex igr:gap-0.5" aria-hidden>
                                    {items.slice(0, 3).map((a) => (
                                        <span key={a.id} className="igr:size-1.5 igr:rounded-full" style={{ background: colorOf(a) }} />
                                    ))}
                                </span>
                            </button>
                        );
                    }
                    const shown = items.slice(0, total > max ? max - 1 : max);
                    return (
                        <div key={d} className={cn('igr:flex igr:min-h-0 igr:min-w-0 igr:flex-col igr:gap-0.5 igr:border-r igr:border-b igr:p-1 igr:[&:nth-child(7n)]:border-r-0', !inMonth && 'igr:bg-muted/35')}>
                            <button
                                type="button"
                                onClick={() => onPickDay(d)}
                                aria-label={label}
                                className="igr:self-start igr:rounded-full igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/50"
                            >
                                {number}
                            </button>
                            {shown.map((a) => {
                                const due = dueText(a.balance, i18n.language, t);
                                return (
                                    <button
                                        key={a.id}
                                        type="button"
                                        onClick={() => onOpen(a)}
                                        className={cn(
                                            'igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:rounded igr:px-1 igr:text-left igr:text-caption/5 igr:hover:bg-accent igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/50',
                                            statusGroup(a.status) === 'cancelled' && 'igr:text-muted-foreground igr:line-through',
                                        )}
                                    >
                                        {a.hold ? (
                                            <Clock role="img" aria-label={holdText(a.hold, tz, i18n.language, t)} className="igr:size-3 igr:shrink-0 igr:text-warning-icon" />
                                        ) : (
                                            <span aria-hidden className="igr:size-1.5 igr:shrink-0 igr:rounded-full" style={{ background: colorOf(a) }} />
                                        )}
                                        <span className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{shortTime(a.starts_at, tz)}</span>
                                        <span className="igr:truncate">{a.contact?.name ?? a.service?.name ?? '—'}</span>
                                        {due !== null ? <HandCoins role="img" aria-label={due} className="igr:ml-auto igr:size-3 igr:shrink-0 igr:text-warning-icon" /> : null}
                                    </button>
                                );
                            })}
                            {total > shown.length ? (
                                <button
                                    type="button"
                                    onClick={() => onPickDay(d)}
                                    className="igr:self-start igr:rounded igr:px-1 igr:text-caption/5 igr:font-medium igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground"
                                >
                                    {t('agenda.calendar.more', { count: total - shown.length })}
                                </button>
                            ) : null}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
