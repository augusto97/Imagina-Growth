import { Check, Clock, HandCoins, UserX } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { dateTimeFormat } from '@/lib/intlCache';
import { clickMinutes, clockTime, dayName, dueText, holdText, HOUR_PX, localTime, localToUtc, minutesOfDay, minutesToHhmm, openRanges, placeDay, statusGroup, type PlacedAppointment } from './model';
import type { Appointment, AvailabilityRow } from './types';

const HOURS = Array.from({ length: 24 }, (_, h) => h);

/**
 * La rejilla por horas del día o de la semana (rediseño 0.59.0, como Google Calendar): las 24 horas con su línea,
 * lo que está fuera del horario de atención sombreado, la línea de «ahora» y cada cita con su alto según la duración y
 * su color (por servicio o por persona). Abre desplazada en la primera hora útil, pero se puede subir a una cita
 * temprana. Tocar un espacio libre crea la cita a esa hora (redondeada a 15 min); tocar una cita abre su detalle. Una hora
 * apartada (0.79.0) va con borde punteado y un reloj: todavía no es una cita. Si falta cobrar una parte (0.82.0), una marca. Dos citas a la
 * misma hora en la semana quedan angostas (0.84.0): ahí va solo el nombre, en dos líneas si cabe, y lo demás al pasar el puntero.
 */
export function HourGrid({
    days,
    byDay,
    tz,
    today,
    now,
    rows,
    staffIds,
    scrollHour,
    canBook,
    colorOf,
    staffName,
    onSlot,
    onOpen,
    onOpenDay,
    header = true,
}: {
    days: string[];
    byDay: Record<string, Appointment[]>;
    tz: string;
    today: string;
    now: number;
    rows: AvailabilityRow[];
    staffIds: string[];
    scrollHour: number;
    canBook: boolean;
    colorOf: (a: Appointment) => string;
    staffName: (id: string | null) => string | null;
    onSlot: (startUtc: string) => void;
    onOpen: (a: Appointment) => void;
    onOpenDay?: (date: string) => void;
    /** La fila de los días arriba; en el día del celular sobra (la tira de la semana ya lo dice). */
    header?: boolean;
}) {
    const { t, i18n } = useTranslation();
    const scroller = useRef<HTMLDivElement>(null);
    const many = days.length > 1;
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) =>
        new Intl.DateTimeFormat(i18n.language, {
            timeZone: 'UTC',
            ...opts,
        }).format(new Date(`${d}T12:00:00Z`));
    const hourLabel = (h: number) =>
        dateTimeFormat(i18n.language, {
            timeZone: 'UTC',
            hour: 'numeric',
        }).format(new Date(Date.UTC(2026, 0, 1, h)));
    const nowIso = new Date(now).toISOString();
    const nowMin = minutesOfDay(nowIso, tz);
    const columns = {
        // 4rem: «12 p. m.», la más larga, cabe completa (con 3.25rem perdía el primer número).
        gridTemplateColumns: `4rem repeat(${days.length}, minmax(0, 1fr))`,
    } satisfies CSSProperties;
    const dayKey = days.join(',');

    // Abre en la primera hora útil (y otra vez al cambiar de días a la vista).
    useEffect(() => {
        // Unos píxeles antes de la hora: así su etiqueta no queda cortada debajo de la fila de los días.
        if (scroller.current) scroller.current.scrollTop = Math.max(0, scrollHour * HOUR_PX - 10);
    }, [scrollHour, dayKey]);

    return (
        <div
            ref={scroller}
            className="igr:relative igr:h-full igr:min-h-0 igr:overflow-y-auto igr:overscroll-contain"
            role="region"
            aria-label={t('agenda.grid.label')}
            tabIndex={0}
        >
            <div className={cn('igr:sticky igr:top-0 igr:z-10 igr:grid igr:border-b igr:bg-card', !header && 'igr:sr-only')} style={columns}>
                <span aria-hidden />
                {days.map((d) => {
                    const isToday = d === today;
                    const n = (byDay[d] ?? []).filter((a) => a.hold === undefined && statusGroup(a.status) !== 'cancelled').length;
                    const label = (
                        <>
                            <span className={cn('igr:text-caption igr:font-medium', isToday ? 'igr:text-primary' : 'igr:text-muted-foreground')}>
                                {fmt(d, { weekday: 'short' }).replace('.', '')}
                            </span>
                            <span
                                className={cn(
                                    'igr:flex igr:size-7 igr:items-center igr:justify-center igr:rounded-full igr:text-body igr:font-semibold igr:tabular-nums',
                                    isToday ? 'igr:bg-primary igr:text-primary-foreground' : 'igr:text-foreground',
                                )}
                            >
                                {fmt(d, { day: 'numeric' })}
                            </span>
                        </>
                    );
                    const aria = `${dayName(d, i18n.language, 'weekday')}: ${n > 0 ? t('agenda.calendar.count', { count: n }) : t('agenda.calendar.free')}`;
                    return many && onOpenDay ? (
                        <button
                            key={d}
                            type="button"
                            onClick={() => onOpenDay(d)}
                            aria-label={aria}
                            className="igr:flex igr:items-center igr:justify-center igr:gap-1.5 igr:border-l igr:py-1.5 igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 igr:focus-visible:ring-inset"
                        >
                            {label}
                        </button>
                    ) : (
                        <div key={d} role="group" className="igr:flex igr:items-center igr:gap-1.5 igr:border-l igr:px-3 igr:py-1.5" aria-label={aria}>
                            {label}
                        </div>
                    );
                })}
            </div>
            <div className="igr:relative igr:grid" style={{ ...columns, height: 24 * HOUR_PX }}>
                <div className="igr:relative" aria-hidden>
                    {HOURS.slice(1).map((h) => (
                        <span
                            key={h}
                            className="igr:absolute igr:right-2 igr:-translate-y-1/2 igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground igr:tabular-nums"
                            style={{ top: h * HOUR_PX }}
                        >
                            {hourLabel(h)}
                        </span>
                    ))}
                </div>
                {days.map((d) => (
                    <DayColumn
                        key={d}
                        date={d}
                        items={byDay[d] ?? []}
                        tz={tz}
                        open={openRanges(rows, d, staffIds)}
                        nowMin={d === today ? nowMin : null}
                        past={d < today}
                        canBook={canBook}
                        colorOf={colorOf}
                        staffName={staffName}
                        dayLabel={fmt(d, {
                            weekday: 'long',
                            day: 'numeric',
                            month: 'long',
                        })}
                        onSlot={onSlot}
                        onOpen={onOpen}
                        compact={days.length > 3}
                    />
                ))}
            </div>
        </div>
    );
}

function DayColumn({
    date,
    items,
    tz,
    open,
    nowMin,
    past,
    canBook,
    colorOf,
    staffName,
    dayLabel,
    onSlot,
    onOpen,
    compact,
}: {
    date: string;
    items: Appointment[];
    tz: string;
    open: [number, number][];
    nowMin: number | null;
    past: boolean;
    canBook: boolean;
    colorOf: (a: Appointment) => string;
    staffName: (id: string | null) => string | null;
    dayLabel: string;
    onSlot: (startUtc: string) => void;
    onOpen: (a: Appointment) => void;
    compact: boolean;
}) {
    const { t } = useTranslation();
    const [hover, setHover] = useState<number | null>(null);
    const placed = placeDay(items, tz);
    // Lo cerrado: los huecos entre las franjas abiertas (sin franjas, el día entero).
    const closed: [number, number][] = [];
    let cursor = 0;
    for (const [a, b] of open) {
        if (a > cursor) closed.push([cursor, a]);
        cursor = Math.max(cursor, b);
    }
    if (cursor < 24 * 60) closed.push([cursor, 24 * 60]);
    const px = (min: number) => (min / 60) * HOUR_PX;

    return (
        <div
            className="igr:relative igr:border-l"
            style={{
                backgroundImage: `repeating-linear-gradient(to bottom, transparent 0, transparent ${HOUR_PX - 1}px, var(--border) ${HOUR_PX - 1}px, var(--border) ${HOUR_PX}px)`,
            }}
            onMouseLeave={() => setHover(null)}
        >
            {closed.map(([a, b]) => (
                <div key={a} aria-hidden className="igr:pointer-events-none igr:absolute igr:inset-x-0 igr:bg-muted/55" style={{ top: px(a), height: px(b - a) }} />
            ))}
            {canBook && !past
                ? Array.from({ length: 24 }, (_, h) => h)
                      // Las horas que ya pasaron hoy no se pueden tocar.
                      .filter((h) => nowMin === null || (h + 1) * 60 > nowMin)
                      .map((h) => (
                      <button
                          key={h}
                          type="button"
                          // Con el teclado se agenda en «Nueva cita»: eran más de cien paradas por semana (0.84.0).
                          tabIndex={-1}
                          className="igr:absolute igr:inset-x-0 igr:block igr:cursor-pointer igr:focus-visible:z-10 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/50 igr:focus-visible:ring-inset"
                          style={{ top: h * HOUR_PX, height: HOUR_PX }}
                          aria-label={t('agenda.grid.newAt', {
                              day: dayLabel,
                              time: minutesToHhmm(h * 60),
                          })}
                          onMouseMove={(e) => {
                              const m = h * 60 + clickMinutes(e.clientY - e.currentTarget.getBoundingClientRect().top);
                              if (m !== hover) setHover(m);
                          }}
                          onClick={(e) => {
                              const offset = e.detail === 0 ? 0 : e.clientY - e.currentTarget.getBoundingClientRect().top;
                              onSlot(localToUtc(date, h * 60 + clickMinutes(offset), tz));
                          }}
                      />
                  ))
                : null}
            {hover !== null && canBook ? (
                <div
                    aria-hidden
                    className="igr:pointer-events-none igr:absolute igr:inset-x-1 igr:z-[1] igr:rounded-md igr:border igr:border-dashed igr:border-primary/50 igr:bg-primary/8 igr:px-1.5 igr:text-caption igr:font-medium igr:text-primary"
                    style={{ top: px(hover), height: px(30) - 1 }}
                >
                    + {minutesToHhmm(hover)}
                </div>
            ) : null}
            {placed.map((p) => (
                <Block
                    key={p.appointment.id}
                    p={p}
                    tz={tz}
                    color={colorOf(p.appointment)}
                    staff={staffName(p.appointment.staff_id)}
                    past={past}
                    compact={compact}
                    onOpen={onOpen}
                />
            ))}
            {nowMin !== null ? (
                <div aria-hidden className="igr:pointer-events-none igr:absolute igr:inset-x-0 igr:z-[3] igr:h-0.5 igr:bg-destructive-icon" style={{ top: px(nowMin) }}>
                    <span className="igr:absolute igr:-top-[4px] igr:-left-[5px] igr:size-2.5 igr:rounded-full igr:bg-destructive-icon" />
                </div>
            ) : null}
        </div>
    );
}

function Block({
    p,
    tz,
    color,
    staff,
    past,
    compact,
    onOpen,
}: {
    p: PlacedAppointment;
    tz: string;
    color: string;
    staff: string | null;
    past: boolean;
    compact: boolean;
    onOpen: (a: Appointment) => void;
}) {
    const { t, i18n } = useTranslation();
    const a = p.appointment;
    const group = statusGroup(a.status);
    // Lo que falta para que sea una cita: «Espera el pago hasta las 10:45 a. m.».
    const waiting = a.hold ? holdText(a.hold, tz, i18n.language, t) : null;
    // Se reservó con un anticipo y falta el resto (0.82.0).
    const due = dueText(a.balance, i18n.language, t);
    const heightPx = Math.max(18, (p.height / 60) * HOUR_PX - 2);
    // Dos líneas (nombre y hora) desde 45 minutos; tres (con el servicio) desde una hora y cuarto.
    const tall = heightPx >= 32;
    // Varias a la misma hora en la semana: con el ícono y la hora solo se leía «A…».
    const narrow = compact && p.lanes > 1;
    const name = a.contact?.name ?? a.contact?.phone ?? a.contact?.email ?? t('agenda.calendar.noContact');
    const tint = group === 'pending' ? 8 : group === 'cancelled' || group === 'no_show' ? 6 : 18;
    const style: CSSProperties = {
        top: (p.top / 60) * HOUR_PX + 1,
        height: heightPx,
        left: `calc(${(p.lane / p.lanes) * 100}% + 2px)`,
        width: `calc(${100 / p.lanes}% - 4px)`,
        background: `color-mix(in srgb, ${color} ${tint}%, var(--card))`,
        borderColor: `color-mix(in srgb, ${color} ${group === 'pending' ? 70 : 30}%, transparent)`,
        borderLeftColor: color,
    };
    const label = `${a.service?.name ?? '—'} · ${name} · ${waiting !== null ? `${t('agenda.pay.hold.aria')}, ${waiting}` : t(`agenda.status.${a.status}`)} · ${localTime(a.starts_at, tz, i18n.language)}${due !== null ? ` · ${due}` : ''}`;
    return (
        <button
            type="button"
            onClick={() => onOpen(a)}
            aria-label={label}
            title={narrow ? label : (waiting ?? due ?? undefined)}
            className={cn(
                'igr:absolute igr:z-[2] igr:flex igr:flex-col igr:overflow-hidden igr:rounded-md igr:border igr:border-l-[3px] igr:text-left igr:text-caption igr:text-foreground igr:shadow-xs igr:transition-shadow igr:hover:z-[4] igr:hover:shadow-md igr:focus-visible:z-[4] igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/60',
                narrow ? 'igr:pr-px igr:pl-1 igr:tracking-tight' : 'igr:px-1.5',
                group === 'pending' && 'igr:border-dashed',
                waiting !== null && 'igr:border-2 igr:border-l-[3px]',
                tall ? (heightPx >= 44 ? 'igr:py-1' : 'igr:py-px igr:text-caption/[14px]') : 'igr:justify-center',
                (group === 'cancelled' || group === 'no_show') && 'igr:text-muted-foreground',
                past && group !== 'completed' && 'igr:opacity-80',
            )}
            style={style}
        >
            {narrow ? (
                <>
                    <span className={cn('igr:font-semibold igr:break-words', tall ? 'igr:line-clamp-2' : 'igr:truncate', group === 'cancelled' && 'igr:line-through')}>{name}</span>
                    {heightPx >= 44 ? <span className="igr:truncate igr:text-muted-foreground igr:tabular-nums">{clockTime(a.starts_at, tz, i18n.language)}</span> : null}
                </>
            ) : tall ? (
                <>
                    <span className="igr:flex igr:items-center igr:gap-1 igr:truncate igr:font-semibold">
                        {waiting !== null ? <Clock className="igr:size-3 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : null}
                        {due !== null ? <HandCoins className="igr:size-3 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : null}
                        {group === 'completed' ? <Check className="igr:size-3 igr:shrink-0 igr:text-success-icon" aria-hidden /> : null}
                        {group === 'no_show' ? <UserX className="igr:size-3 igr:shrink-0" aria-hidden /> : null}
                        <span className={cn('igr:truncate', group === 'cancelled' && 'igr:line-through')}>{name}</span>
                    </span>
                    <span className="igr:truncate igr:text-muted-foreground igr:tabular-nums">
                        {compact ? clockTime(a.starts_at, tz, i18n.language) : `${clockTime(a.starts_at, tz, i18n.language)} – ${localTime(a.ends_at, tz, i18n.language)}`}
                    </span>
                    {heightPx >= 56 ? (
                        <span className="igr:truncate igr:text-muted-foreground">
                            {waiting !== null ? t(a.hold?.processing ? 'agenda.pay.badge.processing' : 'agenda.pay.hold.short') : (a.service?.name ?? '—')}
                            {staff && !compact ? ` · ${staff}` : ''}
                        </span>
                    ) : null}
                </>
            ) : (
                <span className="igr:truncate">
                    {waiting !== null ? <Clock className="igr:mr-1 igr:inline igr:size-3 igr:text-warning-icon" aria-hidden /> : null}
                    {due !== null ? <HandCoins className="igr:mr-1 igr:inline igr:size-3 igr:text-warning-icon" aria-hidden /> : null}
                    <span className="igr:font-semibold igr:tabular-nums">{clockTime(a.starts_at, tz, i18n.language)}</span>{' '}
                    <span className={cn(group === 'cancelled' && 'igr:line-through')}>{name}</span>
                </span>
            )}
        </button>
    );
}
