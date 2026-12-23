import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/cn';
import { dueText, holdText, localTime, statusGroup, statusTone } from './model';
import type { Appointment } from './types';

/**
 * Las citas en lista, agrupadas por día (vista «Próximas» y la lista del día en el celular): hora, color, persona,
 * servicio y estado en una línea; tocar abre el detalle. También los pagos por resolver (0.79.0) y lo que falta por cobrar
 * de una cita que se reservó con un anticipo (0.82.0).
 */
export function AppointmentList({
    days,
    byDay,
    tz,
    today,
    colorOf,
    staffName,
    onOpen,
    empty,
    headers = true,
}: {
    days: string[];
    byDay: Record<string, Appointment[]>;
    tz: string;
    today: string;
    colorOf: (a: Appointment) => string;
    staffName: (id: string | null) => string | null;
    onOpen: (a: Appointment) => void;
    empty: ReactNode;
    headers?: boolean;
}) {
    const { t, i18n } = useTranslation();
    const shown = days.filter((d) => (byDay[d] ?? []).length > 0);
    const fmt = (d: string) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${d}T12:00:00Z`));
    if (shown.length === 0) return <>{empty}</>;
    return (
        <div className="igr:divide-y">
            {shown.map((d) => (
                <section key={d} aria-label={fmt(d)}>
                    {headers ? (
                        <h3 className="igr:sticky igr:top-0 igr:z-[1] igr:flex igr:items-center igr:gap-2 igr:border-b igr:bg-card/95 igr:px-4 igr:py-2 igr:text-caption igr:font-semibold igr:text-muted-foreground igr:backdrop-blur">
                            <span className="igr:first-letter:uppercase">{fmt(d)}</span>
                            {d === today ? <Badge variant="brand">{t('agenda.calendar.today')}</Badge> : null}
                        </h3>
                    ) : null}
                    <ul>
                        {(byDay[d] ?? []).map((a) => {
                            const group = statusGroup(a.status);
                            const staff = staffName(a.staff_id);
                            const due = dueText(a.balance, i18n.language, t);
                            return (
                                <li key={a.id}>
                                    <button
                                        type="button"
                                        onClick={() => onOpen(a)}
                                        className="igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-2.5 igr:text-left igr:transition-colors igr:hover:bg-accent/50 igr:focus-visible:bg-accent/60 igr:focus-visible:outline-none"
                                    >
                                        <span className="igr:w-[4.5rem] igr:shrink-0 igr:text-support igr:tabular-nums">
                                            <span className="igr:block igr:font-medium">{localTime(a.starts_at, tz, i18n.language)}</span>
                                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{localTime(a.ends_at, tz, i18n.language)}</span>
                                        </span>
                                        <span aria-hidden className="igr:h-8 igr:w-[3px] igr:shrink-0 igr:rounded-full" style={{ background: colorOf(a) }} />
                                        <span className="igr:min-w-0 igr:flex-1">
                                            <span className={cn('igr:block igr:truncate igr:text-body igr:font-medium', group === 'cancelled' && 'igr:text-muted-foreground igr:line-through')}>
                                                {a.contact?.name ?? a.contact?.phone ?? a.contact?.email ?? t('agenda.calendar.noContact')}
                                            </span>
                                            <span className="igr:block igr:truncate igr:text-support igr:text-muted-foreground">
                                                {a.service?.name ?? '—'}
                                                {a.hold ? ` · ${holdText(a.hold, tz, i18n.language, t)}` : staff ? ` · ${staff}` : ''}
                                            </span>
                                            {due !== null ? <span className="igr:block igr:text-caption igr:font-medium igr:text-warning igr:tabular-nums">{due}</span> : null}
                                            {a.payment_status === 'package' ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('agenda.pay.badge.package')}</span> : null}
                                        </span>
                                        {a.hold || a.payment_status === 'refund_due' ? (
                                            <Badge variant="warning" className="igr:shrink-0 igr:max-sm:hidden">
                                                {t(`agenda.pay.badge.${a.hold ? (a.hold.status === 'unplaced' ? 'unplaced' : a.hold.processing ? 'processing' : 'held') : 'refund_due'}`)}
                                            </Badge>
                                        ) : (
                                            <Badge variant={statusTone(a.status)} className="igr:shrink-0 igr:max-sm:hidden">
                                                {t(`agenda.status.${a.status}`)}
                                            </Badge>
                                        )}
                                        <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </section>
            ))}
        </div>
    );
}
