import { RefreshCw } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Skeleton } from '@/components/ui/skeleton';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatPeriod, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type BillingOverview, useRefreshUsage } from './api';
import { splitMeters, usagePending, visibleCounts } from './model';
import { UsageMeter, formatMeterValue } from './UsageMeter';

/**
 * El uso del mes en palabras (0.34.0, A13): «De diciembre de 2026», sin ceros sueltos ni conteos internos. Si el mes todavía no se
 * calculó, se calcula solo al abrir la pantalla (0.84.0): nadie tiene que pedirlo. Actualizarlo a mano queda en un botón discreto.
 */
export function UsageCard({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const now = useNow();
    const refresh = useRefreshUsage(workspace.id);
    const { mutate } = refresh;
    const { limited, counts } = splitMeters(data.usage.meters);
    const shown = visibleCounts(counts);
    const pending = usagePending(data.usage);
    const asked = useRef(false);
    useEffect(() => {
        if (!pending || asked.current) return;
        asked.current = true;
        mutate();
    }, [pending, mutate]);

    const month = t('billing.usage.description', { period: formatPeriod(data.usage.period, locale) });
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={t('billing.usage.title')}
                description={data.usage.computed_at ? `${month} · ${t('billing.usage.computedAt', { at: formatRelative(data.usage.computed_at, locale, now) })}` : month}
                action={
                    pending ? undefined : (
                        <Button
                            variant="ghost"
                            size="sm"
                            loading={refresh.isPending}
                            onClick={() =>
                                mutate(undefined, {
                                    onSuccess: () => toast.success(t('billing.refreshed')),
                                    onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                                })
                            }
                        >
                            <RefreshCw />
                            {t('billing.refresh')}
                        </Button>
                    )
                }
            />
            <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                {pending ? (
                    refresh.isError ? (
                        <div role="alert" className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:text-support">
                            <p className="igr:text-muted-foreground">{t('billing.usage.failed')}</p>
                            <Button variant="outline" size="sm" onClick={() => mutate()}>
                                {t('common.retry')}
                            </Button>
                        </div>
                    ) : (
                        <div role="status" className="igr:space-y-3">
                            <p className="igr:text-support igr:text-muted-foreground">{t('billing.usage.calculating')}</p>
                            <Skeleton className="igr:h-2 igr:max-w-md igr:rounded-full" />
                        </div>
                    )
                ) : limited.length > 0 ? (
                    <div className="igr:grid igr:gap-x-8 igr:gap-y-5 igr:md:grid-cols-2 igr:2xl:grid-cols-3">
                        {limited.map((m) => (
                            <UsageMeter key={m.metric} meter={m} locale={locale} />
                        ))}
                    </div>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('billing.usage.noLimits')}</p>
                )}
            </div>
            {!pending && shown.length > 0 ? (
                <FigureStrip bleed label={t('billing.usage.counts')}>
                    {shown.map((m) => (
                        <FigureItem key={m.metric} label={t(`billing.metric.${m.metric}`)} value={formatMeterValue(m.metric, m.value, locale)} />
                    ))}
                </FigureStrip>
            ) : null}
        </Card>
    );
}
