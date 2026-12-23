import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { HelpTip } from '@/components/ui/help-tip';
import { Checkbox } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { addMonths, colorFor, money, monthGrid, STATUS_FILTERS, toggle, type CalendarFilters, type ColorBy, type StatusFilter } from './model';
import type { BookingMetrics, BookingOverview } from './types';

const DOT: Record<StatusFilter, string> = {
    pending: 'igr:bg-warning',
    confirmed: 'igr:bg-info',
    completed: 'igr:bg-success',
    no_show: 'igr:bg-destructive',
    cancelled: 'igr:bg-muted-foreground/50',
};

/** El calendario chico del mes: salta a cualquier día; los días con citas llevan un punto. */
export function MiniCalendar({ date, today, busy, onPick }: { date: string; today: string; busy: Set<string>; onPick: (date: string) => void }) {
    const { t, i18n } = useTranslation();
    const [shown, setShown] = useState(date.slice(0, 7));
    // Al elegir un día de otro mes desde afuera, el calendario chico lo sigue.
    const [last, setLast] = useState(date);
    if (last !== date) {
        setLast(date);
        setShown(date.slice(0, 7));
    }
    const first = `${shown}-01`;
    const weeks = monthGrid(first);
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    return (
        <div>
            <div className="igr:mb-1 igr:flex igr:items-center igr:justify-between">
                <p className="igr:pl-1 igr:text-support igr:font-semibold igr:first-letter:uppercase">{fmt(first, { month: 'long', year: 'numeric' })}</p>
                <div className="igr:flex">
                    <Button variant="ghost" size="icon" className="igr:size-7" aria-label={t('agenda.calendar.prevMonth')} onClick={() => setShown(addMonths(first, -1).slice(0, 7))}>
                        <ChevronLeft />
                    </Button>
                    <Button variant="ghost" size="icon" className="igr:size-7" aria-label={t('agenda.calendar.nextMonth')} onClick={() => setShown(addMonths(first, 1).slice(0, 7))}>
                        <ChevronRight />
                    </Button>
                </div>
            </div>
            <table className="igr:w-full igr:table-fixed igr:border-collapse igr:text-center">
                <thead>
                    <tr>
                        {(weeks[0] ?? []).map((d) => (
                            <th key={d} scope="col" className="igr:pb-1 igr:text-[10.5px] igr:font-medium igr:text-muted-foreground igr:uppercase">
                                {fmt(d, { weekday: 'narrow' })}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {weeks.map((w) => (
                        <tr key={w[0]}>
                            {w.map((d) => {
                                const inMonth = d.slice(0, 7) === shown;
                                const selected = d === date;
                                return (
                                    <td key={d} className="igr:p-0">
                                        <button
                                            type="button"
                                            onClick={() => onPick(d)}
                                            aria-label={fmt(d, { weekday: 'long', day: 'numeric', month: 'long' })}
                                            aria-current={selected ? 'date' : undefined}
                                            className={cn(
                                                'igr:relative igr:mx-auto igr:flex igr:size-7 igr:items-center igr:justify-center igr:rounded-full igr:text-[12px] igr:tabular-nums igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/50',
                                                selected
                                                    ? 'igr:bg-primary igr:font-semibold igr:text-primary-foreground'
                                                    : d === today
                                                      ? 'igr:font-semibold igr:text-primary igr:hover:bg-accent'
                                                      : inMonth
                                                        ? 'igr:text-foreground igr:hover:bg-accent'
                                                        : 'igr:text-muted-foreground/50 igr:hover:bg-accent',
                                            )}
                                        >
                                            {Number(d.slice(8))}
                                            {busy.has(d) && !selected ? <span aria-hidden className="igr:absolute igr:bottom-0.5 igr:size-1 igr:rounded-full igr:bg-primary/70" /> : null}
                                        </button>
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function FilterRow({ checked, onToggle, color, dot, label, count }: { checked: boolean; onToggle: () => void; color?: string; dot?: string; label: string; count?: number }) {
    return (
        <label className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:rounded-md igr:px-1 igr:py-1 igr:text-support igr:hover:bg-accent/60">
            <Checkbox checked={checked} onChange={onToggle} className="igr:size-3.5" />
            <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', dot)} style={color ? { background: color } : undefined} />
            <span className="igr:min-w-0 igr:flex-1 igr:truncate">{label}</span>
            {count !== undefined ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{count}</span> : null}
        </label>
    );
}

function FilterSection({ title, children }: { title: string; children: ReactNode }) {
    return (
        <fieldset className="igr:min-w-0">
            <legend className="igr:mb-1 igr:px-1 igr:text-caption igr:font-semibold igr:text-muted-foreground igr:uppercase igr:tracking-wide">{title}</legend>
            {children}
        </fieldset>
    );
}

/** Filtros del calendario: personas, servicios y estados, cada uno con su color; y si el color va por servicio o por persona. */
export function CalendarFilterPanel({
    data,
    filters,
    onChange,
    colorBy,
    onColorBy,
    counts,
}: {
    data: BookingOverview;
    filters: CalendarFilters;
    onChange: (next: CalendarFilters) => void;
    colorBy: ColorBy;
    onColorBy: (by: ColorBy) => void;
    counts: Record<StatusFilter, number>;
}) {
    const { t } = useTranslation();
    const staff = data.staff.filter((s) => s.active);
    const services = data.services;
    // Sin nada marcado se ve todo: marcar uno filtra solo por ese.
    const on = (list: string[], id: string) => list.length === 0 || list.includes(id);
    const flip = (list: string[], all: string[], id: string) => {
        const base = list.length === 0 ? all : list;
        const next = toggle(base, id);
        return next.length === all.length ? [] : next;
    };
    return (
        <div className="igr:space-y-4">
            {staff.length > 1 ? (
                <FilterSection title={t('agenda.filters.staff')}>
                    {staff.map((s) => (
                        <FilterRow
                            key={s.id}
                            checked={on(filters.staff, s.id)}
                            onToggle={() => onChange({ ...filters, staff: flip(filters.staff, staff.map((x) => x.id).concat(''), s.id) })}
                            color={colorFor(s.id, s.color)}
                            label={s.name}
                        />
                    ))}
                </FilterSection>
            ) : null}
            {services.length > 1 ? (
                <FilterSection title={t('agenda.filters.services')}>
                    {services.map((s) => (
                        <FilterRow
                            key={s.id}
                            checked={on(filters.services, s.id)}
                            onToggle={() => onChange({ ...filters, services: flip(filters.services, services.map((x) => x.id), s.id) })}
                            color={colorFor(s.id, s.color)}
                            label={s.name}
                        />
                    ))}
                </FilterSection>
            ) : null}
            <FilterSection title={t('agenda.filters.status')}>
                {STATUS_FILTERS.map((s) => (
                    <FilterRow
                        key={s}
                        checked={filters.statuses.includes(s)}
                        onToggle={() => onChange({ ...filters, statuses: toggle(filters.statuses, s) })}
                        dot={DOT[s]}
                        label={t(`agenda.statusGroup.${s}`)}
                        count={counts[s]}
                    />
                ))}
            </FilterSection>
            {staff.length > 1 && services.length > 0 ? (
                <div className="igr:px-1">
                    <p className="igr:mb-1.5 igr:text-caption igr:font-semibold igr:text-muted-foreground igr:uppercase igr:tracking-wide">{t('agenda.filters.colorBy')}</p>
                    <SegmentedControl
                        size="sm"
                        label={t('agenda.filters.colorBy')}
                        value={colorBy}
                        onChange={onColorBy}
                        options={[
                            { value: 'service', label: t('agenda.filters.byService') },
                            { value: 'staff', label: t('agenda.filters.byStaff') },
                        ]}
                    />
                </div>
            ) : null}
        </div>
    );
}

/** Resumen discreto de los últimos 30 días: una línea por cifra, sin tarjetas grandes. */
export function AgendaSummary({ metrics }: { metrics: BookingMetrics | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Las citas que se pagan antes (0.79.0): solo si el negocio las usa.
    const pay = metrics?.payments;
    const due = pay?.due ?? null;
    const usesPay = pay !== undefined && (pay.paid > 0 || pay.unpaid > 0 || Number(due) > 0);
    const rows = [
        { key: 'upcoming', value: metrics?.upcoming },
        { key: 'booked', value: metrics?.booked },
        { key: 'completed', value: metrics?.completed },
        ...(usesPay
            ? [
                  { key: 'paid', value: pay.paid },
                  ...(pay.collected !== null ? [{ key: 'collected', value: money(pay.collected, pay.currency, workspace.locale) }] : []),
                  // Lo que falta de las cumplidas (0.82.0): solo cuando hay algo.
                  ...(Number(due) > 0 ? [{ key: 'due', value: money(due, pay.currency, workspace.locale) }] : []),
                  { key: 'unpaid', value: pay.unpaid },
              ]
            : []),
        // Lo vendido en paquetes (0.83.0): su propia cifra, nunca sumada a lo cobrado por citas.
        ...(pay?.packages ? [{ key: 'packages', value: pay.packages.sold !== null ? money(pay.packages.sold, pay.currency, workspace.locale) : pay.packages.count }] : []),
        { key: 'noShowRate', value: metrics ? (metrics.no_show_rate === null ? '—' : `${Math.round(metrics.no_show_rate * 100)} %`) : undefined },
    ];
    return (
        <div className="igr:rounded-lg igr:border igr:bg-muted/30 igr:px-3 igr:py-2.5">
            <p className="igr:mb-1.5 igr:text-caption igr:font-semibold igr:text-muted-foreground igr:uppercase igr:tracking-wide">{t('agenda.summary.title', { days: metrics?.days ?? 30 })}</p>
            <dl className="igr:space-y-1" role="group" aria-label={t('agenda.summary.label')}>
                {rows.map((r) => (
                    <div key={r.key} className="igr:flex igr:items-baseline igr:justify-between igr:gap-2 igr:text-support">
                        <dt className="igr:truncate igr:text-muted-foreground">{t(['paid', 'collected', 'due', 'unpaid', 'packages'].includes(r.key) ? `agenda.pay.summary.${r.key}` : `agenda.summary.${r.key}`)}
                            {r.key === 'due' ? <HelpTip className="igr:ml-1 igr:align-[-2px]" content={t('agenda.pay.summary.dueHelp')} label={t('agenda.pay.summary.dueWhat')} /> : null}
                        </dt>
                        <dd className="igr:font-semibold igr:tabular-nums">{r.value ?? '…'}</dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}
