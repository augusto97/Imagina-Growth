import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeading } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type MailSender, useForgetSender, useMailSenders } from './api';

/** Para llegar con un enlace desde «Otros correos». */
export const SENDERS_CARD = 'direcciones-recordadas';

/**
 * Ajustes de la bandeja → «Direcciones recordadas» (0.96.0): lo que el equipo dijo de los correos de cada dirección, para verlo y quitarlo. Solo si el
 * negocio recibe correos.
 */
export function MailSendersCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const receives = workspace.connections?.channels.includes('mailbox') === true;
    const senders = useMailSenders(workspace.id, receives);
    if (!receives) return null;
    return (
        <Card id={SENDERS_CARD} className="igr:scroll-mt-4 igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('otherMail.rules.title')}
                description={t('otherMail.rules.description')}
                action={
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/bandeja/otros-correos`}>{t('otherMail.rules.open')}</Link>
                    </Button>
                }
            />
            <CardContent className="igr:pt-0 igr:sm:pt-0">
                {blockedByError(senders) ? (
                    <ErrorState error={senders.error} onRetry={() => void senders.refetch()} />
                ) : senders.data === undefined ? (
                    <Skeleton className="igr:h-10" />
                ) : senders.data.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('otherMail.rules.none')}</p>
                ) : (
                    <ul className="igr:-mx-3 igr:max-h-72 igr:divide-y igr:overflow-y-auto">
                        {senders.data.map((s) => (
                            <SenderRow key={s.id} sender={s} />
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function SenderRow({ sender: s }: { sender: MailSender }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const forget = useForgetSender(workspace.id);
    return (
        <li className="igr:flex igr:items-center igr:gap-2 igr:px-3 igr:py-2">
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-support igr:font-medium" title={s.address}>
                    {s.address}
                </p>
                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{[t(`otherMail.rules.${s.goes_to}`), s.by, formatDate(s.at, workspace.locale, workspace.timezone)].filter(Boolean).join(' · ')}</p>
            </div>
            <Button
                size="sm"
                variant="ghost"
                loading={forget.isPending}
                aria-label={t('otherMail.rules.removeName', { address: s.address })}
                onClick={() => forget.mutate(s.id, { onSuccess: () => toast.success(t('otherMail.rules.removed', { address: s.address })), onError: (e) => toast.error(errorMessage(e, t)) })}
            >
                {t('otherMail.rules.remove')}
            </Button>
        </li>
    );
}
