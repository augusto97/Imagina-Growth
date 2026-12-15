import { ChevronLeft, ChevronRight, Globe } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/cn';
import { useSlots } from './api';
import { addDays, localDate, localTime } from './model';

/**
 * Los horarios libres de un servicio (agendar y reagendar desde el panel): una tira de 7 días con flechas y las horas
 * del día elegido, como en la página pública. Los días sin horarios quedan apagados.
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
}: {
    ws: string;
    serviceId: string;
    staffId: string;
    tz: string;
    value: string;
    onChange: (start: string, staff: string | null) => void;
    today: string;
    /** El primer día que se muestra (el día que se tocó en el calendario); hoy si no viene. */
    initialDate?: string;
}) {
    const { t, i18n } = useTranslation();
    const [from, setFrom] = useState(initialDate !== undefined && initialDate > today ? initialDate : today);
    const [picked, setPicked] = useState<string | null>(null);
    const slots = useSlots(ws, serviceId, from, staffId, true);
    const days = Array.from({ length: 7 }, (_, i) => addDays(from, i));
    const byDay = new Map<string, { start: string; staff_id: string | null }[]>();
    for (const s of slots.data?.data ?? []) {
        const d = localDate(s.start, tz);
        const list = byDay.get(d) ?? [];
        if (!list.some((x) => x.start === s.start)) list.push(s);
        byDay.set(d, list);
    }
    const valueDay = value !== '' ? localDate(value, tz) : null;
    const day = picked !== null && byDay.has(picked) ? picked : valueDay !== null && byDay.has(valueDay) ? valueDay : (days.find((d) => byDay.has(d)) ?? null);
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    const move = (n: number) => {
        setFrom(n < 0 ? (addDays(from, n) < today ? today : addDays(from, n)) : addDays(from, n));
        setPicked(null);
    };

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
                            className="igr:tabular-nums"
                            onClick={() => onChange(s.start, s.staff_id)}
                            aria-pressed={value === s.start}
                        >
                            {localTime(s.start, tz, i18n.language)}
                        </Button>
                    ))}
                </div>
            )}
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                <Globe className="igr:size-3.5" aria-hidden />
                {t('agenda.slots.tz', { tz })}
            </p>
        </div>
    );
}
