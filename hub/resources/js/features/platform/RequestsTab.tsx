import { Inbox } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/misc';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type PlatformOverview, usePlanRequestAction } from './api';
import { usePlanText } from './ChangePlan';

type Request = PlatformOverview['plan_requests'][number];

/** Plataforma → Pedidos de plan: quién pidió cambiar y a cuál, para aplicarlo o rechazarlo ahí mismo. */
export function RequestsTab({ data }: { data: PlatformOverview }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const phone = useMedia(PHONE_QUERY);
    const plan = usePlanText(data.plans);
    if (data.plan_requests.length === 0) return <EmptyState icon={Inbox} title={t('platform.requests.empty')} description={t('platform.requests.emptyHelp')} />;
    const change = (r: Request) => (
        <>
            {r.from_plan === r.to_plan ? t('platform.requests.keeps', { plan: plan.name(r.to_plan) }) : t('platform.requests.fromTo', { from: plan.name(r.from_plan), to: plan.name(r.to_plan) })}
            {r.billing_cycle ? <span className="igr:text-muted-foreground"> · {t(`platform.requests.${r.billing_cycle}`)}</span> : null}
        </>
    );

    return (
        <Card className="igr:overflow-hidden">
            {phone ? (
                <ul aria-label={t('platform.tabs.requests')} className="igr:divide-y">
                    {data.plan_requests.map((r) => (
                        <li key={r.id} className="igr:space-y-3 igr:p-4 igr:text-support">
                            <div>
                                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                                    <p className="igr:min-w-0 igr:font-medium">{r.account ?? '—'}</p>
                                    <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{formatDate(r.created_at, locale)}</span>
                                </div>
                                <p>{change(r)}</p>
                                {r.note ? <p className="igr:break-words igr:text-muted-foreground">{r.note}</p> : null}
                            </div>
                            <RequestButtons request={r} />
                        </li>
                    ))}
                </ul>
            ) : (
                <Table aria-label={t('platform.tabs.requests')}>
                    <THead>
                        <TR>
                            <TH>{t('platform.accounts.account')}</TH>
                            <TH>{t('platform.requests.change')}</TH>
                            <TH>{t('platform.requests.note')}</TH>
                            <TH>{t('platform.requests.date')}</TH>
                            <TH>
                                <span className="igr:sr-only">{t('platform.accounts.actions')}</span>
                            </TH>
                        </TR>
                    </THead>
                    <TBody>
                        {data.plan_requests.map((r) => (
                            <TR key={r.id}>
                                <TD className="igr:font-medium">{r.account ?? '—'}</TD>
                                <TD>{change(r)}</TD>
                                <TD className="igr:max-w-72 igr:break-words igr:text-muted-foreground">{r.note ?? '—'}</TD>
                                <TD className="igr:whitespace-nowrap">{formatDate(r.created_at, locale)}</TD>
                                <TD>
                                    <RequestButtons request={r} className="igr:justify-end" />
                                </TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            )}
        </Card>
    );
}

function RequestButtons({ request, className }: { request: Request; className?: string }) {
    const { t } = useTranslation();
    const act = usePlanRequestAction();
    const run = (action: 'apply' | 'reject') =>
        act.mutate({ id: request.id, action }, { onSuccess: () => toast.success(t('platform.saved')), onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) });
    const busy = (action: 'apply' | 'reject') => act.isPending && act.variables.action === action;
    const label = (action: 'apply' | 'reject') => t(`platform.requests.${action}For`, { account: request.account ?? '' });
    return (
        <div className={cn('igr:flex igr:gap-1.5', className)}>
            <Button size="sm" variant="ghost" loading={busy('reject')} disabled={act.isPending} aria-label={label('reject')} onClick={() => run('reject')}>
                {t('platform.requests.reject')}
            </Button>
            <Button size="sm" variant="soft" loading={busy('apply')} disabled={act.isPending} aria-label={label('apply')} onClick={() => run('apply')}>
                {t('platform.requests.apply')}
            </Button>
        </div>
    );
}
