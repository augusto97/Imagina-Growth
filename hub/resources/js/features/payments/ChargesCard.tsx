import { CreditCard } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { CopyButton } from '@/components/ui/copy-field';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type Charges, type ChargeSource, type PaymentLink, useCancelCharge } from './api';
import { LazyChargeDialog } from './LazyChargeDialog';
import { conceptOf, linkTone } from './payments';

/**
 * «Cobros» en el perfil del chat y en el lead (0.51.0): «Cobrar» con la pasarela conectada y los últimos enlaces de la
 * persona con su estado (pendiente con copiar y anular, pagado con el medio y la fecha). Lo que no se usa no aparece
 * (0.15.0): sin pasarela ni enlaces no se muestra; sin pasarela pero con enlaces viejos, el camino a Conexiones → Cobros.
 */
export function ChargesCard({ source, charges, hasChat = true, className }: { source: ChargeSource; charges: Charges | undefined; hasChat?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSeeConnections = useCan('viewWorkspace');
    const [open, setOpen] = useState(false);
    if (!charges || (!charges.ready && charges.links.length === 0)) return null;
    const links = charges.links;

    return (
        <section className={className} data-testid="charges-card">
            <div className="igr:mb-2 igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:text-[13px] igr:font-semibold">{t('payments.card.title')}</h3>
                {charges.ready ? (
                    <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                        <CreditCard aria-hidden />
                        {t('payments.card.charge')}
                    </Button>
                ) : null}
            </div>
            {!charges.ready ? (
                <p className="igr:text-xs igr:text-muted-foreground">
                    {t('payments.card.notReady')}{' '}
                    {canSeeConnections ? (
                        <Link className="igr:font-medium igr:text-primary igr:hover:underline" to={`/w/${workspace.id}/conexiones?tarjeta=cobros`}>
                            {t('payments.card.connect')}
                        </Link>
                    ) : null}
                </p>
            ) : links.length === 0 ? (
                <p className="igr:text-xs igr:text-muted-foreground">{t('payments.card.empty')}</p>
            ) : null}
            {links.length > 0 ? (
                <ul className="igr:space-y-2">
                    {links.map((l) => (
                        <LinkRow key={l.id} link={l} source={source} />
                    ))}
                </ul>
            ) : null}
            {links.length > 0 ? (
                <Link className="igr:mt-2 igr:inline-block igr:text-xs igr:font-medium igr:text-primary igr:hover:underline" to={`/w/${workspace.id}/cobros?estado=all`}>
                    {t('payments.card.all')}
                </Link>
            ) : null}
            {charges.ready ? <LazyChargeDialog open={open} onOpenChange={setOpen} source={source} provider={charges.provider} currency={charges.currency} hasChat={hasChat} /> : null}
        </section>
    );
}

function LinkRow({ link, source }: { link: PaymentLink; source: ChargeSource }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const cancel = useCancelCharge(workspace.id, source);
    const money = (v: string) => formatMoney(v, link.currency, workspace.locale);
    return (
        <li className="igr:rounded-md igr:border igr:p-2 igr:text-xs">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <p className="igr:truncate igr:font-medium">
                        {link.kind !== 'payment' ? `${t(`payments.kinds.${link.kind}`)} · ` : ''}
                        {conceptOf(link.kind, link.concept)}
                    </p>
                    <p className="igr:text-muted-foreground">
                        {money(link.amount)} · {link.provider === 'manual' ? t('payments.card.here') : link.provider_label}
                    </p>
                </div>
                <Badge variant={linkTone(link.status)}>{t(`payments.status.${link.status}`)}</Badge>
            </div>
            {link.status === 'paid' ? (
                <p className="igr:mt-1 igr:text-muted-foreground">
                    {link.payment_method
                        ? t('payments.card.paidWith', { amount: money(link.paid_amount ?? link.amount), method: link.payment_method, when: formatDateTime(link.paid_at, workspace.locale) })
                        : t('payments.card.paid', { amount: money(link.paid_amount ?? link.amount), when: formatDateTime(link.paid_at, workspace.locale) })}
                </p>
            ) : null}
            {link.status === 'pending' && link.url ? (
                <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    <CopyButton value={link.url} size="sm" label={t('payments.charge.copy')} />
                    <Button
                        size="sm"
                        variant="ghost"
                        loading={cancel.isPending}
                        onClick={() => cancel.mutate(link.id, { onSuccess: () => toast.success(t('payments.card.cancelled')), onError: (e) => toast.error(errorMessage(e, t)) })}
                    >
                        {t('payments.card.cancel')}
                    </Button>
                    {link.expires_at ? <span className="igr:text-muted-foreground">{t('payments.card.until', { when: formatDateTime(link.expires_at, workspace.locale) })}</span> : null}
                </div>
            ) : null}
        </li>
    );
}
