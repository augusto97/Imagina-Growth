import { ArrowLeft, CalendarClock, CircleAlert, Clock, MessageSquare, Send, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useAgendaMutations } from './api';
import { holdText, localDate, localTime, money } from './model';
import { PaymentLine, RefundedButton } from './PaymentParts';
import { SlotPicker } from './SlotPicker';
import type { BookingHold } from './types';

/**
 * Una hora apartada en el panel lateral (0.79.0): mientras espera el pago, reenviar o copiar el enlace y soltarla; si pagó y
 * la hora se ocupó, darle otra sin cobrar de nuevo o marcar que ya se le devolvió.
 */
export function HoldPanel({ hold, tz, today, color, onClose }: { hold: BookingHold; tz: string; today: string; color: string; onClose: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const canInbox = useCan('useInbox');
    const { resendHold, releaseHold, placeHold } = useAgendaMutations(workspace.id);
    const [placing, setPlacing] = useState(false);
    const [releasing, setReleasing] = useState(false);
    const [chosen, setChosen] = useState<{ start: string; staff: string | null; other: boolean }>({ start: '', staff: null, other: false });
    const paid = hold.status === 'unplaced';
    const name = hold.contact?.name ?? hold.contact?.phone ?? hold.contact?.email ?? t('agenda.calendar.noContact');
    const day = new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${localDate(hold.starts_at, tz)}T12:00:00Z`));
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" aria-describedby={undefined}>
                <SheetHeader className="igr:gap-1.5">
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <span aria-hidden className="igr:size-2.5 igr:shrink-0 igr:rounded-full" style={{ background: color }} />
                        <SheetTitle className="igr:truncate">{hold.service?.name ?? t('agenda.panel.appointment')}</SheetTitle>
                    </div>
                    <SheetDescription className="igr:first-letter:uppercase">
                        {paid ? t('agenda.pay.hold.askedFor', { when: `${day}, ${localTime(hold.starts_at, tz, i18n.language)}` }) : `${day} · ${localTime(hold.starts_at, tz, i18n.language)} – ${localTime(hold.ends_at, tz, i18n.language)}`}
                    </SheetDescription>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        <Badge variant="warning">{t(paid ? 'agenda.pay.badge.unplaced' : hold.processing ? 'agenda.pay.badge.processing' : 'agenda.pay.badge.held')}</Badge>
                        <Badge variant="outline">{t(`agenda.via.${hold.channel}`, { defaultValue: hold.channel })}</Badge>
                    </div>
                </SheetHeader>
                {placing ? (
                    <>
                        <SheetBody className="igr:space-y-3">
                            <Button variant="ghost" size="sm" className="igr:-ml-2" onClick={() => setPlacing(false)}>
                                <ArrowLeft />
                                {t('agenda.panel.back')}
                            </Button>
                            <p className="igr:text-body igr:font-medium">{t('agenda.pay.place.title', { name })}</p>
                            <SlotPicker
                                ws={workspace.id}
                                serviceId={hold.service?.id ?? ''}
                                staffId=""
                                tz={tz}
                                today={today}
                                initialDate={localDate(hold.starts_at, tz)}
                                value={chosen.start}
                                onChange={(start, staff, other) => setChosen({ start, staff, other })}
                            />
                            <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.pay.place.help')}</p>
                        </SheetBody>
                        <SheetFooter>
                            <Button variant="ghost" onClick={() => setPlacing(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button
                                loading={placeHold.isPending}
                                disabled={chosen.start === ''}
                                onClick={() =>
                                    placeHold.mutate(
                                        { id: hold.id, start: chosen.start, staff_id: chosen.staff, ...(chosen.other ? { other_time: true } : {}) },
                                        {
                                            onSuccess: () => {
                                                toast.success(t('agenda.pay.place.done'));
                                                onClose();
                                            },
                                            onError: fail,
                                        },
                                    )
                                }
                            >
                                {t('agenda.book.submit')}
                            </Button>
                        </SheetFooter>
                    </>
                ) : (
                    <>
                        <SheetBody className="igr:space-y-5">
                            {hold.contact ? (
                                <div className="igr:flex igr:items-center igr:gap-3">
                                    <Avatar name={name} seed={hold.contact.id} />
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <Link to={`/w/${workspace.id}/contactos/${hold.contact.id}`} className="igr:block igr:truncate igr:text-body igr:font-semibold igr:hover:underline">
                                            {name}
                                        </Link>
                                        <p className="igr:truncate igr:text-support igr:text-muted-foreground">{[hold.contact.phone, hold.contact.email].filter(Boolean).join(' · ') || '—'}</p>
                                    </div>
                                    {canInbox && hold.conversation_id !== null ? (
                                        <Button variant="outline" size="sm" asChild>
                                            <Link to={`/w/${workspace.id}/bandeja/${hold.conversation_id}`}>
                                                <MessageSquare />
                                                {t('agenda.chat.view')}
                                            </Link>
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                            <div className="igr:flex igr:gap-3 igr:text-support">
                                {paid ? <CircleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : <Clock className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />}
                                <div className="igr:min-w-0 igr:space-y-1">
                                    {paid && hold.payment ? <PaymentLine payment={hold.payment} /> : <p className="igr:font-medium">{holdText(hold, tz, workspace.locale, t)}</p>}
                                    <p className="igr:text-muted-foreground">{t(paid ? 'agenda.pay.hold.unplacedHelp' : `agenda.pay.hold.${hold.processing ? 'processing' : 'waits'}${hold.total ? 'Part' : ''}Help`, {
                                            amount: money(hold.price, hold.currency, workspace.locale),
                                            total: money(hold.total ?? null, hold.currency, workspace.locale),
                                        })}</p>
                                </div>
                            </div>
                            {!paid && hold.payment_url !== null ? <CopyField label={t('agenda.pay.link')} value={hold.payment_url} /> : null}
                            {resendHold.isError ? <Callout tone="warning">{errorMessage(resendHold.error, t)}</Callout> : null}
                        </SheetBody>
                        <SheetFooter className="igr:justify-start">
                            {paid ? (
                                <>
                                    <Button disabled={hold.service === null} onClick={() => setPlacing(true)}>
                                        <CalendarClock />
                                        {t('agenda.pay.place.open')}
                                    </Button>
                                    {hold.payment ? <RefundedButton id={hold.id} payment={hold.payment} name={name} onDone={onClose} /> : null}
                                </>
                            ) : (
                                <>
                                    {/* Con el pago en proceso, otro enlace solo confunde: podría pagar dos veces. */}
                                    {hold.processing || hold.payment_url === null ? null : (
                                        <Button
                                            loading={resendHold.isPending}
                                            onClick={() => resendHold.mutate(hold.id, { onSuccess: (r) => toast.success(t(`agenda.pay.sent.${r.sent_via}`)) })}
                                        >
                                            <Send />
                                            {t('agenda.pay.resend')}
                                        </Button>
                                    )}
                                    <Button variant="ghost" className="igr:text-destructive igr:hover:text-destructive igr:sm:ml-auto" onClick={() => setReleasing(true)}>
                                        <X />
                                        {t('agenda.pay.release.open')}
                                    </Button>
                                </>
                            )}
                        </SheetFooter>
                    </>
                )}
                <ConfirmDialog
                    open={releasing}
                    onOpenChange={setReleasing}
                    title={t('agenda.pay.release.title', { name })}
                    description={t(hold.processing ? 'agenda.pay.release.helpProcessing' : 'agenda.pay.release.help')}
                    confirmLabel={t('agenda.pay.release.open')}
                    cancelLabel={t('agenda.panel.keep')}
                    tone="danger"
                    loading={releaseHold.isPending}
                    onConfirm={() =>
                        releaseHold.mutate(hold.id, {
                            onSuccess: () => {
                                toast.success(t('agenda.pay.release.done'));
                                onClose();
                            },
                            onError: fail,
                        })
                    }
                />
            </SheetContent>
        </Sheet>
    );
}
