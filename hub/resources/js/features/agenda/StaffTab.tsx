import { ArrowLeftRight, Building2, CalendarSync, CalendarX2, Copy, MoreHorizontal, Pencil, Plus, RefreshCw, Trash2, X } from 'lucide-react';
import { useId, useMemo, useState, type ReactNode } from 'react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { leaveFor } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { TIMEZONES } from '@/features/onboarding/workspaceOptions';
import { SaveBar } from '@/components/SaveBar';
import { useAgendaMutations } from './api';
import { CalendarEventChoice } from './CalendarChange';
import { CalendarGlyph } from './CalendarGlyph';
import { colorFor, copyDay, dayRuns, fromOverrides, fromWeek, nextRange, toOverrides, toWeek, weekSummary, type DateOverride, type DayHours } from './model';
import { GeneralHours } from './GeneralHours';
import { ColorPicker } from './ServiceEditor';
import { calendarChoices } from './meetings';
import { RemoveStaffDialog } from './RemoveStaffDialog';
import type { BookingOverview, CalendarProvider, Staff } from './types';

type Range = { start: string; end: string };

/** Agregar, quitar y copiar salen al pasar el mouse por su fila, con el teclado o con su menú abierto; con el dedo, siempre (0.84.0). */
const REVEAL =
    'igr:transition-opacity igr:pointer-fine:opacity-0 igr:pointer-fine:group-hover/row:opacity-100 igr:pointer-fine:group-focus-within/row:opacity-100 igr:pointer-fine:has-[[data-state=open]]:opacity-100';

/**
 * Personas y horarios, como la disponibilidad de Cal.com: a la izquierda el horario del negocio y cada persona con un
 * resumen («Lun – vie · 9:00 – 17:00»); a la derecha la semana de quien elijas, con varias franjas por día, copiar un
 * día a otros y las fechas especiales (días libres o con otro horario). Una persona sin horario propio usa el del
 * negocio.
 */
export function StaffTab({ data, first = null }: { data: BookingOverview; first?: string | null }) {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<string | null>(first); // null = horario del negocio
    const [editing, setEditing] = useState<Staff | 'new' | null>(null);
    const people = data.staff.filter((s) => s.active);
    const current = selected === null ? null : (people.find((s) => s.id === selected) ?? null);

    return (
        <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[17rem_minmax(0,1fr)]">
            <nav aria-label={t('agenda.staff.title')} className="igr:space-y-1">
                <ScheduleItem
                    selected={selected === null}
                    onClick={() => leaveFor(() => setSelected(null))}
                    leading={
                        <span className="igr:grid igr:size-7 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-muted-foreground">
                            <Building2 className="igr:size-3.5" aria-hidden />
                        </span>
                    }
                    title={t('agenda.staff.business')}
                    summary={<Summary data={data} staffId={null} />}
                />
                {people.map((s) => (
                    <ScheduleItem
                        key={s.id}
                        selected={selected === s.id}
                        onClick={() => leaveFor(() => setSelected(s.id))}
                        leading={
                            <span className="igr:relative igr:shrink-0">
                                <Avatar name={s.name} seed={s.id} size="sm" />
                                <span aria-hidden className="igr:absolute igr:-right-0.5 igr:-bottom-0.5 igr:size-2.5 igr:rounded-full igr:ring-2 igr:ring-background" style={{ background: colorFor(s.id, s.color) }} />
                            </span>
                        }
                        title={s.name}
                        badge={
                            s.calendar_status === 'reconnect' ? (
                                <CalendarSync className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" role="img" aria-label={t('agenda.staff.reconnect.short')} />
                            ) : null
                        }
                        summary={<Summary data={data} staffId={s.id} />}
                    />
                ))}
                {data.can_manage ? (
                    <Button variant="ghost" size="sm" className="igr:mt-1 igr:w-full igr:justify-start igr:text-muted-foreground" onClick={() => setEditing('new')}>
                        <Plus />
                        {t('agenda.staff.add')}
                    </Button>
                ) : null}
                <CalendarEventChoice data={data} />
            </nav>
            <HoursEditor key={current?.id ?? 'business'} data={data} staff={current} onEdit={() => current && setEditing(current)} onRemoved={() => setSelected(null)} />
            {editing !== null ? (
                <StaffEditor
                    staff={editing === 'new' ? null : editing}
                    defaultTz={data.timezone}
                    onClose={(created) => {
                        setEditing(null);
                        if (created) setSelected(created);
                    }}
                />
            ) : null}
        </div>
    );
}

function ScheduleItem({
    selected,
    onClick,
    leading,
    title,
    badge = null,
    summary,
}: {
    selected: boolean;
    onClick: () => void;
    leading: ReactNode;
    title: string;
    badge?: ReactNode;
    summary: ReactNode;
}) {
    return (
        <button
            type="button"
            aria-current={selected ? 'true' : undefined}
            onClick={onClick}
            className={cn(
                'igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-2.5 igr:py-2 igr:text-left igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40',
                selected ? 'igr:bg-accent' : 'igr:hover:bg-accent/60',
            )}
        >
            {leading}
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:flex igr:items-center igr:gap-1.5">
                    <span className="igr:truncate igr:text-support igr:font-medium">{title}</span>
                    {badge}
                </span>
                <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{summary}</span>
            </span>
        </button>
    );
}

/** «Lun – vie · 9:00 – 17:00», «5 días a la semana», «Horario del negocio» o «Sin horario». */
function Summary({ data, staffId }: { data: BookingOverview; staffId: string | null }) {
    const { t } = useTranslation();
    if (staffId !== null && !data.availability.some((r) => r.staff_id === staffId)) return <>{t('agenda.hours.usesBusinessShort')}</>;
    return <>{weekText(t, toWeek(data.availability, staffId).week)}</>;
}

function weekText(t: TFunction, week: DayHours[]): string {
    const { days, same } = weekSummary(week);
    if (days.length === 0) return t('agenda.hours.none');
    const short = (d: number) => t(`agenda.weekdayShort.${d}`);
    const runs = dayRuns(days)
        .map(([a, b]) => (a === b ? short(a) : b === a + 1 ? `${short(a)}, ${short(b)}` : `${short(a)} – ${short(b)}`))
        .join(', ')
        .toLowerCase()
        .replace(/^\p{L}/u, (c) => c.toUpperCase());
    const hours = same ? same.map((r) => `${r.start} – ${r.end}`).join(', ') : t('agenda.hours.varies');
    return `${runs} · ${hours}`;
}

function HoursEditor({ data, staff, onEdit, onRemoved }: { data: BookingOverview; staff: Staff | null; onEdit: () => void; onRemoved: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveAvailability, connectCalendar, disconnectCalendar } = useAgendaMutations(workspace.id);
    const choices = calendarChoices(data.calendars);
    const provider = staff?.calendar_connected ? (staff.calendar_provider ?? 'google') : null;
    // Google o Microsoft dejaron de aceptar el acceso, o no deja leer lo ocupado: las dos cosas se arreglan al volver a conectarlo.
    const broken = staff?.calendar_status === 'reconnect';
    const [changing, setChanging] = useState(false);
    const connect = (id: string, to: CalendarProvider) =>
        connectCalendar.mutate({ id, provider: to }, { onSuccess: (res) => window.location.assign(res.url), onError: (e) => toast.error(errorMessage(e, t)) });
    const staffId = staff?.id ?? null;
    const hasOwn = staffId === null ? data.hours.own : data.availability.some((r) => r.staff_id === staffId);
    // Sin horario propio, el editor arranca con una copia: una persona, de la semana del negocio (sin sus fechas
    // especiales); el negocio, de la de Tu negocio (0.84.0).
    const initial = useMemo(() => {
        if (staffId === null || hasOwn) return toWeek(data.availability, staffId);
        return { week: toWeek(data.availability, null).week, exceptions: [] };
    }, [data.availability, staffId, hasOwn]);
    const [own, setOwn] = useState(hasOwn);
    const [week, setWeek] = useState<DayHours[]>(initial.week);
    const [overrides, setOverrides] = useState<DateOverride[]>(() => toOverrides(initial.exceptions));
    const [dirty, setDirty] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [disconnecting, setDisconnecting] = useState(false);
    const manage = data.can_manage;
    const name = staff?.name ?? t('agenda.staff.business');
    const edit = (fn: (w: DayHours[]) => DayHours[]) => {
        setWeek(fn);
        setDirty(true);
    };
    const update = (weekday: number, fn: (d: DayHours) => DayHours) => edit((w) => w.map((d) => (d.weekday === weekday ? fn(d) : d)));
    const dayActions = (day: DayHours) => (
        <>
            <Button
                variant="ghost"
                size="icon"
                className="igr:size-8"
                aria-label={t('agenda.hours.addRange')}
                title={t('agenda.hours.addRange')}
                disabled={day.ranges.length >= 4}
                onClick={() => update(day.weekday, (d) => ({ ...d, ranges: [...d.ranges, nextRange(d.ranges)] }))}
            >
                <Plus />
            </Button>
            <CopyMenu weekday={day.weekday} onCopy={(to) => edit((w) => copyDay(w, day.weekday, to))} />
        </>
    );
    const editOverrides = (fn: (o: DateOverride[]) => DateOverride[]) => {
        setOverrides(fn);
        setDirty(true);
    };

    const fmtDate = (d: string) => new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${d}T12:00:00Z`));

    const save = () => {
        // Sin horario propio no se mandan franjas: una persona sigue el del negocio y el negocio, el de Tu negocio (con sus fechas especiales).
        const { rows, error } = own ? fromWeek(week) : { rows: [], error: null };
        if (error) {
            toast.error(t(`agenda.hours.error.${error.message}`, { day: t(`agenda.weekday.${error.weekday}`) }));
            return;
        }
        const special = own || staffId === null ? fromOverrides(overrides) : { exceptions: [], error: null };
        if (special.error) {
            toast.error(t(`agenda.hours.error.${special.error.message}`, { day: fmtDate(special.error.date) }));
            return;
        }
        if (own && rows.length === 0) {
            toast.error(t(staffId === null ? 'agenda.hours.error.noneBusiness' : 'agenda.hours.error.none'));
            return;
        }
        saveAvailability.mutate(
            { staff_id: staffId, rows, exceptions: special.exceptions },
            {
                onSuccess: () => {
                    toast.success(t('agenda.hours.saved'));
                    setDirty(false);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    useUnsaved(dirty, save, { within: ['pestana'] });

    // Lo que se guardó: «Descartar» vuelve a esto.
    const discard = () => {
        setOwn(hasOwn);
        setWeek(initial.week);
        setOverrides(toOverrides(initial.exceptions));
        setDirty(false);
    };
    const facts = staff ? [staff.email, staff.timezone !== data.timezone ? staff.timezone.replace(/_/g, ' ') : null].filter(Boolean).join(' · ') : t('agenda.staff.businessHelp');

    return (
        <div className="igr:min-w-0">
            <Card>
                <CardHeading
                    title={t('agenda.hours.title', { name })}
                    description={
                        staff && provider !== null && !broken ? (
                            <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                                {facts !== '' ? <span>{facts}</span> : null}
                                <span className="igr:flex igr:items-center igr:gap-1.5">
                                    <CalendarGlyph provider={provider} />
                                    <span title={staff.calendar_email ?? undefined}>{t(`agenda.staff.calendarOn.${provider}`)}</span>
                                </span>
                                {provider === 'microsoft' && staff.teams === false ? (
                                    <Badge variant="warning" title={t('agenda.staff.noTeamsHelp')}>
                                        {t('agenda.staff.noTeams')}
                                    </Badge>
                                ) : null}
                            </span>
                        ) : (
                            facts || undefined
                        )
                    }
                    action={
                        staff && manage ? (
                            <>
                                {provider !== null ? null : choices.length === 1 && choices[0] ? (
                                    <Button size="sm" variant="outline" className="igr:max-sm:hidden" loading={connectCalendar.isPending} onClick={() => choices[0] && connect(staff.id, choices[0])}>
                                        <CalendarGlyph provider={choices[0]} />
                                        {t(`agenda.staff.connectProvider.${choices[0]}`)}
                                    </Button>
                                ) : choices.length > 1 ? (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button size="sm" variant="outline" className="igr:max-sm:hidden" loading={connectCalendar.isPending}>
                                                <CalendarSync />
                                                {t('agenda.staff.connectCalendar')}
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            {choices.map((p) => (
                                                <DropdownMenuItem key={p} onSelect={() => connect(staff.id, p)}>
                                                    <CalendarGlyph provider={p} />
                                                    {t(`agenda.staff.provider.${p}`)}
                                                </DropdownMenuItem>
                                            ))}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                ) : null}
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="ghost" size="icon" className="igr:size-8" aria-label={t('agenda.staff.more', { name: staff.name })}>
                                            <MoreHorizontal />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem onSelect={onEdit}>
                                            <Pencil />
                                            {t('agenda.staff.edit')}
                                        </DropdownMenuItem>
                                        {provider !== null ? (
                                            <>
                                                {choices.includes(provider) ? (
                                                    <DropdownMenuItem onSelect={() => connect(staff.id, provider)}>
                                                        <RefreshCw />
                                                        {t('agenda.staff.reconnect.action')}
                                                    </DropdownMenuItem>
                                                ) : null}
                                                {choices.length > 0 ? (
                                                    <DropdownMenuItem onSelect={() => setChanging(true)}>
                                                        <ArrowLeftRight />
                                                        {t('agenda.staff.change.action')}
                                                    </DropdownMenuItem>
                                                ) : null}
                                                <DropdownMenuItem onSelect={() => setDisconnecting(true)}>
                                                    <CalendarX2 />
                                                    {t(`agenda.staff.disconnectProvider.${provider}`)}
                                                </DropdownMenuItem>
                                            </>
                                        ) : (
                                            choices.map((p) => (
                                                <DropdownMenuItem key={p} className="igr:sm:hidden" onSelect={() => connect(staff.id, p)}>
                                                    <CalendarGlyph provider={p} />
                                                    {t(`agenda.staff.connectProvider.${p}`)}
                                                </DropdownMenuItem>
                                            ))
                                        )}
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem className="igr:text-destructive" onSelect={() => setRemoving(true)}>
                                            <Trash2 />
                                            {t('agenda.staff.remove')}
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </>
                        ) : undefined
                    }
                />

                <div className="igr:space-y-5 igr:border-t igr:p-4 igr:sm:p-5">
                    {staff && provider !== null && (broken || staff.busy_problem) ? (
                        !broken && staff.busy_problem === 'down' ? (
                            <Callout tone="warning" title={t('agenda.staff.down.title', { name: t(`agenda.staff.provider.${provider}`) })}>
                                {t('agenda.staff.down.body')}
                            </Callout>
                        ) : (
                            <Callout
                                tone="warning"
                                title={broken ? t('agenda.staff.reconnect.title', { name: t(`agenda.staff.provider.${provider}`) }) : t('agenda.staff.noBusy')}
                                action={
                                    manage && choices.includes(provider) ? (
                                        <Button size="sm" loading={connectCalendar.isPending} onClick={() => connect(staff.id, provider)}>
                                            {t('agenda.staff.reconnect.action')}
                                        </Button>
                                    ) : undefined
                                }
                            >
                                {broken ? t('agenda.staff.reconnect.body') : t('agenda.staff.noBusyHelp')}
                            </Callout>
                        )
                    ) : null}
                    {manage ? (
                        <SegmentedControl
                            size="sm"
                            label={t('agenda.hours.which')}
                            value={own ? 'own' : 'business'}
                            onChange={(v) => {
                                setOwn(v === 'own');
                                setDirty(true);
                            }}
                            options={[
                                { value: 'business', label: t(staff ? 'agenda.hours.useBusiness' : 'agenda.hours.useGeneral') },
                                { value: 'own', label: t(staff ? 'agenda.hours.useOwn' : 'agenda.hours.useOther') },
                            ]}
                        />
                    ) : null}
                    {staff ? null : <GeneralHours hours={data.hours} own={own} />}
                    {!own ? (
                        staff ? (
                            <p className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-support igr:text-muted-foreground">{t('agenda.hours.usesBusiness')}</p>
                        ) : (
                            <Overrides person={null} overrides={overrides} manage={manage} fmtDate={fmtDate} onChange={editOverrides} />
                        )
                    ) : (
                        <>
                            <ul className="igr:divide-y igr:divide-border/70">
                                {week.map((day) => (
                                    <li key={day.weekday} className="igr:group/row igr:flex igr:items-start igr:gap-3 igr:py-2.5 igr:first:pt-0 igr:last:pb-0 igr:max-sm:flex-col igr:max-sm:gap-1.5">
                                        <div className="igr:flex igr:h-9 igr:w-32 igr:shrink-0 igr:items-center igr:max-sm:w-full igr:max-sm:justify-between">
                                            <Switch
                                                size="sm"
                                                checked={day.open}
                                                disabled={!manage}
                                                onCheckedChange={(open) => update(day.weekday, (d) => ({ ...d, open }))}
                                                label={<span className="igr:font-medium">{t(`agenda.weekday.${day.weekday}`)}</span>}
                                            />
                                            {/* En el celular «+» y «Copiar» van junto al día: las horas ocupan el ancho. */}
                                            {manage && day.open ? <div className={cn('igr:flex igr:items-center igr:sm:hidden', REVEAL)}>{dayActions(day)}</div> : null}
                                        </div>
                                        {day.open ? (
                                            <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5">
                                                {day.ranges.map((r, i) => (
                                                    <RangeRow
                                                        key={i}
                                                        range={r}
                                                        disabled={!manage}
                                                        onChange={(next) => update(day.weekday, (d) => ({ ...d, ranges: d.ranges.map((x, j) => (j === i ? next : x)) }))}
                                                        onRemove={day.ranges.length > 1 && manage ? () => update(day.weekday, (d) => ({ ...d, ranges: d.ranges.filter((_, j) => j !== i) })) : null}
                                                        extra={i === 0 && manage ? dayActions(day) : null}
                                                    />
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="igr:flex igr:h-9 igr:min-w-0 igr:flex-1 igr:items-center igr:text-support igr:text-muted-foreground">{t('agenda.hours.closed')}</p>
                                        )}
                                    </li>
                                ))}
                            </ul>

                            <Overrides person={staff?.name ?? null} overrides={overrides} manage={manage} fmtDate={fmtDate} onChange={editOverrides} holidays />
                        </>
                    )}
                </div>
            </Card>
            {manage ? <SaveBar dirty={dirty} saving={saveAvailability.isPending} onSave={save} onDiscard={discard} /> : null}
            {staff && provider !== null ? (
                <ChangeCalendarDialog
                    open={changing}
                    onOpenChange={setChanging}
                    name={staff.name}
                    current={provider}
                    broken={broken}
                    choices={choices}
                    loading={connectCalendar.isPending}
                    onPick={(to) => connect(staff.id, to)}
                />
            ) : null}
            {staff && provider !== null ? (
                <ConfirmDialog
                    open={disconnecting}
                    onOpenChange={setDisconnecting}
                    tone="danger"
                    title={t('agenda.staff.disconnectTitle', { name: staff.name })}
                    description={t('agenda.staff.disconnectHelp', { calendar: t(`agenda.staff.provider.${provider}`) })}
                    confirmLabel={t('agenda.staff.disconnect')}
                    loading={disconnectCalendar.isPending}
                    onConfirm={() =>
                        disconnectCalendar.mutate(staff.id, {
                            onSuccess: () => toast.success(t('agenda.staff.calendarDisconnected', { name: t(`agenda.staff.provider.${provider}`) })),
                            onError: (e) => toast.error(errorMessage(e, t)),
                            onSettled: () => setDisconnecting(false),
                        })
                    }
                />
            ) : null}
            {staff && removing ? (
                <RemoveStaffDialog
                    staff={staff}
                    people={data.staff}
                    tz={data.timezone}
                    onClose={() => setRemoving(false)}
                    onRemoved={() => {
                        setRemoving(false);
                        onRemoved();
                    }}
                />
            ) : null}
        </div>
    );
}

/** Cambiar el calendario de una persona por otro o por el de otra cuenta (0.77.0): dice qué pasa con sus citas antes de ir a Google o Microsoft. */
function ChangeCalendarDialog({
    open,
    onOpenChange,
    name,
    current,
    broken,
    choices,
    loading,
    onPick,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    name: string;
    current: CalendarProvider;
    broken: boolean;
    choices: CalendarProvider[];
    loading: boolean;
    onPick: (to: CalendarProvider) => void;
}) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('agenda.staff.change.title', { name })}</DialogTitle>
                    <DialogDescription>{t(broken ? 'agenda.staff.change.bodyBroken' : 'agenda.staff.change.body')}</DialogDescription>
                </DialogHeader>
                <p className="igr:text-support igr:text-muted-foreground">{t('agenda.staff.change.links')}</p>
                <div className="igr:mt-4 igr:grid igr:gap-2">
                    {choices.map((p) => (
                        <Button key={p} type="button" variant="outline" className="igr:justify-start" disabled={loading} onClick={() => onPick(p)}>
                            <CalendarGlyph provider={p} />
                            {p === current ? t('agenda.staff.change.other', { name: t(`agenda.staff.provider.${p}`) }) : t(`agenda.staff.provider.${p}`)}
                        </Button>
                    ))}
                </div>
            </DialogContent>
        </Dialog>
    );
}

function RangeRow({
    range,
    disabled,
    onChange,
    onRemove,
    extra = null,
}: {
    range: Range;
    disabled: boolean;
    onChange: (r: Range) => void;
    onRemove: (() => void) | null;
    extra?: ReactNode;
}) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:items-center igr:gap-1.5">
            <Input type="time" step={300} className="igr:h-9 igr:w-[7.25rem] igr:tabular-nums igr:max-sm:w-auto igr:max-sm:min-w-0 igr:max-sm:flex-1" value={range.start} disabled={disabled} aria-label={t('agenda.hours.from')} onChange={(e) => onChange({ ...range, start: e.target.value })} />
            <span aria-hidden className="igr:text-muted-foreground">
                –
            </span>
            <Input type="time" step={300} className="igr:h-9 igr:w-[7.25rem] igr:tabular-nums igr:max-sm:w-auto igr:max-sm:min-w-0 igr:max-sm:flex-1" value={range.end} disabled={disabled} aria-label={t('agenda.hours.to')} onChange={(e) => onChange({ ...range, end: e.target.value })} />
            {/* El lugar de la X se guarda aunque no haya (una sola franja): así «+» y «Copiar» quedan alineados. */}
            {onRemove ? (
                <Button variant="ghost" size="icon" className={cn('igr:size-8 igr:shrink-0', REVEAL)} aria-label={t('agenda.hours.removeRange')} onClick={onRemove}>
                    <X />
                </Button>
            ) : extra ? (
                <span aria-hidden className="igr:size-8 igr:shrink-0 igr:max-sm:hidden" />
            ) : null}
            {extra ? <div className={cn('igr:flex igr:shrink-0 igr:items-center igr:max-sm:hidden', REVEAL)}>{extra}</div> : null}
        </div>
    );
}

/** «Copiar a…»: el horario de un día a todos los días, de lunes a viernes, al fin de semana o a uno en particular. */
function CopyMenu({ weekday, onCopy }: { weekday: number; onCopy: (to: number[]) => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" className="igr:size-8" aria-label={t('agenda.hours.copy', { day: t(`agenda.weekday.${weekday}`) })} title={t('agenda.hours.copyShort')}>
                    <Copy />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>{t('agenda.hours.copyTo')}</DropdownMenuLabel>
                <DropdownMenuItem onSelect={() => onCopy([1, 2, 3, 4, 5, 6, 7])}>{t('agenda.hours.copyAll')}</DropdownMenuItem>
                <DropdownMenuItem onSelect={() => onCopy([1, 2, 3, 4, 5])}>{t('agenda.hours.copyWeekdays')}</DropdownMenuItem>
                <DropdownMenuSeparator />
                {[1, 2, 3, 4, 5, 6, 7]
                    .filter((d) => d !== weekday)
                    .map((d) => (
                        <DropdownMenuItem key={d} onSelect={() => onCopy([d])}>
                            {t(`agenda.weekday.${d}`)}
                        </DropdownMenuItem>
                    ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Las fechas especiales: un día libre (o festivo que sí abres) o con otro horario, con una o varias franjas. Con `holidays` dice que los
 * festivos se cierran solos (con el de Tu negocio, eso lo dice su horario).
 */
function Overrides({ person, overrides, manage, fmtDate, onChange, holidays = false }: { person: string | null; overrides: DateOverride[]; manage: boolean; fmtDate: (d: string) => string; onChange: (fn: (o: DateOverride[]) => DateOverride[]) => void; holidays?: boolean }) {
    const { t } = useTranslation();
    const id = useId();
    const [newDate, setNewDate] = useState('');
    const set = (date: string, fn: (o: DateOverride) => DateOverride) => onChange((list) => list.map((o) => (o.date === date ? fn(o) : o)));
    return (
        <div className="igr:border-t igr:pt-4">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <h3 className="igr:text-body igr:font-semibold">{t('agenda.hours.exceptions')}</h3>
                    <p className="igr:text-support igr:text-muted-foreground">{t('agenda.hours.exceptionsHelp')} {person === null ? t('agenda.hours.closesTeam') : t('agenda.hours.closesPerson', { name: person })}</p>
                </div>
                {manage ? (
                    <div className="igr:flex igr:items-center igr:gap-1.5">
                        <Label htmlFor={`${id}-date`} className="igr:sr-only">
                            {t('agenda.hours.exceptionDate')}
                        </Label>
                        <Input id={`${id}-date`} type="date" className="igr:h-8 igr:w-40" value={newDate} onChange={(e) => setNewDate(e.target.value)} />
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={newDate === '' || overrides.some((o) => o.date === newDate)}
                            onClick={() => {
                                onChange((list) => [...list, { date: newDate, closed: true, ranges: [] }].sort((a, b) => a.date.localeCompare(b.date)));
                                setNewDate('');
                            }}
                        >
                            <Plus />
                            {t('agenda.hours.addException')}
                        </Button>
                    </div>
                ) : null}
            </div>
            {overrides.length > 0 ? (
                <ul className="igr:mt-3 igr:divide-y igr:divide-border/70">
                    {overrides.map((o) => (
                        <li key={o.date} className="igr:group/row igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:py-2">
                            <span className="igr:flex igr:h-9 igr:w-36 igr:shrink-0 igr:items-center igr:text-support igr:font-medium igr:tabular-nums igr:first-letter:uppercase igr:max-sm:w-auto">{fmtDate(o.date)}</span>
                            <div className="igr:flex igr:h-9 igr:shrink-0 igr:items-center">
                                <Switch
                                    size="sm"
                                    checked={!o.closed}
                                    disabled={!manage}
                                    onCheckedChange={(open) => set(o.date, (x) => ({ ...x, closed: !open, ranges: open && x.ranges.length === 0 ? [{ start: '09:00', end: '13:00' }] : x.ranges }))}
                                    label={t(o.closed ? 'agenda.hours.closedDay' : 'agenda.hours.openDay')}
                                />
                            </div>
                            {!o.closed ? (
                                <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5 igr:max-sm:order-last igr:max-sm:basis-full">
                                    {o.ranges.map((r, i) => (
                                        <RangeRow
                                            key={i}
                                            range={r}
                                            disabled={!manage}
                                            onChange={(next) => set(o.date, (x) => ({ ...x, ranges: x.ranges.map((y, j) => (j === i ? next : y)) }))}
                                            onRemove={o.ranges.length > 1 && manage ? () => set(o.date, (x) => ({ ...x, ranges: x.ranges.filter((_, j) => j !== i) })) : null}
                                        />
                                    ))}
                                    {manage && o.ranges.length < 4 ? (
                                        <Button variant="ghost" size="sm" className="igr:-ml-2" onClick={() => set(o.date, (x) => ({ ...x, ranges: [...x.ranges, nextRange(x.ranges)] }))}>
                                            <Plus />
                                            {t('agenda.hours.addRange')}
                                        </Button>
                                    ) : null}
                                </div>
                            ) : (
                                <span className="igr:flex-1" />
                            )}
                            {manage ? (
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    className={cn('igr:size-8 igr:shrink-0 igr:self-center', REVEAL)}
                                    aria-label={t('agenda.hours.removeException')}
                                    onClick={() => onChange((list) => list.filter((x) => x.date !== o.date))}
                                >
                                    <Trash2 />
                                </Button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}
            {holidays ? <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">{t('agenda.hours.holidays')}</p> : null}
        </div>
    );
}

/** Agregar o editar a una persona: nombre, correo (avisos y Google), zona horaria y color en el calendario. */
function StaffEditor({ staff, defaultTz, onClose }: { staff: Staff | null; defaultTz: string; onClose: (created?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveStaff } = useAgendaMutations(workspace.id);
    const [name, setName] = useState(staff?.name ?? '');
    const [email, setEmail] = useState(staff?.email ?? '');
    const [timezone, setTimezone] = useState(staff?.timezone ?? defaultTz);
    const [color, setColor] = useState<string | null>(staff?.color ?? null);
    const zones = TIMEZONES.includes(timezone) ? TIMEZONES : [timezone, ...TIMEZONES];
    const submit = () =>
        saveStaff.mutate(
            { id: staff?.id ?? null, data: { name: name.trim(), email: email.trim() === '' ? null : email.trim(), timezone, color } },
            {
                onSuccess: (saved) => {
                    toast.success(t(staff ? 'agenda.staff.saved' : 'agenda.staff.added'));
                    onClose(staff ? undefined : saved.id);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right">
                <SheetHeader>
                    <SheetTitle>{staff ? t('agenda.staff.edit') : t('agenda.staff.add')}</SheetTitle>
                    <SheetDescription>{t('agenda.staff.editorHelp')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-4 igr:overflow-y-auto">
                    <Field label={t('agenda.staff.name')}>
                        {(field) => <Input {...field} value={name} maxLength={120} autoFocus onChange={(e) => setName(e.target.value)} />}
                    </Field>
                    <Field label={t('agenda.staff.email')} optional hint={t('agenda.staff.emailHelp')}>
                        {(field) => <Input {...field} type="email" value={email} onChange={(e) => setEmail(e.target.value)} />}
                    </Field>
                    <Field label={t('agenda.staff.timezone')}>
                        {(field) => (
                            <Select {...field} value={timezone} onChange={(e) => setTimezone(e.target.value)}>
                                {zones.map((z) => (
                                    <option key={z} value={z}>
                                        {z.replace(/_/g, ' ')}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                    <fieldset>
                        <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.editor.color')}</legend>
                        <ColorPicker value={color} auto={colorFor(staff?.id ?? name, null)} onChange={setColor} />
                    </fieldset>
                </SheetBody>
                <SheetFooter>
                    <Button variant="ghost" onClick={() => onClose()}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={saveStaff.isPending} disabled={name.trim().length < 2}>
                        {staff ? t('agenda.staff.save') : t('agenda.staff.add')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
