import { Bell, Check, ChevronLeft, ChevronRight, MessageSquare, MoreHorizontal, Plus, RefreshCw, UserX } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { wsPath } from '@/api/queries';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { cn } from '@/lib/cn';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { useAppointmentNotices } from '@/features/notices/api';
import { NoticeLogList } from '@/features/notices/NoticeLogList';
import { ContactChatPeek } from '@/features/inbox/ChatPeek';
import { useAgendaMutations, useAppointments, useSlots } from './api';
import { HourGrid } from './HourGrid';
import { actionsFor, addDays, gridHours, groupByDay, localDate, localTime, statusTone, viewRange } from './model';
import { SlotPicker } from './SlotPicker';
import type { Appointment, AppointmentAction, AppointmentStatus, BookingOverview } from './types';

/** Estados de la cita en el filtro: pendientes (agendadas o reprogramadas sin confirmar), confirmadas, asistió, no asistió y canceladas. */
export const STATUS_FILTERS = ['pending', 'confirmed', 'completed', 'no_show', 'cancelled'] as const;
export type StatusFilter = (typeof STATUS_FILTERS)[number];

export function statusGroup(status: AppointmentStatus): StatusFilter {
    return status === 'booked' || status === 'rescheduled' ? 'pending' : status;
}

const BAR: Record<StatusFilter, string> = {
    pending: 'igr:border-l-warning',
    confirmed: 'igr:border-l-info',
    completed: 'igr:border-l-success',
    no_show: 'igr:border-l-destructive',
    cancelled: 'igr:border-l-muted-foreground/40',
};

/**
 * Calendario de la semana o del día (siempre se pide la semana: el día filtra, y la tira de días del celular muestra
 * cuántas citas hay en cada uno). Desde la 0.33.0 (K10) es una rejilla por horas (`HourGrid`): cada cita en su hora con
 * su estado en color, y tocar una hora libre crea la cita a esa hora. Tocar una cita abre su tarjeta con el estado en
 * palabras y las acciones a la mano: confirmar, marcar asistencia y reagendar.
 */
export function CalendarTab({ data, bookFor, onBookClosed }: { data: BookingOverview; bookFor: string | null; onBookClosed: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const tz = data.timezone || 'America/Bogota';
    const today = localDate(new Date().toISOString(), tz);
    const [view, setView] = useState<'day' | 'week'>(phone ? 'day' : 'week');
    // Un aviso del equipo lleva a la cita: `?fecha=AAAA-MM-DD&cita=ap_…` abre ese día y sus avisos (lote 0.4.0).
    const [params] = useSearchParams();
    const asked = params.get('fecha') ?? '';
    const [date, setDate] = useState(/^\d{4}-\d{2}-\d{2}$/.test(asked) ? asked : today);
    const [noticesFor, setNoticesFor] = useState<string | null>(params.get('cita'));
    // K2 (0.27.0): «Ver el chat» de la persona de la cita (sus últimos mensajes y «Abrir chat»).
    const [chatFor, setChatFor] = useState<Appointment | null>(null);
    const [staff, setStaff] = useState('');
    const [status, setStatus] = useState<StatusFilter | 'all'>('all');
    // `at`: la hora que se tocó en la rejilla (null = «Nueva cita» sin hora).
    const [booking, setBooking] = useState<{ at: string | null } | null>(null);
    const [openId, setOpenId] = useState<string | null>(null);
    const [now] = useState(() => Date.now());
    const [moving, setMoving] = useState<Appointment | null>(null);
    const week = useMemo(() => viewRange('week', date, tz), [date, tz]);
    const list = useAppointments(workspace.id, week.from, week.to, staff);
    const { change } = useAgendaMutations(workspace.id);
    const all = list.data?.data ?? [];
    const visible = all.filter((a) => status === 'all' || statusGroup(a.status) === status);
    const grouped = groupByDay(visible, tz);
    const days = view === 'day' ? [date] : week.days;
    const staffName = (id: string | null) => data.staff.find((s) => s.id === id)?.name ?? null;
    const fmtDay = (d: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', ...opts }).format(new Date(`${d}T12:00:00Z`));
    const title =
        view === 'day'
            ? fmtDay(date, { weekday: 'long', day: 'numeric', month: 'long' })
            : `${fmtDay(week.days[0] ?? date, { day: 'numeric', month: 'short' })} – ${fmtDay(week.days[6] ?? date, { day: 'numeric', month: 'short', year: 'numeric' })}`;
    const counts = Object.fromEntries(STATUS_FILTERS.map((s) => [s, all.filter((a) => statusGroup(a.status) === s).length])) as Record<StatusFilter, number>;
    const showBooking = booking !== null || bookFor !== null;
    const canBook = data.services.some((s) => s.active);
    const hours = gridHours(
        days.flatMap((d) => grouped[d] ?? []),
        data.availability.filter((r) => staff === '' || r.staff_id === null || r.staff_id === staff),
        tz,
    );
    const opened = openId === null ? null : (all.find((a) => a.id === openId) ?? null);

    const act = (a: Appointment, action: AppointmentAction) => {
        if (action === 'reschedule') {
            setOpenId(null);
            setMoving(a);
            return;
        }
        change.mutate({ id: a.id, action }, { onSuccess: () => toast.success(t(`agenda.calendar.done.${action}`)), onError: (e) => toast.error(errorMessage(e, t)) });
    };

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <div className="igr:flex igr:items-center igr:gap-1">
                    <Button variant="outline" size="icon" aria-label={t('agenda.calendar.prev')} onClick={() => setDate(addDays(date, view === 'day' ? -1 : -7))}>
                        <ChevronLeft />
                    </Button>
                    <Button variant="outline" onClick={() => setDate(today)}>
                        {t('agenda.calendar.today')}
                    </Button>
                    <Button variant="outline" size="icon" aria-label={t('agenda.calendar.next')} onClick={() => setDate(addDays(date, view === 'day' ? 1 : 7))}>
                        <ChevronRight />
                    </Button>
                </div>
                <h2 className="igr:min-w-0 igr:text-body igr:font-semibold igr:first-letter:uppercase" aria-live="polite">
                    {title}
                </h2>
                <div className="igr:flex igr:w-full igr:flex-wrap igr:items-center igr:gap-2 igr:sm:ml-auto igr:sm:w-auto">
                    <SegmentedControl
                        label={t('agenda.calendar.view')}
                        value={view}
                        onChange={setView}
                        options={[
                            { value: 'day', label: t('agenda.calendar.day') },
                            { value: 'week', label: t('agenda.calendar.week') },
                        ]}
                    />
                    {data.staff.length > 1 ? (
                        <Select value={staff} onChange={(e) => setStaff(e.target.value)} aria-label={t('agenda.calendar.staff')} className="igr:w-auto igr:min-w-0 igr:flex-1 igr:sm:w-44 igr:sm:flex-none">
                            <option value="">{t('agenda.calendar.allStaff')}</option>
                            {data.staff.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </Select>
                    ) : null}
                    <Button onClick={() => setBooking({ at: null })} disabled={!canBook} className="igr:max-sm:w-full">
                        <Plus />
                        {t('agenda.calendar.new')}
                    </Button>
                </div>
            </div>

            {view === 'day' ? (
                <div className="igr:grid igr:grid-cols-7 igr:gap-1" role="group" aria-label={t('agenda.calendar.weekDays')}>
                    {week.days.map((d) => {
                        const n = (groupByDay(all, tz)[d] ?? []).length;
                        return (
                            <button
                                key={d}
                                type="button"
                                aria-pressed={d === date}
                                aria-label={`${fmtDay(d, { weekday: 'long', day: 'numeric' })}: ${n > 0 ? t('agenda.calendar.count', { count: n }) : t('agenda.calendar.free')}`}
                                onClick={() => setDate(d)}
                                className={cn(
                                    'igr:flex igr:flex-col igr:items-center igr:rounded-lg igr:border igr:py-1.5 igr:text-caption igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-3 igr:focus-visible:ring-ring/30',
                                    d === date ? 'igr:border-primary/50 igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:bg-card igr:text-muted-foreground igr:hover:bg-accent',
                                )}
                            >
                                <span className="igr:first-letter:uppercase">{fmtDay(d, { weekday: 'short' }).replace('.', '')}</span>
                                <span className={cn('igr:text-body igr:font-semibold igr:tabular-nums', d === today && d !== date && 'igr:text-primary')}>{fmtDay(d, { day: 'numeric' })}</span>
                                <span className="igr:tabular-nums" aria-hidden>
                                    {n > 0 ? formatNumber(n, workspace.locale) : '·'}
                                </span>
                            </button>
                        );
                    })}
                </div>
            ) : null}

            <ChipGroup label={t('agenda.calendar.filterStatus')} scroll>
                <Chip pressed={status === 'all'} onClick={() => setStatus('all')} count={all.length}>
                    {t('agenda.calendar.allStatuses')}
                </Chip>
                {STATUS_FILTERS.map((s) => (
                    <Chip key={s} pressed={status === s} onClick={() => setStatus(status === s ? 'all' : s)} count={counts[s]}>
                        <span aria-hidden className={cn('igr:size-2 igr:rounded-full', DOT[s])} />
                        {t(`agenda.statusGroup.${s}`)}
                    </Chip>
                ))}
            </ChipGroup>

            {list.isError ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <Skeleton className="igr:h-80 igr:rounded-xl" />
            ) : (
                <>
                    {canBook && days.every((d) => (grouped[d] ?? []).length === 0) ? (
                        <p className="igr:text-support igr:text-muted-foreground">{t(view === 'day' ? 'agenda.calendar.emptyDayHint' : 'agenda.calendar.emptyWeekHint')}</p>
                    ) : null}
                    <HourGrid
                        days={days}
                        byDay={grouped}
                        tz={tz}
                        today={today}
                        hours={hours}
                        now={now}
                        canBook={canBook}
                        staffName={staffName}
                        onSlot={(at) => setBooking({ at })}
                        onOpen={(a) => setOpenId(a.id)}
                        onOpenDay={(d) => {
                            setView('day');
                            setDate(d);
                        }}
                    />
                </>
            )}
            {showBooking ? (
                <BookDialog
                    data={data}
                    tz={tz}
                    today={today}
                    initialContactId={bookFor}
                    initialStart={booking?.at ?? null}
                    onClose={() => {
                        setBooking(null);
                        onBookClosed();
                    }}
                />
            ) : null}
            {opened ? (
                <Dialog open onOpenChange={(o) => !o && setOpenId(null)}>
                    <DialogContent className="igr:max-w-md">
                        <DialogHeader>
                            <DialogTitle>{t('agenda.calendar.appointment')}</DialogTitle>
                            <DialogDescription className="igr:first-letter:uppercase">
                                {fmtDay(localDate(opened.starts_at, tz), { weekday: 'long', day: 'numeric', month: 'long' })} · {localTime(opened.starts_at, tz, i18n.language)} – {localTime(opened.ends_at, tz, i18n.language)}
                            </DialogDescription>
                        </DialogHeader>
                        <AppointmentCard
                            appointment={opened}
                            tz={tz}
                            staff={staffName(opened.staff_id)}
                            onAction={(action) => act(opened, action)}
                            onNotices={() => {
                                setOpenId(null);
                                setNoticesFor(opened.id);
                            }}
                            onChat={() => {
                                setOpenId(null);
                                setChatFor(opened);
                            }}
                            wide
                        />
                    </DialogContent>
                </Dialog>
            ) : null}
            {moving ? <RescheduleDialog data={data} tz={tz} today={today} appointment={moving} onClose={() => setMoving(null)} /> : null}
            {noticesFor !== null ? <NoticesDialog appointmentId={noticesFor} onClose={() => setNoticesFor(null)} /> : null}
            {chatFor?.contact ? <ChatDialog contact={chatFor.contact} onClose={() => setChatFor(null)} /> : null}
        </div>
    );
}

/** ¿El espacio libre empieza dentro de la hora que se tocó en la rejilla? */
export function slotInHour(slot: string, hour: string): boolean {
    const diff = Date.parse(slot) - Date.parse(hour);
    return diff >= 0 && diff < 3_600_000;
}

const DOT: Record<StatusFilter, string> = {
    pending: 'igr:bg-warning',
    confirmed: 'igr:bg-info',
    completed: 'igr:bg-success',
    no_show: 'igr:bg-destructive',
    cancelled: 'igr:bg-muted-foreground/50',
};

/** Una cita: hora, servicio, persona y quién atiende, su estado en palabras y las acciones que aplican a la mano. */
function AppointmentCard({
    appointment: a,
    tz,
    staff,
    onAction,
    onNotices,
    onChat,
    wide = false,
}: {
    appointment: Appointment;
    tz: string;
    staff: string | null;
    onAction: (action: AppointmentAction) => void;
    onNotices: () => void;
    onChat: () => void;
    wide?: boolean;
}) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const canInbox = useCan('useInbox');
    const actions = actionsFor(a);
    // A la mano lo de todos los días (confirmar, asistió, no asistió); reagendar y cancelar en el menú.
    const isQuick = (x: AppointmentAction) => x === 'confirm' || x === 'complete' || x === 'no-show';
    const quick = actions.filter(isQuick);
    const rest = actions.filter((x) => !isQuick(x));
    const group = statusGroup(a.status);
    return (
        <div className={cn('igr:rounded-lg igr:border igr:border-l-4 igr:bg-card igr:p-2.5 igr:text-[13px]', BAR[group], a.status === 'cancelled' && 'igr:opacity-70')}>
            <div className={cn('igr:flex igr:gap-2', wide ? 'igr:items-center' : 'igr:items-start')}>
                <div className={cn('igr:min-w-0 igr:flex-1', wide && 'igr:sm:flex igr:sm:items-center igr:sm:gap-4')}>
                    <p className="igr:font-semibold igr:whitespace-nowrap igr:tabular-nums">
                        {localTime(a.starts_at, tz, i18n.language)}
                        {wide ? <span className="igr:font-normal igr:text-muted-foreground"> – {localTime(a.ends_at, tz, i18n.language)}</span> : null}
                    </p>
                    <div className="igr:min-w-0">
                        <p className="igr:truncate">{a.service?.name ?? '—'}</p>
                        {a.contact ? (
                            <Link to={`/w/${workspace.id}/contactos/${a.contact.id}`} className="igr:block igr:truncate igr:font-medium igr:text-primary igr:hover:underline">
                                {a.contact.name ?? a.contact.phone ?? a.contact.email}
                            </Link>
                        ) : null}
                        {staff ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{t('agenda.calendar.with', { name: staff })}</p> : null}
                    </div>
                </div>
                {/* Siempre hay menú: «Ver avisos» dice qué se le envió al cliente y al equipo (lote 0.4.0). */}
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="ghost" size="icon" className="igr:-mt-1 igr:-mr-1 igr:size-7 igr:shrink-0" aria-label={t('agenda.calendar.actions')}>
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {rest.map((action) => (
                            <DropdownMenuItem key={action} onSelect={() => onAction(action)}>
                                {t(`agenda.calendar.action.${action}`)}
                            </DropdownMenuItem>
                        ))}
                        {rest.length > 0 ? <DropdownMenuSeparator /> : null}
                        <DropdownMenuItem onSelect={onNotices}>
                            <Bell />
                            {t('notices.appointment.action')}
                        </DropdownMenuItem>
                        {a.contact && canInbox ? (
                            <DropdownMenuItem onSelect={onChat}>
                                <MessageSquare />
                                {t('agenda.chat.view')}
                            </DropdownMenuItem>
                        ) : null}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            <div className="igr:mt-2 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <Badge variant={statusTone(a.status)}>{t(`agenda.status.${a.status}`)}</Badge>
                {quick.map((action) => (
                    <Button key={action} size="sm" variant={action === 'no-show' ? 'ghost' : 'outline'} className="igr:h-7 igr:px-2 igr:text-xs" onClick={() => onAction(action)}>
                        {action === 'no-show' ? <UserX /> : <Check />}
                        {t(`agenda.calendar.quick.${action}`)}
                    </Button>
                ))}
            </div>
        </div>
    );
}

function BookDialog({
    data,
    tz,
    today,
    initialContactId,
    initialStart = null,
    onClose,
}: {
    data: BookingOverview;
    tz: string;
    today: string;
    initialContactId: string | null;
    /** La hora que se tocó en la rejilla (K10): se elige el primer espacio libre de esa hora, si lo hay. */
    initialStart?: string | null;
    onClose: () => void;
}) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const { book } = useAgendaMutations(workspace.id);
    const active = data.services.filter((s) => s.active);
    const [service, setService] = useState(active[0]?.id ?? '');
    const [staff, setStaff] = useState('');
    const [start, setStart] = useState('');
    const [chosenStaff, setChosenStaff] = useState<string | null>(null);
    const [contact, setContact] = useState<ContactHit | null>(null);
    const canAddPerson = workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads');
    const [notes, setNotes] = useState('');
    const firstDate = initialStart === null ? today : localDate(initialStart, tz);
    const preferredSlots = useSlots(workspace.id, service, firstDate, staff, initialStart !== null);
    const preferred = initialStart === null ? null : (preferredSlots.data?.data.find((s) => slotInHour(s.start, initialStart)) ?? null);
    // Lo que se eligió a mano gana; si no, el espacio libre de la hora que se tocó.
    const chosenStart = start !== '' ? start : (preferred?.start ?? '');
    const chosenStaffId = start !== '' ? chosenStaff : (preferred?.staff_id ?? null);
    const busyHour = initialStart !== null && start === '' && preferredSlots.isSuccess && preferred === null;
    // Desde el perfil o la ficha del lead («Agendar cita»): la persona ya viene elegida.
    useEffect(() => {
        if (initialContactId === null) return;
        let alive = true;
        api.get<{ id: string; name: string; email: string | null; phone: string | null }>(`${wsPath(workspace.id)}/contacts/${encodeURIComponent(initialContactId)}`)
            .then((c) => {
                if (alive) setContact({ id: c.id, name: c.name, email: c.email, phone: c.phone });
            })
            .catch(() => undefined);
        return () => {
            alive = false;
        };
    }, [initialContactId, workspace.id]);
    const submit = () => {
        if (contact === null) return;
        book.mutate(
            {
                contact_id: contact.id,
                service_id: service,
                start: chosenStart,
                staff_id: chosenStaffId,
                notes: notes.trim() === '' ? undefined : notes.trim(),
            },
            {
                onSuccess: () => {
                    toast.success(t('agenda.book.done'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:top-[6dvh] igr:max-h-[88dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('agenda.book.title')}</DialogTitle>
                    <DialogDescription>{t('agenda.book.description')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    <div>
                        <Label htmlFor="book-contact">{t('agenda.book.contact')}</Label>
                        {/* Si no aparece, se agrega ahí mismo (K1): ya no hace falta crearla antes en Personas. */}
                        <ContactPicker id="book-contact" value={contact} onChange={setContact} canAdd={canAddPerson} />
                    </div>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div>
                            <Label htmlFor="book-service">{t('agenda.book.service')}</Label>
                            <Select
                                id="book-service"
                                className="igr:mt-1"
                                value={service}
                                onChange={(e) => {
                                    setService(e.target.value);
                                    setStart('');
                                }}
                            >
                                {active.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {data.staff.length > 1 ? (
                            <div>
                                <Label htmlFor="book-staff">{t('agenda.book.staff')}</Label>
                                <Select
                                    id="book-staff"
                                    className="igr:mt-1"
                                    value={staff}
                                    onChange={(e) => {
                                        setStaff(e.target.value);
                                        setStart('');
                                    }}
                                >
                                    <option value="">{t('agenda.calendar.anyStaff')}</option>
                                    {data.staff
                                        .filter((s) => s.active)
                                        .map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                </Select>
                            </div>
                        ) : null}
                    </div>
                    {busyHour ? <p className="igr:text-support igr:text-muted-foreground">{t('agenda.book.hourBusy', { time: localTime(initialStart, tz, i18n.language) })}</p> : null}
                    <SlotPicker
                        ws={workspace.id}
                        serviceId={service}
                        staffId={staff}
                        tz={tz}
                        today={today}
                        initialDate={firstDate}
                        value={chosenStart}
                        onChange={(s, st) => {
                            setStart(s);
                            setChosenStaff(st);
                        }}
                    />
                    <div>
                        <Label htmlFor="book-notes">{t('agenda.book.notes')}</Label>
                        <Textarea id="book-notes" className="igr:mt-1" rows={2} value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} />
                    </div>
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={book.isPending} disabled={contact === null || chosenStart === ''}>
                        {t('agenda.book.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function RescheduleDialog({ data, tz, today, appointment, onClose }: { data: BookingOverview; tz: string; today: string; appointment: Appointment; onClose: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const { change } = useAgendaMutations(workspace.id);
    const [start, setStart] = useState('');
    const service = data.services.find((s) => s.id === appointment.service?.id);
    const submit = () =>
        change.mutate(
            { id: appointment.id, action: 'reschedule', start },
            {
                onSuccess: () => {
                    toast.success(t('agenda.calendar.done.reschedule'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:top-[6dvh] igr:max-h-[88dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('agenda.reschedule.title')}</DialogTitle>
                    <DialogDescription>
                        {t('agenda.reschedule.current', {
                            service: appointment.service?.name ?? '—',
                            time: `${localDate(appointment.starts_at, tz)} ${localTime(appointment.starts_at, tz, i18n.language)}`,
                        })}
                    </DialogDescription>
                </DialogHeader>
                {service ? (
                    <SlotPicker ws={workspace.id} serviceId={service.id} staffId={appointment.staff_id ?? ''} tz={tz} today={today} value={start} onChange={(s) => setStart(s)} />
                ) : (
                    <p className="igr:text-[13px] igr:text-muted-foreground">{t('agenda.reschedule.noService')}</p>
                )}
                <p className="igr:text-xs igr:text-muted-foreground">
                    <RefreshCw className="igr:mr-1 igr:inline igr:size-3" />
                    {t('agenda.reschedule.notice')}
                </p>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={change.isPending} disabled={start === ''}>
                        {t('agenda.reschedule.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** «Avisos de esta cita» (lote 0.4.0): qué se le envió al cliente y al equipo y, si algo no salió, por qué. */
/** «Ver el chat» de una cita (K2): los últimos mensajes con la persona y «Abrir chat», con los permisos de la bandeja. */
function ChatDialog({ contact, onClose }: { contact: NonNullable<Appointment['contact']>; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agenda.chat.dialogTitle', { name: contact.name ?? contact.phone ?? contact.email ?? '' })}</DialogTitle>
                    <DialogDescription>{t('agenda.chat.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <ContactChatPeek contactId={contact.id} ns="agenda.chat" />
            </DialogContent>
        </Dialog>
    );
}

function NoticesDialog({ appointmentId, onClose }: { appointmentId: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const notices = useAppointmentNotices(workspace.id, appointmentId);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('notices.appointment.title')}</DialogTitle>
                    <DialogDescription>{t('notices.appointment.description')}</DialogDescription>
                </DialogHeader>
                <NoticeLogList rows={notices.data?.data} loading={notices.isPending} error={notices.isError} />
            </DialogContent>
        </Dialog>
    );
}
