import { CalendarPlus, ChevronLeft, ChevronRight, SlidersHorizontal, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useAppointmentDetail, useAppointments, useBookingMetrics, usePaymentList } from './api';
import { AppointmentList } from './AppointmentList';
import { AppointmentPanel } from './AppointmentPanel';
import { BookDialog } from './BookDialog';
import { CalendarChangesNotice } from './CalendarChange';
import { AgendaSummary, CalendarFilterPanel, MiniCalendar } from './CalendarSidebar';
import { HoldPanel } from './HoldPanel';
import { HourGrid } from './HourGrid';
import {
    applyFilters,
    appointmentColor,
    DEFAULT_FILTERS,
    firstHour,
    groupByDay,
    holdItem,
    localDate,
    PAYMENT_FILTERS,
    STATUS_FILTERS,
    shiftDate,
    statusGroup,
    viewRange,
    type CalendarFilters,
    type CalendarView,
    type ColorBy,
    type StatusFilter,
} from './model';
import { MonthGrid } from './MonthGrid';
import { PaymentFilters } from './PaymentParts';
import type { Appointment, BookingOverview, PaymentCounts } from './types';

const VIEW_KEY = 'igr:agenda:view';
const COLOR_KEY = 'igr:agenda:color';
const VIEWS: CalendarView[] = ['day', 'week', 'month', 'list'];

function stored<T extends string>(key: string, allowed: readonly T[], fallback: T): T {
    try {
        const v = window.localStorage.getItem(key);
        return v !== null && (allowed as readonly string[]).includes(v) ? (v as T) : fallback;
    } catch {
        return fallback;
    }
}

function remember(key: string, value: string) {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Sin almacenamiento (modo privado): la vista vuelve a la de fábrica.
    }
}

/**
 * El calendario de la agenda (rediseño 0.59.0, como Google Calendar o Cal.com): a la izquierda «Nueva cita», el mes
 * chico, los filtros por persona, servicio y estado y un resumen discreto; a la derecha la vista del día, la semana, el
 * mes o las próximas citas. En el celular, el día (con su tira de la semana), el mes con la lista del día o las
 * próximas, y los filtros en un cajón. `?fecha=AAAA-MM-DD&cita=ap_…` abre ese día y la cita con sus avisos.
 *
 * Las horas apartadas (0.79.0) se pintan entre las citas; `?pago=unplaced|refund_due|held|balance` deja solo los pagos por resolver.
 */
export function CalendarTab({ data, bookFor, bookService = null, onBookClosed }: { data: BookingOverview; bookFor: string | null; bookService?: string | null; onBookClosed: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const tz = data.timezone || 'America/Bogota';
    const [now] = useState(() => Date.now());
    const today = localDate(new Date(now).toISOString(), tz);
    const [params, setParams] = useSearchParams();
    const asked = params.get('fecha') ?? '';
    const [date, setDate] = useState(/^\d{4}-\d{2}-\d{2}$/.test(asked) ? asked : today);
    const [chosenView, setChosenView] = useState<CalendarView>(() => stored(VIEW_KEY, VIEWS, 'week'));
    // En el celular la semana no cabe: se ve el día.
    const view: CalendarView = phone && chosenView === 'week' ? 'day' : chosenView;
    const [colorBy, setColorBy] = useState<ColorBy>(() => stored<ColorBy>(COLOR_KEY, ['service', 'staff'], 'service'));
    const [filters, setFilters] = useState<CalendarFilters>(DEFAULT_FILTERS);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [booking, setBooking] = useState<{ at: string | null } | null>(null);
    const [openId, setOpenId] = useState<string | null>(params.get('cita'));
    const [openFromLink] = useState(params.get('cita'));

    // Una sola consulta por pantalla: el mes que muestra el calendario chico (cubre el día y la semana) o la lista.
    const monthRange = useMemo(() => viewRange('month', date, tz), [date, tz]);
    const range = useMemo(() => viewRange(view, date, tz), [view, date, tz]);
    const listRange = view === 'list' ? range : monthRange;
    const list = useAppointments(workspace.id, listRange.from, listRange.to, '');
    const metrics = useBookingMetrics(workspace.id);
    const askedPayment = params.get('pago');
    const payment: keyof PaymentCounts | null = PAYMENT_FILTERS.find((k) => k === askedPayment) ?? null;
    const setPayment = (next: keyof PaymentCounts | null) => {
        const p = new URLSearchParams(params);
        if (next === null) p.delete('pago');
        else p.set('pago', next);
        setParams(p, { replace: true });
    };
    const pending = usePaymentList(workspace.id, payment);
    const pendingItems = useMemo(() => [...(pending.data?.holds ?? []).map(holdItem), ...(pending.data?.data ?? [])], [pending.data]);
    const all = useMemo(() => list.data?.data ?? [], [list.data]);
    const withHolds = useMemo(() => [...all, ...(list.data?.holds ?? []).map(holdItem)], [all, list.data]);
    const visible = useMemo(() => applyFilters(withHolds, filters), [withHolds, filters]);
    const byDay = useMemo(() => groupByDay(visible, tz), [visible, tz]);
    const busy = useMemo(() => new Set(withHolds.filter((a) => statusGroup(a.status) !== 'cancelled').map((a) => localDate(a.starts_at, tz))), [withHolds, tz]);
    const counts = useMemo(() => {
        const inView = all.filter((a) => range.days.includes(localDate(a.starts_at, tz)));
        return Object.fromEntries(STATUS_FILTERS.map((s) => [s, inView.filter((a) => statusGroup(a.status) === s).length])) as Record<StatusFilter, number>;
    }, [all, range.days, tz]);
    const staffIds = filters.staff.filter((s) => s !== '');
    const canBook = data.services.some((s) => s.active);
    const staffName = (id: string | null) => data.staff.find((s) => s.id === id)?.name ?? null;
    const colorOf = (a: Appointment) => appointmentColor(a, colorBy, data.staff);
    // Si pagó mientras se miraba, la hora apartada ya es la cita con el mismo número: el panel sigue abierto con ella.
    const known = [...pendingItems, ...withHolds];
    const here = openId === null ? null : (known.find((a) => a.id === openId) ?? known.find((a) => a.id === openId.replace(/^hd_/, 'ap_')) ?? null);
    // Una cita fuera de lo que se ve (el enlace del evento del calendario no trae la fecha) se pide sola (0.80.0).
    const outside = useAppointmentDetail(workspace.id, openId !== null && !openId.startsWith('hd_') && !list.isPending && here === null ? openId : null);
    const opened = here ?? (openId === null ? null : (outside.data ?? null));

    // Elegir un día o una vista vuelve al calendario.
    const goTo = (d: string) => {
        setDate(d);
        if (payment !== null) setPayment(null);
    };
    const setView = (v: CalendarView) => {
        if (payment !== null) setPayment(null);
        setChosenView(v);
        remember(VIEW_KEY, v);
    };
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    const first = range.days[0] ?? date;
    const last = range.days[range.days.length - 1] ?? date;
    const title =
        payment !== null
            ? t(`agenda.pay.filters.${payment}`)
            : view === 'day'
            ? fmt(date, { weekday: phone ? 'short' : 'long', day: 'numeric', month: phone ? 'short' : 'long' })
            : view === 'week'
              ? first.slice(0, 7) === last.slice(0, 7)
                  ? fmt(first, { month: 'long', year: 'numeric' })
                  : `${fmt(first, { month: 'short' })} – ${fmt(last, { month: 'short', year: 'numeric' })}`
              : view === 'month'
                ? fmt(date, phone && date.slice(0, 4) === today.slice(0, 4) ? { month: 'long' } : { month: 'long', year: 'numeric' })
                : t('agenda.calendar.upcomingTitle');
    const scrollHour = firstHour(
        data.availability,
        range.days,
        range.days.flatMap((d) => byDay[d] ?? []),
        tz,
        staffIds,
    );
    const viewOptions = (phone ? (['day', 'month', 'list'] as const) : (['day', 'week', 'month', 'list'] as const)).map((v) => ({ value: v, label: t(`agenda.calendar.views.${v}`) }));

    const filtersPanel = (
        <CalendarFilterPanel
            data={data}
            filters={filters}
            onChange={setFilters}
            colorBy={colorBy}
            onColorBy={(by) => {
                setColorBy(by);
                remember(COLOR_KEY, by);
            }}
            counts={counts}
        />
    );
    const emptyList = (
        <div className="igr:flex igr:flex-col igr:items-center igr:gap-3 igr:px-6 igr:py-14 igr:text-center">
            <CalendarPlus className="igr:size-8 igr:text-muted-foreground/60" aria-hidden />
            <p className="igr:text-body igr:text-muted-foreground">{t(view === 'list' ? 'agenda.calendar.emptyUpcoming' : 'agenda.calendar.emptyDay')}</p>
            {canBook ? (
                <Button size="sm" variant="outline" onClick={() => setBooking({ at: null })}>
                    <Plus />
                    {t('agenda.calendar.new')}
                </Button>
            ) : null}
        </div>
    );

    const body = payment !== null ? (
        pending.isError ? (
            <div className="igr:p-4">
                <ErrorState error={pending.error} onRetry={() => void pending.refetch()} />
            </div>
        ) : pending.isPending ? (
            <Skeleton className="igr:m-4 igr:h-[calc(100%-2rem)] igr:rounded-lg" />
        ) : (
            <div className="igr:h-full igr:overflow-y-auto">
                <AppointmentList
                    days={Object.keys(groupByDay(pendingItems, tz)).sort()}
                    byDay={groupByDay(pendingItems, tz)}
                    tz={tz}
                    today={today}
                    colorOf={colorOf}
                    staffName={staffName}
                    onOpen={(a) => setOpenId(a.id)}
                    empty={
                        <div className="igr:flex igr:flex-col igr:items-center igr:gap-3 igr:px-6 igr:py-14 igr:text-center">
                            <p className="igr:text-body igr:text-muted-foreground">{t('agenda.pay.filters.empty')}</p>
                            <Button size="sm" variant="outline" onClick={() => setPayment(null)}>
                                {t('agenda.pay.filters.back')}
                            </Button>
                        </div>
                    }
                />
            </div>
        )
    ) : list.isError ? (
        <div className="igr:p-4">
            <ErrorState error={list.error} onRetry={() => void list.refetch()} />
        </div>
    ) : list.isPending ? (
        <Skeleton className="igr:m-4 igr:h-[calc(100%-2rem)] igr:rounded-lg" />
    ) : view === 'day' || view === 'week' ? (
        <HourGrid
            days={range.days}
            byDay={byDay}
            tz={tz}
            today={today}
            now={now}
            rows={data.availability}
            staffIds={staffIds}
            scrollHour={scrollHour}
            canBook={canBook}
            colorOf={colorOf}
            staffName={staffName}
            onSlot={(at) => setBooking({ at })}
            onOpen={(a) => setOpenId(a.id)}
            onOpenDay={(d) => {
                setDate(d);
                setView('day');
            }}
            header={!phone}
        />
    ) : view === 'month' ? (
        phone ? (
            <div className="igr:flex igr:h-full igr:min-h-0 igr:flex-col">
                <div className="igr:shrink-0">
                    <MonthGrid date={date} today={today} byDay={byDay} tz={tz} compact colorOf={colorOf} onOpen={(a) => setOpenId(a.id)} onPickDay={setDate} />
                </div>
                <div className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:border-t">
                    <AppointmentList days={[date]} byDay={byDay} tz={tz} today={today} colorOf={colorOf} staffName={staffName} onOpen={(a) => setOpenId(a.id)} empty={emptyList} headers={false} />
                </div>
            </div>
        ) : (
            <MonthGrid
                date={date}
                today={today}
                byDay={byDay}
                tz={tz}
                compact={false}
                colorOf={colorOf}
                onOpen={(a) => setOpenId(a.id)}
                onPickDay={(d) => {
                    setDate(d);
                    setView('day');
                }}
            />
        )
    ) : (
        <div className="igr:h-full igr:overflow-y-auto">
            <AppointmentList
                days={range.days.filter((d) => d >= today)}
                byDay={groupByDay(
                    visible.filter((a) => Date.parse(a.ends_at) >= now),
                    tz,
                )}
                tz={tz}
                today={today}
                colorOf={colorOf}
                staffName={staffName}
                onOpen={(a) => setOpenId(a.id)}
                empty={emptyList}
            />
        </div>
    );

    return (
        <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[13.5rem_minmax(0,1fr)]">
            <CalendarChangesNotice data={data} tz={tz} onOpen={(a) => setOpenId(a.id)} />
            <aside className="igr:space-y-5 igr:max-lg:hidden" aria-label={t('agenda.calendar.side')}>
                <Button className="igr:w-full" onClick={() => setBooking({ at: null })} disabled={!canBook}>
                    <Plus />
                    {t('agenda.calendar.new')}
                </Button>
                <MiniCalendar date={date} today={today} busy={busy} onPick={goTo} />
                {filtersPanel}
                <AgendaSummary metrics={metrics.data} />
            </aside>

            <section className="igr:flex igr:h-[calc(100dvh-12.5rem)] igr:min-h-[30rem] igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:max-md:h-[calc(100dvh-11rem)]">
                <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2 igr:border-b igr:px-3 igr:py-2">
                    <Button variant="outline" size="sm" onClick={() => goTo(today)} disabled={date === today && view !== 'list' && payment === null}>
                        {t('agenda.calendar.today')}
                    </Button>
                    {view !== 'list' && payment === null ? (
                        <div className="igr:flex">
                            <Button variant="ghost" size="icon" className="igr:size-8" aria-label={t('agenda.calendar.prev')} onClick={() => setDate(shiftDate(view, date, -1))}>
                                <ChevronLeft />
                            </Button>
                            <Button variant="ghost" size="icon" className="igr:size-8" aria-label={t('agenda.calendar.next')} onClick={() => setDate(shiftDate(view, date, 1))}>
                                <ChevronRight />
                            </Button>
                        </div>
                    ) : null}
                    <h2 className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-body igr:font-semibold igr:first-letter:uppercase" aria-live="polite">
                        {title}
                    </h2>
                    <SegmentedControl size="sm" label={t('agenda.calendar.view')} value={view} onChange={setView} options={viewOptions} className="igr:max-md:order-last igr:max-md:w-full" />
                    <Button variant="outline" size="icon" className="igr:size-8 igr:lg:hidden" aria-label={t('agenda.filters.open')} onClick={() => setFiltersOpen(true)}>
                        <SlidersHorizontal />
                    </Button>
                    <Button size="sm" className="igr:lg:hidden" onClick={() => setBooking({ at: null })} disabled={!canBook} aria-label={t('agenda.calendar.new')}>
                        <Plus />
                        <span className="igr:max-sm:hidden">{t('agenda.calendar.new')}</span>
                    </Button>
                </div>
                <PaymentFilters counts={pending.data?.counts ?? list.data?.counts} value={payment} onChange={setPayment} />
                {view === 'day' && phone && payment === null ? <WeekStrip date={date} today={today} busy={busy} onPick={setDate} /> : null}
                <div className="igr:min-h-0 igr:flex-1">{body}</div>
            </section>

            {filtersOpen ? (
                <Sheet open onOpenChange={setFiltersOpen}>
                    <SheetContent side={phone ? 'bottom' : 'right'}>
                        <SheetHeader>
                            <SheetTitle>{t('agenda.filters.title')}</SheetTitle>
                        </SheetHeader>
                        <SheetBody className="igr:space-y-5">
                            <MiniCalendar
                                date={date}
                                today={today}
                                busy={busy}
                                onPick={(d) => {
                                    goTo(d);
                                    setFiltersOpen(false);
                                }}
                            />
                            {filtersPanel}
                        </SheetBody>
                    </SheetContent>
                </Sheet>
            ) : null}
            {booking !== null || bookFor !== null ? (
                <BookDialog
                    data={data}
                    tz={tz}
                    today={today}
                    initialContactId={bookFor}
                    initialServiceId={bookService}
                    initialStart={booking?.at ?? null}
                    onClose={() => {
                        setBooking(null);
                        onBookClosed();
                    }}
                />
            ) : null}
            {opened?.hold ? (
                <HoldPanel key={opened.id} hold={opened.hold} tz={tz} today={today} color={colorOf(opened)} onClose={() => setOpenId(null)} />
            ) : opened ? (
                <AppointmentPanel
                    key={opened.id}
                    appointment={opened}
                    data={data}
                    tz={tz}
                    today={today}
                    color={colorOf(opened)}
                    initialNotices={opened.id === openFromLink}
                    onClose={() => setOpenId(null)}
                />
            ) : null}
        </div>
    );
}

/** La tira de la semana arriba del día en el celular: cada día con su número y un punto si tiene citas. */
function WeekStrip({ date, today, busy, onPick }: { date: string; today: string; busy: Set<string>; onPick: (d: string) => void }) {
    const { t, i18n } = useTranslation();
    const days = viewRange('week', date, 'UTC').days;
    const fmt = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    return (
        <div className="igr:grid igr:shrink-0 igr:grid-cols-7 igr:gap-1 igr:border-b igr:px-2 igr:py-1.5" role="group" aria-label={t('agenda.calendar.weekDays')}>
            {days.map((d) => (
                <button
                    key={d}
                    type="button"
                    aria-pressed={d === date}
                    aria-label={fmt(d, { weekday: 'long', day: 'numeric', month: 'long' })}
                    onClick={() => onPick(d)}
                    className={`igr:flex igr:flex-col igr:items-center igr:rounded-lg igr:py-1 igr:text-caption igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 ${
                        d === date ? 'igr:bg-primary igr:text-primary-foreground' : d === today ? 'igr:text-primary' : 'igr:text-muted-foreground'
                    }`}
                >
                    <span className="igr:first-letter:uppercase">{fmt(d, { weekday: 'narrow' })}</span>
                    <span className="igr:text-body igr:font-semibold igr:tabular-nums">{fmt(d, { day: 'numeric' })}</span>
                    <span aria-hidden className={`igr:size-1 igr:rounded-full ${busy.has(d) ? (d === date ? 'igr:bg-primary-foreground' : 'igr:bg-primary') : 'igr:bg-transparent'}`} />
                </button>
            ))}
        </div>
    );
}
