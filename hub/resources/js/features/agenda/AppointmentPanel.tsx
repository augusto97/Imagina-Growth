import { ArrowLeft, Banknote, Bell, CalendarCheck, CalendarClock, Check, Clock, Link2, MapPin, MessageSquare, NotebookPen, Phone, Ticket, UserRound, UserX, Video, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { ContactChatPeek } from '@/features/inbox/ChatPeek';
import { useAppointmentNotices } from '@/features/notices/api';
import { NoticeLogList } from '@/features/notices/NoticeLogList';
import { AppointmentPackageFact } from '@/features/packages/AppointmentPackageFact';
import { blockedByError } from '@/lib/staleQuery';
import { useAgendaMutations, useAppointmentDetail } from './api';
import { BalanceDialogs, type BalanceStep } from './BalanceDialogs';
import { BalanceSummary } from './BalanceSummary';
import { CalendarChangeQuestion } from './CalendarChange';
import { CalendarGlyph } from './CalendarGlyph';
import { meetingLabel, safeMeetingUrl } from './meetings';
import { actionsFor, dueText, durationLabel, localDate, localTime, money, statusTone } from './model';
import { PaymentLine, RefundedButton } from './PaymentParts';
import { SlotPicker } from './SlotPicker';
import type { Appointment, AppointmentAction, BookingOverview, Location } from './types';

const PLACE_ICON: Record<Location, typeof MapPin> = { onsite: MapPin, online: Video, phone: Phone, whatsapp: MessageSquare };

/**
 * El detalle de una cita en un panel lateral (rediseño 0.59.0): cuándo, con quién, el lugar, la nota y las respuestas
 * a las preguntas del servicio, el enlace de la persona y, a la mano, confirmar, asistió, no asistió, reprogramar (ahí
 * mismo), cancelar y ver el chat o los avisos que salieron. Si se pagó antes (0.79.0), con qué, el número del pago y si hay
 * que devolverlo; si se reservó con un anticipo (0.82.0), cuánto falta y cómo cobrarlo, también al marcarla como cumplida; y si usó una
 * sesión de un paquete (0.83.0), cuál es y cuántas le quedan, sin precio.
 */
export function AppointmentPanel({
    appointment,
    data,
    tz,
    today,
    color,
    initialNotices = false,
    onClose,
}: {
    appointment: Appointment;
    data: BookingOverview;
    tz: string;
    today: string;
    color: string;
    initialNotices?: boolean;
    onClose: () => void;
}) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const canInbox = useCan('useInbox');
    const detail = useAppointmentDetail(workspace.id, appointment.id);
    const { change } = useAgendaMutations(workspace.id);
    const [mode, setMode] = useState<'detail' | 'reschedule' | 'staff'>('detail');
    const [newStart, setNewStart] = useState('');
    const [otherTime, setOtherTime] = useState(false);
    const [newStaff, setNewStaff] = useState('');
    const [cancelling, setCancelling] = useState(false);
    const [refund, setRefund] = useState(true);
    const [balanceStep, setBalanceStep] = useState<BalanceStep>(null);
    const [section, setSection] = useState<'chat' | 'notices' | null>(initialNotices ? 'notices' : null);
    const a = detail.data ?? appointment;
    const actions = actionsFor(a);
    const service = data.services.find((s) => s.id === a.service?.id) ?? null;
    const staff = data.staff.find((s) => s.id === a.staff_id) ?? null;
    // A quién se le puede pasar: activos que dan ese servicio.
    const others = data.staff.filter((s) => s.active && s.id !== a.staff_id && (service === null || service.staff_ids.length === 0 || service.staff_ids.includes(s.id)));
    const canReassign = actions.includes('reschedule') && service !== null && others.length > 0;
    const name = a.contact?.name ?? a.contact?.phone ?? a.contact?.email ?? t('agenda.calendar.noContact');
    const day = new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${localDate(a.starts_at, tz)}T12:00:00Z`));
    const minutes = Math.round((Date.parse(a.ends_at) - Date.parse(a.starts_at)) / 60000);
    const PlaceIcon = PLACE_ICON[a.service?.location ?? 'onsite'];
    const meeting = detail.data?.meeting ?? null;
    const meetingUrl = safeMeetingUrl(meeting?.url);
    const payment = detail.data?.payment ?? null;
    const balance = a.balance ?? null;
    // Con un anticipo, lo que ha pagado es el anticipo y lo que lleva del saldo.
    const paidAmount = balance !== null ? balance.paid : (payment?.amount ?? null);
    const amount = paidAmount !== null ? money(paidAmount, balance?.currency ?? payment?.currency ?? workspace.currency, workspace.locale) : '';
    const due = dueText(balance, workspace.locale, t);

    const act = (action: AppointmentAction, payload?: Parameters<typeof change.mutate>[0]['data']) =>
        change.mutate(
            { id: a.id, action, data: payload },
            {
                onSuccess: () => {
                    // Cumplida y debe algo: se pregunta ahí mismo para que no se olvide.
                    if (action === 'complete' && due !== null && canInbox) setBalanceStep('ask');
                    else toast.success(t(`agenda.calendar.done.${action}`));
                    if (action === 'reschedule' || action === 'cancel') onClose();
                    if (action === 'staff') setMode('detail');
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" aria-describedby={undefined}>
                <SheetHeader className="igr:gap-1.5">
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <span aria-hidden className="igr:size-2.5 igr:shrink-0 igr:rounded-full" style={{ background: color }} />
                        <SheetTitle className="igr:truncate">{a.service?.name ?? t('agenda.panel.appointment')}</SheetTitle>
                    </div>
                    <SheetDescription className="igr:first-letter:uppercase">
                        {day} · {localTime(a.starts_at, tz, i18n.language)} – {localTime(a.ends_at, tz, i18n.language)}
                    </SheetDescription>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        <Badge variant={statusTone(a.status)}>{t(`agenda.status.${a.status}`)}</Badge>
                        {a.payment_status ? (
                            <Badge variant={a.payment_status === 'refund_due' ? 'warning' : a.payment_status === 'paid' ? 'success' : 'outline'}>
                                {a.payment_status === 'paid' && paidAmount !== null ? t('agenda.pay.badge.paidAmount', { amount }) : t(`agenda.pay.badge.${a.payment_status}`)}
                            </Badge>
                        ) : null}
                        {due !== null ? <Badge variant="warning">{due}</Badge> : null}
                    </div>
                </SheetHeader>

                {mode === 'reschedule' ? (
                    <>
                        <SheetBody className="igr:space-y-3">
                            <Button variant="ghost" size="sm" className="igr:-ml-2" onClick={() => setMode('detail')}>
                                <ArrowLeft />
                                {t('agenda.panel.back')}
                            </Button>
                            <p className="igr:text-body igr:font-medium">{t('agenda.reschedule.title')}</p>
                            {service ? (
                                <SlotPicker
                                    ws={workspace.id}
                                    serviceId={service.id}
                                    staffId=""
                                    moving={a.id}
                                    tz={tz}
                                    today={today}
                                    initialDate={localDate(a.starts_at, tz)}
                                    value={newStart}
                                    onChange={(s, _, other) => {
                                        setNewStart(s);
                                        setOtherTime(other);
                                    }}
                                />
                            ) : (
                                <p className="igr:text-support igr:text-muted-foreground">{t('agenda.reschedule.noService')}</p>
                            )}
                            <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.reschedule.notice')}</p>
                        </SheetBody>
                        <SheetFooter>
                            <Button variant="ghost" onClick={() => setMode('detail')}>
                                {t('common.cancel')}
                            </Button>
                            <Button onClick={() => act('reschedule', { start: newStart, ...(otherTime ? { other_time: true } : {}) })} loading={change.isPending} disabled={newStart === ''}>
                                {t('agenda.reschedule.submit')}
                            </Button>
                        </SheetFooter>
                    </>
                ) : mode === 'staff' ? (
                    <>
                        <SheetBody className="igr:space-y-3">
                            <Button variant="ghost" size="sm" className="igr:-ml-2" onClick={() => setMode('detail')}>
                                <ArrowLeft />
                                {t('agenda.panel.back')}
                            </Button>
                            <div>
                                <Label htmlFor="appointment-staff">{t('agenda.reassign.label')}</Label>
                                <Select id="appointment-staff" className="igr:mt-1" value={newStaff} onChange={(e) => setNewStaff(e.target.value)}>
                                    <option value="">{t('agenda.reassign.choose')}</option>
                                    {others.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <p className="igr:text-caption igr:text-muted-foreground">{t(meeting !== null ? 'agenda.reassign.helpMeeting' : 'agenda.reassign.help')}</p>
                        </SheetBody>
                        <SheetFooter>
                            <Button variant="ghost" onClick={() => setMode('detail')}>
                                {t('common.cancel')}
                            </Button>
                            <Button onClick={() => act('staff', { staff_id: newStaff })} loading={change.isPending} disabled={newStaff === ''}>
                                {t('agenda.reassign.submit')}
                            </Button>
                        </SheetFooter>
                    </>
                ) : (
                    <>
                        <SheetBody className="igr:space-y-5">
                            <CalendarChangeQuestion appointment={a} tz={tz} busy={change.isPending} onMove={(start) => act('reschedule', { start, other_time: true })} onCancel={() => setCancelling(true)} />
                            {a.contact ? (
                                <div className="igr:flex igr:items-center igr:gap-3">
                                    <Avatar name={name} seed={a.contact.id} />
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <Link to={`/w/${workspace.id}/contactos/${a.contact.id}`} className={cn('igr:block igr:truncate igr:text-body igr:font-semibold igr:hover:underline', TOUCH_LINE)}>
                                            {name}
                                        </Link>
                                        <p className="igr:truncate igr:text-support igr:text-muted-foreground">{[a.contact.phone, a.contact.email].filter(Boolean).join(' · ') || '—'}</p>
                                    </div>
                                    {canInbox ? (
                                        <Button variant="outline" size="sm" aria-pressed={section === 'chat'} onClick={() => setSection(section === 'chat' ? null : 'chat')}>
                                            <MessageSquare />
                                            {t('agenda.chat.view')}
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                            {section === 'chat' && a.contact ? (
                                <div className="igr:rounded-lg igr:border igr:p-3">
                                    <ContactChatPeek contactId={a.contact.id} ns="agenda.chat" />
                                </div>
                            ) : null}

                            <dl className="igr:space-y-2.5 igr:text-support">
                                <Fact icon={Clock} label={t('agenda.panel.duration')}>
                                    {durationLabel(minutes)}
                                </Fact>
                                <Fact icon={UserRound} label={t('agenda.panel.staff')}>
                                    <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2">
                                        {staff?.name ?? t('agenda.panel.anyStaff')}
                                        {canReassign ? (
                                            <Button
                                                variant="link"
                                                size="sm"
                                                className="igr:h-auto igr:p-0"
                                                onClick={() => {
                                                    setNewStaff('');
                                                    setMode('staff');
                                                }}
                                            >
                                                {t('agenda.reassign.open')}
                                            </Button>
                                        ) : null}
                                    </span>
                                    {staff !== null && !staff.active && actions.length > 0 ? (
                                        <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-warning">{t('agenda.reassign.gone', { name: staff.name })}</span>
                                    ) : null}
                                </Fact>
                                <Fact icon={PlaceIcon} label={t('agenda.panel.place')}>
                                    {meeting ? meetingLabel(meeting.provider) ?? t(`agenda.location.${a.service?.location ?? 'onsite'}`) : t(`agenda.location.${a.service?.location ?? 'onsite'}`)}
                                    {meeting && meetingUrl ? (
                                        <span className="igr:mt-1 igr:flex igr:items-center igr:gap-2">
                                            <Button asChild size="sm" variant="outline">
                                                <a href={meetingUrl} target="_blank" rel="noopener noreferrer">
                                                    <Video />
                                                    {t('agenda.panel.join')}
                                                </a>
                                            </Button>
                                            <CopyButton value={meetingUrl} size="sm" variant="ghost" />
                                        </span>
                                    ) : detail.data?.location_detail ? (
                                        <span className="igr:block igr:break-words igr:text-muted-foreground">{detail.data.location_detail}</span>
                                    ) : null}
                                    {detail.data?.meeting_issue ? (
                                        <span className="igr:mt-1 igr:block igr:text-caption igr:text-warning">{t(`agenda.panel.meetingIssue.${detail.data.meeting_issue}`)}</span>
                                    ) : null}
                                </Fact>
                                {detail.data?.package ? (
                                    <Fact icon={Ticket} label={t('packages.appointment.label')}>
                                        <AppointmentPackageFact appointment={detail.data} item={detail.data.package} canManage={data.can_manage} />
                                    </Fact>
                                ) : null}
                                {detail.data?.balance ? (
                                    <Fact icon={Banknote} label={t('agenda.pay.balance.label')}>
                                        <BalanceSummary detail={detail.data} balance={detail.data.balance} name={name} onStep={setBalanceStep} />
                                    </Fact>
                                ) : payment !== null ? (
                                    <Fact icon={Banknote} label={t('agenda.pay.badge.paid')}>
                                        {payment.status === 'waived' ? t('agenda.pay.waived') : <PaymentLine payment={payment} />}
                                        {payment.status === 'refund_due' ? (
                                            <span className="igr:mt-1 igr:block igr:text-warning">
                                                {t('agenda.pay.refund.due', { amount })} {payment.provider !== null && payment.payment_id !== null ? t('agenda.pay.refund.dueHow', { provider: payment.provider }) : null}
                                            </span>
                                        ) : payment.status === 'refunded' ? (
                                            <span className="igr:mt-1 igr:block igr:text-muted-foreground">{t('agenda.pay.refund.returned', { amount })}</span>
                                        ) : payment.status === 'paid' && a.status === 'cancelled' ? (
                                            <span className="igr:mt-1 igr:block igr:text-muted-foreground">{t('agenda.pay.refund.kept')}</span>
                                        ) : null}
                                        {payment.status === 'refund_due' || (payment.status === 'paid' && a.status === 'cancelled') ? (
                                            <span className="igr:mt-2 igr:block">
                                                <RefundedButton id={a.id} payment={payment} name={name} />
                                            </span>
                                        ) : null}
                                    </Fact>
                                ) : null}
                                <Fact icon={CalendarCheck} label={t('agenda.panel.origin')}>
                                    {t(`agenda.via.${a.channel}`, { defaultValue: a.channel })}
                                    {a.calendar_synced ? (
                                        <span className="igr:mt-0.5 igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                                            {staff?.calendar_provider ? <CalendarGlyph provider={staff.calendar_provider} className="igr:size-3.5" /> : null}
                                            <span>{staff?.calendar_provider ? t('agenda.panel.copied', { calendar: t(`agenda.staff.calendarOn.${staff.calendar_provider}`) }) : t('agenda.panel.copiedOther')}</span>
                                        </span>
                                    ) : null}
                                </Fact>
                                {detail.data?.notes ? (
                                    <Fact icon={NotebookPen} label={t('agenda.panel.notes')}>
                                        <span className="igr:whitespace-pre-line">{detail.data.notes}</span>
                                    </Fact>
                                ) : null}
                                {detail.data?.manage_url ? (
                                    <Fact icon={Link2} label={t('agenda.panel.link')}>
                                        <span className="igr:flex igr:items-center igr:gap-2">
                                            <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-muted-foreground">{t('agenda.panel.linkHelp')}</span>
                                            <CopyButton value={detail.data.manage_url} size="sm" variant="outline" />
                                        </span>
                                    </Fact>
                                ) : null}
                            </dl>
                            {detail.isPending ? <Skeleton className="igr:h-10" /> : null}
                            {detail.data && detail.data.answers.length > 0 ? (
                                <section className="igr:rounded-lg igr:bg-muted/40 igr:px-3 igr:py-2.5 igr:text-support" aria-label={t('agenda.panel.answers')}>
                                    <p className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agenda.panel.answers')}</p>
                                    <dl>
                                        {detail.data.answers.map((x, i) => (
                                            <div key={i} className="igr:py-1">
                                                <dt className="igr:text-muted-foreground">{x.label}</dt>
                                                <dd className="igr:whitespace-pre-line">{x.value}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                </section>
                            ) : null}

                            <div>
                                <Button variant="ghost" size="sm" className="igr:-ml-2" aria-expanded={section === 'notices'} onClick={() => setSection(section === 'notices' ? null : 'notices')}>
                                    <Bell />
                                    {t('notices.appointment.action')}
                                </Button>
                                {section === 'notices' ? <Notices id={a.id} /> : null}
                            </div>
                        </SheetBody>
                        {actions.length > 0 ? (
                            <SheetFooter className="igr:justify-start">
                                {actions.includes('confirm') ? (
                                    <Button onClick={() => act('confirm')} loading={change.isPending && change.variables.action === 'confirm'}>
                                        <Check />
                                        {t('agenda.panel.confirm')}
                                    </Button>
                                ) : null}
                                {actions.includes('complete') ? (
                                    <Button onClick={() => act('complete')} loading={change.isPending && change.variables.action === 'complete'}>
                                        <Check />
                                        {t('agenda.panel.complete')}
                                    </Button>
                                ) : null}
                                {actions.includes('no-show') ? (
                                    <Button variant="outline" onClick={() => act('no-show')} loading={change.isPending && change.variables.action === 'no-show'}>
                                        <UserX />
                                        {t('agenda.panel.noShow')}
                                    </Button>
                                ) : null}
                                {actions.includes('reschedule') ? (
                                    <Button variant="outline" onClick={() => setMode('reschedule')}>
                                        <CalendarClock />
                                        {t('agenda.panel.reschedule')}
                                    </Button>
                                ) : null}
                                {actions.includes('cancel') ? (
                                    <Button
                                        variant="ghost"
                                        className="igr:text-destructive igr:hover:text-destructive igr:sm:ml-auto"
                                        onClick={() => {
                                            setRefund(true);
                                            setCancelling(true);
                                        }}
                                    >
                                        <X />
                                        {t('agenda.panel.cancel')}
                                    </Button>
                                ) : null}
                            </SheetFooter>
                        ) : null}
                    </>
                )}
                <ConfirmDialog
                    open={cancelling}
                    onOpenChange={setCancelling}
                    title={t('agenda.panel.cancelTitle')}
                    description={t('agenda.panel.cancelHelp', { name })}
                    confirmLabel={t('agenda.panel.cancelConfirm')}
                    cancelLabel={t('agenda.panel.keep')}
                    tone="danger"
                    loading={change.isPending}
                    onConfirm={() => act('cancel', a.payment_status === 'paid' ? { refund } : undefined)}
                >
                    {a.payment_status === 'paid' ? (
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:mb-2 igr:text-body igr:font-medium">{t('agenda.pay.cancel.ask', { amount })}</legend>
                            <ChoiceCard name="refund" size="sm" value="yes" checked={refund} onChange={() => setRefund(true)} title={t('agenda.pay.cancel.yes')} description={t('agenda.pay.cancel.yesHelp')} />
                            <ChoiceCard name="refund" size="sm" value="no" checked={!refund} onChange={() => setRefund(false)} title={t('agenda.pay.cancel.no')} description={t('agenda.pay.cancel.noHelp')} />
                        </fieldset>
                    ) : null}
                    {a.payment_status === 'package' ? <p className="igr:text-body">{t(detail.data?.package?.status === 'refunded' ? 'packages.appointment.cancelClosed' : 'packages.appointment.cancelReturns')}</p> : null}
                </ConfirmDialog>
                {balance !== null ? <BalanceDialogs id={a.id} name={name} balance={balance} step={balanceStep} onStep={setBalanceStep} /> : null}
            </SheetContent>
        </Sheet>
    );
}

function Fact({ icon: Icon, label, children }: { icon: typeof Clock; label: string; children: ReactNode }) {
    return (
        <div className="igr:flex igr:gap-3">
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <dt className="igr:sr-only">{label}</dt>
            <dd className="igr:min-w-0 igr:flex-1">{children}</dd>
        </div>
    );
}

function Notices({ id }: { id: string }) {
    const { workspace } = useWorkspace();
    const notices = useAppointmentNotices(workspace.id, id);
    return (
        <div className="igr:mt-2">
            <NoticeLogList rows={notices.data?.data} loading={notices.isPending} error={blockedByError(notices)} />
        </div>
    );
}
