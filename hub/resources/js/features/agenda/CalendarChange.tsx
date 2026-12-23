import { CalendarSync } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { dateTimeFormat } from '@/lib/intlCache';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useAgendaMutations } from './api';
import { useCalendarChanges, useKeepAppointment } from './calendarChangeApi';
import type { Appointment, BookingOverview, CalendarEventContent, Staff } from './types';

/** Cuántas se listan arriba del calendario; al decidir una, aparece la siguiente. */
const SHOWN = 4;

function useWhen(tz: string) {
    const { i18n } = useTranslation();
    return (iso: string) => dateTimeFormat(i18n.language, { timeZone: tz, weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(new Date(iso));
}

/**
 * Arriba del calendario: las citas que alguien movió o borró en su Google Calendar u Outlook (0.80.0). La agenda no las
 * cambia sola ni le escribe al cliente: cada una abre su cita, donde se decide.
 */
export function CalendarChangesNotice({ data, tz, onOpen }: { data: BookingOverview; tz: string; onOpen: (a: Appointment) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = useWhen(tz);
    const changes = useCalendarChanges(workspace.id, data.staff.some((s) => s.calendar_connected)).data?.data ?? [];
    if (changes.length === 0) return null;
    return (
        <Callout tone="warning" icon={CalendarSync} title={t('agenda.calendarChange.pending', { count: changes.length })}>
            <ul className="igr:mt-1 igr:space-y-1">
                {changes.slice(0, SHOWN).map((a) => (
                    <li key={a.id}>
                        <button type="button" onClick={() => onOpen(a)} className="igr:rounded igr:text-left igr:underline-offset-2 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40">
                            <span className="igr:font-medium igr:text-foreground">{a.contact?.name ?? a.contact?.phone ?? a.contact?.email ?? t('agenda.calendar.noContact')}</span>
                            {' · '}
                            {a.calendar_change?.kind === 'moved' && a.calendar_change.start !== null
                                ? t('agenda.calendarChange.fromTo', { from: when(a.starts_at), to: when(a.calendar_change.start) })
                                : t('agenda.calendarChange.gone', { from: when(a.starts_at) })}
                        </button>
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

/** Arriba del calendario: de quién no se está viendo lo ocupado porque su calendario lleva rato sin responder (0.84.0). */
export function CalendarDownNotice({ staff }: { staff: Staff[] }) {
    const { t, i18n } = useTranslation();
    const down = staff.filter((s) => s.active && s.busy_problem === 'down');
    if (down.length === 0) return null;
    const names = new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(down.map((s) => s.name));
    return (
        <Callout tone="warning" icon={CalendarSync} title={t('agenda.staff.down.of', { count: down.length, names })}>
            {t('agenda.staff.down.body')}
        </Callout>
    );
}

/** En la cita: qué pasó en el calendario y «¿Aviso al cliente y la muevo?». Moverla o cancelarla es lo mismo que a mano. */
export function CalendarChangeQuestion({
    appointment: a,
    tz,
    busy,
    onMove,
    onCancel,
}: {
    appointment: Appointment;
    tz: string;
    busy: boolean;
    onMove: (start: string) => void;
    onCancel: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = useWhen(tz);
    const keep = useKeepAppointment(workspace.id);
    const [now] = useState(() => Date.now());
    const change = a.calendar_change;
    if (!change) return null;
    const moved = change.kind === 'moved' && change.start !== null ? change.start : null;
    const past = moved !== null && Date.parse(moved) <= now;
    return (
        <Callout tone="warning" icon={CalendarSync} title={t(moved !== null ? 'agenda.calendarChange.movedTitle' : 'agenda.calendarChange.deletedTitle')}>
            <p>{moved !== null ? t(past ? 'agenda.calendarChange.movedPast' : 'agenda.calendarChange.movedAsk', { to: when(moved) }) : t('agenda.calendarChange.deletedAsk')}</p>
            <p className="igr:mt-1 igr:text-caption">{t(change.new_link ? 'agenda.calendarChange.keepNewLink' : 'agenda.calendarChange.keepHelp')}</p>
            <div className="igr:mt-2.5 igr:flex igr:flex-wrap igr:gap-2">
                {moved !== null && !past ? (
                    <Button size="sm" loading={busy} onClick={() => onMove(moved)}>
                        {t('agenda.calendarChange.move')}
                    </Button>
                ) : null}
                {moved === null ? (
                    <Button size="sm" variant="outline" disabled={busy || keep.isPending} onClick={onCancel}>
                        {t('agenda.calendarChange.cancel')}
                    </Button>
                ) : null}
                <Button
                    size="sm"
                    variant="outline"
                    loading={keep.isPending}
                    disabled={busy}
                    onClick={() => keep.mutate(a.id, { onSuccess: () => toast.success(t('agenda.calendarChange.kept')), onError: (e) => toast.error(errorMessage(e, t)) })}
                >
                    {t('agenda.calendarChange.keep')}
                </Button>
            </div>
        </Callout>
    );
}

const EVENT_CONTENT: readonly CalendarEventContent[] = ['invite', 'details', 'service'];

/** Qué lleva el evento de la cita en Google Calendar u Outlook: con quién es, quién atiende y si se les invita (0.80.0). */
export function CalendarEventChoice({ data }: { data: BookingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveSettings } = useAgendaMutations(workspace.id);
    if (!data.staff.some((s) => s.calendar_connected)) return null;
    const value = data.settings.calendar_event ?? 'invite';
    return (
        <div className="igr:space-y-1.5 igr:border-t igr:px-2.5 igr:pt-3">
            <Label htmlFor="calendar-event">{t('agenda.calendarChange.event.label')}</Label>
            <Select
                id="calendar-event"
                value={value}
                disabled={!data.can_manage || saveSettings.isPending}
                aria-describedby="calendar-event-help"
                onChange={(e) =>
                    saveSettings.mutate({ calendar_event: e.target.value as CalendarEventContent }, { onSuccess: () => toast.success(t('agenda.calendarChange.event.saved')), onError: (err) => toast.error(errorMessage(err, t)) })
                }
            >
                {EVENT_CONTENT.map((v) => (
                    <option key={v} value={v}>
                        {t(`agenda.calendarChange.event.${v}`)}
                    </option>
                ))}
            </Select>
            <p id="calendar-event-help" className="igr:text-caption igr:text-muted-foreground">
                {t(`agenda.calendarChange.event.${value}Help`)}
            </p>
        </div>
    );
}
