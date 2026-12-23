import { ChevronLeft, ChevronRight, Clock, Globe } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/cn';
import { useSlots } from './api';
import { addDays, hhmmToMinutes, localDate, localTime, localToUtc, zoneCity } from './model';
import type { Slot } from './types';

/**
 * Los horarios libres de un servicio (agendar y reagendar desde el panel): una tira de 7 días con flechas y las horas
 * del día elegido, como en la página pública. Los días sin horarios quedan apagados.
 *
 * El equipo también ve las horas que un cliente ya no puede tomar, con el porqué, y con «Otra hora» escribe la que
 * quiera aunque esté fuera del horario de atención (0.78.0).
 */
export function SlotPicker({
    ws,
    serviceId,
    staffId,
    tz,
    value,
    onChange,
    today,
    initialDate,
    moving = '',
}: {
    ws: string;
    serviceId: string;
    staffId: string;
    tz: string;
    value: string;
    /** `other` es una hora escrita a mano, que puede estar fuera del horario de atención. */
    onChange: (start: string, staff: string | null, other: boolean) => void;
    today: string;
    /** El primer día que se muestra (el día que se tocó en el calendario); hoy si no viene. */
    initialDate?: string;
    /** La cita que se cambia de hora. */
    moving?: string;
}) {
    const { t, i18n } = useTranslation();
    const [from, setFrom] = useState(initialDate !== undefined && initialDate > today ? initialDate : today);
    const [picked, setPicked] = useState<string | null>(null);
    const slots = useSlots(ws, serviceId, from, staffId, true, moving);
    const [other, setOther] = useState<{ date: string; time: string } | null>(null);
    const days = Array.from({ length: 7 }, (_, i) => addDays(from, i));
    const byDay = new Map<string, Slot[]>();
    for (const s of slots.data?.data ?? []) {
        const d = localDate(s.start, tz);
        const list = byDay.get(d) ?? [];
        if (!list.some((x) => x.start === s.start)) list.push(s);
        byDay.set(d, list);
    }
    const valueDay = value !== '' ? localDate(value, tz) : null;
    const day = picked !== null && byDay.has(picked) ? picked : valueDay !== null && byDay.has(valueDay) ? valueDay : (days.find((d) => byDay.has(d)) ?? null);
    const skips = other === null ? ((slots.data?.data ?? []).find((s) => s.start === value)?.skips ?? []) : [];
    const write = (next: { date: string; time: string }) => {
        setOther(next);
        const ready = /^\d{4}-\d{2}-\d{2}$/.test(next.date) && /^\d{2}:\d{2}$/.test(next.time);
        onChange(ready ? localToUtc(next.date, hhmmToMinutes(next.time), tz) : '', null, true);
    };
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    const move = (n: number) => {
        setFrom(n < 0 ? (addDays(from, n) < today ? today : addDays(from, n)) : addDays(from, n));
        setPicked(null);
    };

    if (other !== null) {
        return (
            <div className="igr:space-y-2.5">
                <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                    <div>
                        <Label htmlFor="slot-date">{t('agenda.slots.other.date')}</Label>
                        <Input id="slot-date" type="date" className="igr:mt-1" min={today} value={other.date} onChange={(e) => write({ ...other, date: e.target.value })} />
                    </div>
                    <div>
                        <Label htmlFor="slot-time">{t('agenda.slots.other.time')}</Label>
                        <Input id="slot-time" type="time" className="igr:mt-1" value={other.time} onChange={(e) => write({ ...other, time: e.target.value })} />
                    </div>
                </div>
                <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.slots.other.help')}</p>
                <Button
                    type="button"
                    variant="link"
                    size="sm"
                    className="igr:h-auto igr:p-0"
                    onClick={() => {
                        setOther(null);
                        onChange('', null, false);
                    }}
                >
                    {t('agenda.slots.other.back')}
                </Button>
            </div>
        );
    }

    return (
        <div className="igr:space-y-2.5">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-support igr:font-medium igr:first-letter:uppercase">{fmt(day ?? from, { month: 'long', year: 'numeric' })}</p>
                <div className="igr:flex igr:gap-1">
                    <Button type="button" variant="outline" size="icon" className="igr:size-7" disabled={from <= today} aria-label={t('agenda.slots.prev')} onClick={() => move(-7)}>
                        <ChevronLeft />
                    </Button>
                    <Button type="button" variant="outline" size="icon" className="igr:size-7" aria-label={t('agenda.slots.next')} onClick={() => move(7)}>
                        <ChevronRight />
                    </Button>
                </div>
            </div>
            <div className="igr:grid igr:grid-cols-7 igr:gap-1" role="group" aria-label={t('agenda.slots.days')}>
                {days.map((d) => {
                    const n = byDay.get(d)?.length ?? 0;
                    return (
                        <button
                            key={d}
                            type="button"
                            disabled={n === 0}
                            aria-pressed={d === day}
                            aria-label={`${fmt(d, { weekday: 'long', day: 'numeric', month: 'long' })}: ${n > 0 ? t('agenda.slots.count', { count: n }) : t('agenda.slots.none')}`}
                            onClick={() => setPicked(d)}
                            className={cn(
                                'igr:flex igr:flex-col igr:items-center igr:rounded-lg igr:border igr:py-1.5 igr:text-caption igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 igr:disabled:cursor-not-allowed igr:disabled:opacity-40',
                                d === day ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:bg-card igr:hover:border-primary/40 igr:hover:bg-accent/50',
                            )}
                        >
                            <span className="igr:first-letter:uppercase">{fmt(d, { weekday: 'short' }).replace('.', '')}</span>
                            <span className="igr:text-body igr:font-semibold igr:tabular-nums">{fmt(d, { day: 'numeric' })}</span>
                        </button>
                    );
                })}
            </div>
            {slots.isPending ? (
                <Skeleton className="igr:h-20" />
            ) : day === null ? (
                <p className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-3 igr:text-center igr:text-support igr:text-muted-foreground">{t('agenda.slots.empty')}</p>
            ) : (
                <div className="igr:grid igr:max-h-48 igr:grid-cols-3 igr:gap-1.5 igr:overflow-y-auto igr:pr-0.5 igr:sm:grid-cols-4" role="group" aria-label={fmt(day, { weekday: 'long', day: 'numeric', month: 'long' })}>
                    {(byDay.get(day) ?? []).map((s) => (
                        <Button
                            key={s.start}
                            type="button"
                            size="sm"
                            variant={value === s.start ? 'default' : 'outline'}
                            className={cn('igr:tabular-nums', value !== s.start && (s.skips?.length ?? 0) > 0 && 'igr:border-dashed igr:text-muted-foreground')}
                            onClick={() => onChange(s.start, s.staff_id, false)}
                            aria-pressed={value === s.start}
                        >
                            {localTime(s.start, tz, i18n.language)}
                        </Button>
                    ))}
                </div>
            )}
            {skips.map((s) => (
                <p key={s} role="status" className="igr:text-support igr:text-warning">
                    {t(`agenda.slots.skips.${s}`)}
                </p>
            ))}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    <Globe className="igr:size-3.5" aria-hidden />
                    {t('agenda.slots.tz', { tz: zoneCity(tz) })}
                </p>
                <Button type="button" variant="ghost" size="sm" onClick={() => write({ date: day ?? from, time: '' })}>
                    <Clock />
                    {t('agenda.slots.other.open')}
                </Button>
            </div>
        </div>
    );
}
