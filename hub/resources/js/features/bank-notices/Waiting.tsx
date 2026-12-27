import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { InlineFold } from '@/components/ui/fold';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useForgetNotice } from './api';
import { Attention } from './PaymentRow';
import type { WaitingNotice } from './types';
import { useWhen } from './useWhy';

/** Los avisos que falta enseñar (0.96.0): están firmados por un banco, pero la app todavía no sabe leerlos. */
export function ToTeach({ notices, canManage, onTeach }: { notices: WaitingNotice[]; canManage: boolean; onTeach: (notice: WaitingNotice) => void }) {
    const { t } = useTranslation();
    if (notices.length === 0) return null;
    return (
        <Card data-testid="bank-teach">
            <CardHeading title={t('bankNotices.waiting.title', { count: notices.length })} description={canManage ? t('bankNotices.teach.lead') : t('bankNotices.waiting.ask')} />
            <ul className={CARD_ROWS}>
                {notices.map((n) => (
                    <Row key={n.id} notice={n} canManage={canManage} why={<p className="igr:text-support">{reasonOf(n, t)}</p>}>
                        {canManage && n.text ? (
                            <Button size="sm" variant="soft" onClick={() => onTeach(n)}>
                                {t('bankNotices.waiting.teach')}
                            </Button>
                        ) : null}
                    </Row>
                ))}
            </ul>
        </Card>
    );
}

function reasonOf(n: WaitingNotice, t: ReturnType<typeof useTranslation>['t']): string {
    if (!n.text) return t('bankNotices.waiting.noText');
    if (n.reason === 'recipient') return n.to !== null ? t('bankNotices.waiting.recipient', { to: n.to }) : t('bankNotices.waiting.recipientUnknown');
    return n.reason === 'changed' && n.bank !== null ? t('bankNotices.waiting.changed', { bank: n.bank }) : t('bankNotices.waiting.new');
}

/** Los que dicen ser del banco y no traen su firma (0.96.0): no se usan, y se dice por qué y qué hacer si de verdad son de él. */
export function Unproven({ notices, canManage }: { notices: WaitingNotice[]; canManage: boolean }) {
    const { t } = useTranslation();
    if (notices.length === 0) return null;
    return (
        <Card data-testid="bank-unproven">
            <CardHeading title={t('bankNotices.unproven.title', { count: notices.length })} description={t('bankNotices.unproven.body', { count: notices.length })} />
            <ul className={CARD_ROWS}>
                {notices.map((n) => (
                    <Row key={n.id} notice={n} canManage={canManage} why={n.like !== null ? <Attention>{t('bankNotices.unproven.like', { domain: n.domain, real: n.like })}</Attention> : null} />
                ))}
            </ul>
            <InlineFold label={t('bankNotices.unproven.help')} className="igr:border-t igr:px-4 igr:py-3 igr:sm:px-5">
                <p className="igr:mt-1.5 igr:max-w-prose igr:text-muted-foreground">{t('bankNotices.unproven.helpBody')}</p>
            </InlineFold>
        </Card>
    );
}

function Row({ notice: n, canManage, why, children }: { notice: WaitingNotice; canManage: boolean; why: ReactNode; children?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = useWhen();
    const forget = useForgetNotice(workspace.id);
    return (
        <li className={cn(CARD_ROW, 'igr:flex-wrap')}>
            <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                <p className="igr:text-body igr:font-medium igr:break-words">{n.subject ?? t('bankNotices.waiting.noSubject')}</p>
                <p className="igr:text-caption igr:break-words igr:text-muted-foreground">
                    {n.from ?? n.domain} · {when(n.sent_at)}
                </p>
                {why !== null ? <div className="igr:mt-1">{why}</div> : null}
            </div>
            <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-1.5', children === undefined && 'igr:-ml-2.5 igr:sm:ml-0')}>
                {children}
                {canManage ? (
                    <Button
                        size="sm"
                        variant="ghost"
                        loading={forget.isPending}
                        onClick={() => forget.mutate(n.id, { onSuccess: () => toast.success(t('bankNotices.waiting.removed')), onError: (e) => toast.error(errorMessage(e, t)) })}
                    >
                        {t('bankNotices.waiting.remove')}
                    </Button>
                ) : null}
            </div>
        </li>
    );
}
