import { Banknote, CreditCard, Undo2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { SIDE_LINK, SideSection } from '@/components/ui/side-section';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type Charges, type ChargeSource, type PaymentLink, useCancelCharge } from './api';
import { LazyChargeDialog } from './LazyChargeDialog';
import { conceptOf, linkTone, paidInAll } from './payments';
import { UndoRecordedDialog } from './UndoRecordedDialog';

/**
 * «Cobros» en el perfil del chat y en el lead (0.51.0): «Cobrar» con la pasarela conectada y los últimos enlaces de la
 * persona con su estado (pendiente con copiar y anular, pagado con el medio y la fecha). Lo que no se usa no aparece
 * (0.15.0): sin pasarela ni enlaces no se muestra; sin pasarela pero con enlaces viejos, el camino a Conexiones → Cobros.
 * Con `onRecord` (la ficha del lead, 0.85.0) también se anota aquí lo que pagó por fuera; `children` va antes de la lista.
 */
export function ChargesCard({
    source,
    charges,
    hasChat = true,
    className,
    onRecord,
    children,
}: {
    source: ChargeSource;
    charges: Charges | undefined;
    hasChat?: boolean;
    className?: string;
    onRecord?: () => void;
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSeeConnections = useCan('viewWorkspace');
    const [open, setOpen] = useState(false);
    if (!charges || (!charges.ready && charges.links.length === 0)) return null;
    const links = charges.links;

    return (
        <SideSection
            title={t('payments.card.title')}
            className={className}
            data-testid="charges-card"
            action={
                charges.ready || onRecord ? (
                    <div className="igr:flex igr:items-center igr:gap-1.5">
                        {onRecord ? (
                            <Button size="sm" variant="outline" className="igr:pointer-coarse:h-10" onClick={onRecord}>
                                <Banknote aria-hidden />
                                {t('payments.record.open')}
                            </Button>
                        ) : null}
                        {charges.ready ? (
                            <Button size="sm" variant="outline" className="igr:pointer-coarse:h-10" onClick={() => setOpen(true)}>
                                <CreditCard aria-hidden />
                                {t('payments.card.charge')}
                            </Button>
                        ) : null}
                    </div>
                ) : null
            }
        >
            {children}
            {/* Quien solo anota pagos a mano no necesita una pasarela: no se le insiste (0.85.0). */}
            {!charges.ready && links.some((l) => l.provider !== 'manual') ? (
                <p className="igr:text-support igr:text-muted-foreground">
                    {t('payments.card.notReady')}{' '}
                    {canSeeConnections ? (
                        <Link className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline" to={`/w/${workspace.id}/conexiones?tarjeta=cobros`}>
                            {t('payments.card.connect')}
                        </Link>
                    ) : null}
                </p>
            ) : links.length === 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('payments.card.empty')}</p>
            ) : null}
            {links.length > 0 ? (
                <>
                    <ul className="igr:divide-y">
                        {links.map((l) => (
                            <LinkRow key={l.id} link={l} source={source} />
                        ))}
                    </ul>
                    <Link className={cn(SIDE_LINK, 'igr:mt-2 igr:text-caption')} to={`/w/${workspace.id}/cobros?estado=all`}>
                        {t('payments.card.all')}
                    </Link>
                </>
            ) : null}
            {charges.ready ? <LazyChargeDialog open={open} onOpenChange={setOpen} source={source} provider={charges.provider} currency={charges.currency} hasChat={hasChat} /> : null}
        </SideSection>
    );
}

function LinkRow({ link, source }: { link: PaymentLink; source: ChargeSource }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const cancel = useCancelCharge(workspace.id, source);
    const [confirming, setConfirming] = useState(false);
    const [undoing, setUndoing] = useState(false);
    const money = (v: string) => formatMoney(v, link.currency, workspace.locale);
    // Con la hora del negocio, no la del computador de quien mira.
    const when = (iso: string | null) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const concept = conceptOf(link.kind, link.concept);
    // Si le devolvieron una parte (0.85.0), `paid_amount` es lo que queda: se dice lo que pagó y, aparte, lo devuelto.
    const left = link.paid_amount ?? link.amount;
    const paid = money(paidInAll(left, link.refunded_amount));
    return (
        <li className="igr:space-y-1 igr:py-2.5 igr:text-support igr:first:pt-1 igr:last:pb-0">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                <p className="igr:min-w-0 igr:font-medium igr:break-words">
                    {link.kind !== 'payment' ? `${t(`payments.kinds.${link.kind}`)} · ` : ''}
                    {concept}
                </p>
                <Badge variant={linkTone(link.status)} className="igr:mt-px">
                    {t(`payments.status.${link.status}`)}
                </Badge>
            </div>
            <p className="igr:text-muted-foreground igr:tabular-nums">
                {money(link.amount)} · {link.provider === 'manual' ? t('payments.card.here') : link.provider_label}
            </p>
            {link.status === 'paid' && link.provider === 'manual' ? (
                // El valor ya está arriba: aquí solo con qué pagó y cuándo.
                <p className="igr:text-caption igr:text-muted-foreground">{t(link.payment_method ? 'payments.card.hereWith' : 'payments.card.hereOn', { method: link.payment_method ?? '', when: when(link.paid_at) })}</p>
            ) : link.status === 'paid' ? (
                <p className="igr:text-caption igr:text-muted-foreground">
                    {link.payment_method
                        ? t('payments.card.paidWith', { amount: paid, method: link.payment_method, when: when(link.paid_at) })
                        : t('payments.card.paid', { amount: paid, when: when(link.paid_at) })}
                </p>
            ) : null}
            {link.status === 'paid' && Number(link.refunded_amount ?? 0) > 0 ? <p className="igr:text-caption">{t('payments.card.refundedPart', { amount: money(link.refunded_amount ?? '0'), left: money(left) })}</p> : null}
            {link.note ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{t('payments.record.noted', { note: link.note })}</p> : null}
            {link.can_undo ? (
                <>
                    <Button size="sm" variant="ghost" className="igr:-ml-2 igr:pointer-coarse:h-10" onClick={() => setUndoing(true)}>
                        <Undo2 aria-hidden />
                        {t('payments.undo.open')}
                    </Button>
                    <UndoRecordedDialog open={undoing} link={link} onClose={() => setUndoing(false)} />
                </>
            ) : null}
            {link.status === 'pending' && link.url ? (
                <>
                    {link.expires_at ? <p className="igr:text-caption igr:text-muted-foreground">{t('payments.card.until', { when: when(link.expires_at) })}</p> : null}
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:pt-1">
                        <CopyButton value={link.url} size="sm" className="igr:pointer-coarse:h-10">
                            {t('payments.charge.copy')}
                        </CopyButton>
                        <Button size="sm" variant="ghost" className="igr:pointer-coarse:h-10" onClick={() => setConfirming(true)}>
                            {t('payments.card.cancel')}
                        </Button>
                    </div>
                    {/* Anular deja sin servir un enlace que la persona ya tiene: se pregunta antes, como en «Cobros». */}
                    <ConfirmDialog
                        open={confirming}
                        onOpenChange={setConfirming}
                        title={t('payments.card.cancelTitle')}
                        description={t(link.holds_slot ? 'payments.card.cancelHolds' : 'payments.card.cancelBody', { concept })}
                        confirmLabel={t('payments.card.cancel')}
                        tone="danger"
                        loading={cancel.isPending}
                        onConfirm={() =>
                            cancel.mutate(link.id, {
                                onSuccess: (r) => {
                                    setConfirming(false);
                                    // Si lo pagan mientras tanto, gana el pago: no se dice «anulado» (0.84.0).
                                    if (r.link.status === 'paid') toast.info(t('payments.card.paidMeanwhile'));
                                    else toast.success(t('payments.card.cancelled'));
                                },
                                onError: (e) => toast.error(errorMessage(e, t)),
                            })
                        }
                    />
                </>
            ) : null}
        </li>
    );
}
