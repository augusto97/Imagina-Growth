import { ArrowLeft, Check, RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { discountText } from '@/features/discount/discount';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { daySpan, formatDate, formatDateTime, formatEstimate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useInsight, useUpdateInsight } from './api';
import { ImpactFormula, InsightActionButton, InsightOutcome, InsightTriage, isOneClick } from './components';
import { FactList, daysLeft, useFactFormatter } from './facts';
import { SeverityBadge } from './severity';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { blockedByError } from '@/lib/staleQuery';

export function InsightDetailPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { insightId = '' } = useParams();
    const insight = useInsight(workspace.id, insightId);
    const update = useUpdateInsight(workspace.id);
    const canManage = useCan('manageMarketing');
    const format = useFactFormatter();

    const setStatus = (status: 'dismissed' | 'actioned' | 'seen') =>
        update.mutate(
            { id: insightId, status },
            {
                onSuccess: () => toast.success(t(`insights.toast.${status}`)),
                onError: () => toast.error(t('errors.generic')),
            },
        );

    if (blockedByError(insight)) {
        // Un enlace viejo o un id que no es de este negocio: se dice qué pasó y se vuelve a la lista (no «Algo salió mal»).
        return (
            <>
                <AutoBreadcrumbs />
                {isApiError(insight.error, 'not_found') ? (
                    <EmptyState
                        illustration="search"
                        title={t('insights.notFound.title')}
                        description={t('insights.notFound.description')}
                        action={
                            <Button asChild>
                                <Link to={`/w/${workspace.id}/hallazgos`}>
                                    <ArrowLeft aria-hidden />
                                    {t('insights.notFound.back')}
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <ErrorState error={insight.error} onRetry={() => void insight.refetch()} />
                )}
            </>
        );
    }
    if (insight.isPending) {
        return (
            <div className="igr:space-y-3">
                <Skeleton className="igr:h-8 igr:w-2/3" />
                <Skeleton className="igr:h-40" />
                <Skeleton className="igr:h-56" />
            </div>
        );
    }

    const i = insight.data;
    const open = i.status === 'new' || i.status === 'seen' || i.status === 'snoozed';
    const action = i.action;
    const left = open ? daysLeft(i, workspace.timezone) : null;

    return (
        <div className="igr:max-w-4xl">
            <StaleLine query={insight} />
            <AutoBreadcrumbs />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <SeverityBadge severity={i.severity} />
                <Badge variant="outline">
                    {i.status === 'snoozed' && i.snoozed_until
                        ? t('insights.snoozedUntil', { date: formatDate(i.snoozed_until, workspace.locale, workspace.timezone) })
                        : t(`insights.status.${i.status}`)}
                </Badge>
                {left !== null ? <Badge variant="outline">{t('insights.daysLeft', { count: left })}</Badge> : null}
                <span className="igr:text-caption igr:text-muted-foreground">
                    {[t(`insights.category.${i.category}`), t(`insights.detector.${i.detector}`, { defaultValue: '' })].filter(Boolean).join(' · ')}
                </span>
            </div>
            <h1 className="igr:mt-2 igr:text-title igr:font-semibold igr:text-balance">{i.title}</h1>
            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                {i.period_start && i.period_end
                    ? `${t('insights.period', daySpan(i.period_start, i.period_end, workspace.locale))} · `
                    : ''}
                {t('insights.detectedAt', { date: formatDateTime(i.created_at, workspace.locale, workspace.timezone) })}
            </p>

            <div className="igr:mt-5 igr:grid igr:gap-4 igr:md:grid-cols-[1fr_340px]">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('insights.whatToDo')}</CardTitle>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        {action ? (
                            <>
                                {/* El botón ya dice qué se hace: el mismo texto encima se leía dos veces. Sin botón, queda el texto. */}
                                {open || !action.kind || action.kind === 'link' || action.kind === 'url' ? (
                                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                        <InsightActionButton insight={i} />
                                    </div>
                                ) : (
                                    <p className="igr:text-support">{action.label}</p>
                                )}
                                {isOneClick(i) ? (
                                    <p className="igr:text-caption igr:text-muted-foreground">
                                        {t(`insights.oneClick.${action.kind ?? 'activate_flow'}`)}
                                        {action.discount ? ` ${discountText(t, action.discount)}` : ''}
                                    </p>
                                ) : null}
                                <InsightOutcome insight={i} />
                            </>
                        ) : (
                            <p className="igr:text-support igr:text-muted-foreground">{t('insights.noAction')}</p>
                        )}
                        {canManage ? (
                            <div className="igr:flex igr:flex-wrap igr:gap-2 igr:border-t igr:pt-3">
                                {open ? (
                                    <>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            loading={update.isPending && update.variables.status === 'actioned'}
                                            onClick={() => setStatus('actioned')}
                                        >
                                            <Check />
                                            {t('insights.markActioned')}
                                        </Button>
                                        <InsightTriage insight={i} />
                                    </>
                                ) : i.status !== 'expired' ? (
                                    <Button size="sm" variant="outline" loading={update.isPending} onClick={() => setStatus('seen')}>
                                        <RotateCcw />
                                        {t('insights.reopen')}
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                        {canManage && open ? <p className="igr:text-caption igr:text-muted-foreground">{t('insights.dismissHelp')}</p> : null}
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('insights.impact')}</CardTitle>
                        <CardDescription>{t('insights.impactHelp')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{i.impact === null ? '—' : t('common.aboutStart', { amount: formatEstimate(i.impact, workspace.currency, workspace.locale) })}</p>
                        {i.formula ? <ImpactFormula insight={i} /> : null}
                        {i.assumptions.length > 0 ? (
                            <ul className="igr:space-y-1 igr:text-caption igr:text-muted-foreground">
                                {i.assumptions.map((a, k) => (
                                    <li key={k}>{a}</li>
                                ))}
                            </ul>
                        ) : null}
                        {i.formula?.terms.some((term) => term.assumption) ? <p className="igr:text-caption igr:text-muted-foreground">{t('insights.formula.help')}</p> : null}
                    </CardContent>
                </Card>
            </div>

            <Card className="igr:mt-4">
                <CardHeader>
                    <CardTitle>{t('insights.factsTitle')}</CardTitle>
                    <CardDescription>{t('insights.factsHelp')}</CardDescription>
                </CardHeader>
                <CardContent>
                    <FactList facts={i.facts} format={format} />
                </CardContent>
            </Card>
        </div>
    );
}
