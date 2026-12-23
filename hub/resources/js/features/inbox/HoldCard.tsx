import { CalendarClock, CircleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import type { BookingHold } from '@/features/agenda/types';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { longWhen, payUntil, shortName } from './chatActions';
import { lazyDialog } from './lazyDialog';
import type { ConversationDetail } from './types';

const LazyPlaceHoldDialog = lazyDialog(() => import('./PlaceHoldDialog').then((m) => m.PlaceHoldDialog));

const HOLD_BUTTON = 'igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10';

/**
 * La hora apartada de esta persona (0.79.0, acciones-chat-citas-pago.md §4.6), la haya apartado una acción o el agente:
 * mientras espera el pago, reenviar el enlace o soltarla; si pagó y la hora se ocupó, ofrecerle otras o elegirla aquí.
 */
export function HoldCard({ c, hold }: { c: ConversationDetail; hold: BookingHold }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canBook = useCan('useLeads');
    const { resend, release, start } = useChatTaskActions(workspace.id, c.id);
    const [dialog, setDialog] = useState<'release' | 'place' | null>(null);
    const name = shortName(c.contact?.name) ?? t('chatActions.somePerson');
    const pays = formatMoney(hold.price, hold.currency, workspace.locale);
    // Si reserva con un anticipo (0.82.0), de cuánto es: «$24.000 (de $80.000)».
    const amount = hold.total ? t('chatActions.hold.part', { amount: pays, total: formatMoney(hold.total, hold.currency, workspace.locale) }) : pays;
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const paid = hold.status === 'unplaced';
    if (hold.status !== 'held' && !paid) return null;

    const until = payUntil(hold, workspace.locale, workspace.timezone);
    const Icon = paid ? CircleAlert : CalendarClock;
    return (
        <div className={cn('igr:border-b igr:px-3 igr:py-2 igr:md:px-4', paid ? 'igr:bg-warning-soft' : 'igr:bg-muted/40')} data-testid="hold-card">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-60 igr:items-start igr:gap-1.5 igr:text-support">
                    <Icon className={cn('igr:mt-px igr:size-4 igr:shrink-0', paid ? 'igr:text-warning-icon' : 'igr:text-primary')} aria-hidden />
                    <p className="igr:min-w-0 igr:text-pretty igr:break-words">
                        <span className="igr:font-medium">
                            {paid ? t('chatActions.hold.unplaced', { amount }) : t('chatActions.hold.held', { when: longWhen(hold.starts_at, workspace.locale, workspace.timezone) })}
                        </span>
                        <span className="igr:text-muted-foreground">
                            {paid
                                ? hold.service
                                    ? ` · ${hold.service.name}`
                                    : ''
                                : ` · ${hold.processing ? t('chatActions.hold.processing', { amount }) : t(until.today ? 'chatActions.hold.waits' : 'chatActions.hold.waitsDay', { amount, time: until.time })}`}
                        </span>
                    </p>
                </div>
                {canBook ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-1.5 igr:pl-[1.375rem]">
                        {paid ? (
                            <>
                                <Button
                                    size="sm"
                                    className={HOLD_BUTTON}
                                    loading={start.isPending}
                                    disabled={c.task?.status === 'running' || !hold.service}
                                    onClick={() =>
                                        start.mutate(
                                            { kind: 'booking', service: hold.service?.id ?? null, date: 'soon', part: null, after: 'team' },
                                            { onSuccess: () => toast.success(t('chatActions.booking.started', { name })), onError: fail },
                                        )
                                    }
                                >
                                    {t('chatActions.hold.offer')}
                                </Button>
                                <Button size="sm" variant="outline" className={HOLD_BUTTON} disabled={!hold.service} onClick={() => setDialog('place')}>
                                    {t('chatActions.hold.place')}
                                </Button>
                            </>
                        ) : (
                            <>
                                {/* Con el pago en proceso, otro enlace solo confunde: podría pagar dos veces. */}
                                {hold.processing ? null : (
                                    <Button size="sm" variant="outline" className={HOLD_BUTTON} loading={resend.isPending} onClick={() => resend.mutate(hold.id, { onSuccess: (r) => toast.success(t(r.sent_via === 'email' ? 'chatActions.hold.resentEmail' : 'chatActions.hold.resent')), onError: fail })}>
                                        {t('chatActions.hold.resend')}
                                    </Button>
                                )}
                                {/* No salió por el chat ni por correo: queda a la mano para mandarlo por otro lado. */}
                                {resend.isError && hold.payment_url !== null ? (
                                    <CopyButton value={hold.payment_url} label={t('chatActions.hold.copy')} size="sm" className={HOLD_BUTTON}>
                                        {t('chatActions.hold.copy')}
                                    </CopyButton>
                                ) : null}
                                <Button size="sm" variant="ghost" className={HOLD_BUTTON} onClick={() => setDialog('release')}>
                                    {t('chatActions.hold.release')}
                                </Button>
                            </>
                        )}
                    </div>
                ) : null}
            </div>
            <ConfirmDialog
                open={dialog === 'release'}
                onOpenChange={(o) => setDialog(o ? 'release' : null)}
                title={t('chatActions.hold.releaseTitle', { name })}
                description={t('chatActions.hold.releaseHelp')}
                confirmLabel={t('chatActions.hold.release')}
                tone="danger"
                loading={release.isPending}
                onConfirm={() =>
                    release.mutate(hold.id, {
                        onSuccess: () => {
                            toast.success(t('chatActions.hold.released'));
                            setDialog(null);
                        },
                        onError: fail,
                    })
                }
            />
            <LazyPlaceHoldDialog c={c} hold={hold} name={name} open={dialog === 'place'} onOpenChange={(o) => setDialog(o ? 'place' : null)} />
        </div>
    );
}
