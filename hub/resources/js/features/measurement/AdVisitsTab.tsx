import { TrendingUp } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { FxNote } from '@/components/ui/fx-note';
import { Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { SpendNotes } from '@/components/ui/spend-note';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { AD_CHAT_PERIODS, returnTimes } from './adChats';
import { AdChatsTab } from './AdChatsTab';
import { adVisitsEmpty, costWhy, NETWORKS, toMark } from './adVisits';
import { type AdVisitsReport, useAdVisits, type VisitCounts } from './adVisitsApi';
import { AdVisitsList } from './AdVisitsList';
import { AdVisitsTable } from './AdVisitsTable';
import { Pending } from './Pending';
import { WhereFrom } from './WhereFrom';

/** Cuántas campañas se ven de entrada y cuántas suma «Ver más», como en «Chats y ventas». */
const PAGE = 25;

/**
 * La primera pestaña de Anuncios y conversiones. En un negocio con agenda, del anuncio a la persona que llegó (0.94.0); en los demás,
 * «Chats y ventas» como siempre.
 */
export function AdResultsTab({ withoutPlatforms = false }: { withoutPlatforms?: boolean }) {
    const { workspace } = useWorkspace();
    const [days, setDays] = useState<number>(30);
    const report = useAdVisits(workspace.id, days, workspace.timezone);
    if (report.isPending) {
        return <AdVisitsSkeleton />;
    }
    if (report.data !== undefined && !report.data.enabled) {
        return <AdChatsTab withoutPlatforms={withoutPlatforms} />;
    }
    if (blockedByError(report) || report.data === undefined) {
        return <ErrorState error={report.error} onRetry={() => void report.refetch()} />;
    }
    return (
        <>
            <StaleLine query={report} />
            <AdVisits data={report.data} days={days} onDays={setDays} titled={withoutPlatforms} />
        </>
    );
}

/** `titled`: sin cuentas conectadas no hay pestañas que digan qué es esto. */
function AdVisits({ data, days, onDays, titled }: { data: AdVisitsReport; days: number; onDays: (days: number) => void; titled: boolean }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const [shown, setShown] = useState(PAGE);
    const { workspace } = useWorkspace();
    const period = (
        <Select aria-label={t('measurement.filters.period')} className="igr:w-auto" value={days} onChange={(e) => onDays(Number(e.target.value))}>
            {AD_CHAT_PERIODS.map((d) => (
                <option key={d} value={d}>
                    {t('measurement.filters.lastDays', { count: d })}
                </option>
            ))}
        </Select>
    );
    if (adVisitsEmpty(data)) {
        return (
            <div className="igr:space-y-4">
                <div className="igr:flex igr:justify-end">{period}</div>
                <EmptyState
                    illustration="conversations"
                    title={t('adVisits.empty.title')}
                    description={t('adVisits.empty.description')}
                    steps={[t('adVisits.empty.step1'), t('adVisits.empty.step2'), t('adVisits.empty.step3')]}
                />
                <WhereFrom fixes={data.fixes} />
            </div>
        );
    }
    const left = data.campaigns.length - shown;
    const number = (n: number) => formatNumber(n, workspace.locale);
    const more =
        left > 0 ? (
            <div className="igr:border-t igr:p-2 igr:text-center">
                <Button variant="ghost" size="sm" onClick={() => setShown(shown + PAGE)}>
                    {t('adVisits.table.more', { count: left })}
                </Button>
            </div>
        ) : data.rest ? (
            <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                {t('adVisits.table.rest', { campaigns: number(data.rest.campaigns), visits: number(data.rest.visits), arrived: number(data.rest.arrived) })}
            </p>
        ) : null;
    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <div className="igr:min-w-0 igr:flex-1 igr:basis-72">
                    {titled ? <h2 className="igr:text-section igr:font-semibold">{t('adVisits.tab')}</h2> : null}
                    <p className="igr:text-support igr:text-muted-foreground">{t('adVisits.help', { count: data.window_days })}</p>
                </div>
                {period}
            </div>
            {data.conclusion ? (
                <Callout tone="brand" icon={TrendingUp} title={data.conclusion.text}>
                    {t('adVisits.conclusion.help')}
                </Callout>
            ) : null}
            <Figures data={data} />
            <UnmarkedNotice counts={data.all} />
            <SpendNotes notes={data.notes} missingRate={data.missing_rate} currency={data.currency} locale={workspace.locale} />
            <Card className="igr:overflow-hidden">
                {phone ? <AdVisitsList data={data} shown={shown} /> : <AdVisitsTable data={data} shown={shown} />}
                {more}
            </Card>
            <WhereFrom fixes={data.fixes} />
            {data.missing_rate ? null : <FxNote meta={data.fx} locale={workspace.locale} perDay />}
        </div>
    );
}

/** De a tres: arriba lo que pasó (se gastó, agendaron, llegaron); abajo, lo que costó y lo que dejó. */
const THIRD = 'igr:md:basis-3/10';

/** Lo que trajeron los anuncios, en el orden en que pasa: se gasta, agendan, llegan y compran. */
function Figures({ data }: { data: AdVisitsReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { totals, all } = data;
    const number = (n: number) => formatNumber(n, workspace.locale);
    const money = (value: string | null) => (value === null ? '—' : formatMoney(value, data.currency, workspace.locale));
    const why = costWhy(totals);
    // Lo que falta para saber el costo se dice una vez, debajo de la primera de las dos.
    const reason = why === null ? null : t(`adVisits.why.${why}`, { n: number(data.min) });
    // «$0» solo si de verdad no se gastó: sin la cuenta de anuncios conectada no se sabe.
    const spendKnown = Number(totals.spend) > 0 || (data.platforms.length > 0 && why !== 'account' && why !== 'linkedin' && why !== 'filling');
    const leftOut = totals.left_out.length > 0 ? t('adVisits.figures.leftOut', { platforms: totals.left_out.map((p) => NETWORKS[p]).join(', ') }) : undefined;
    const times = returnTimes(totals.return, workspace.locale);
    const each = { size: 'lg', className: THIRD } as const;
    return (
        <Card className="igr:overflow-hidden">
            <FigureStrip bleed className="igr:border-t-0" label={t('adVisits.figures.label')}>
                <FigureItem {...each} label={t('adVisits.figures.spend')} help={t('adVisits.figures.spendHelp')} value={spendKnown ? money(totals.spend) : '—'} />
                <FigureItem
                    {...each}
                    label={t('adVisits.figures.visits')}
                    help={t('adVisits.figures.visitsHelp')}
                    value={number(totals.visits)}
                    hint={all.visits > totals.visits ? t('adVisits.figures.visitsOf', { n: number(all.visits) }) : undefined}
                />
                <FigureItem {...each} label={t('adVisits.figures.arrived')} help={t('adVisits.figures.arrivedHelp')} value={number(totals.arrived)} hint={totals.upcoming + totals.missed + totals.unmarked > 0 ? <Pending counts={totals} /> : undefined} />
                <FigureItem {...each} label={t('adVisits.figures.costVisit')} help={t('adVisits.figures.costVisitHelp')} value={money(totals.cost_per_visit)} hint={reason ?? leftOut} />
                <FigureItem {...each} label={t('adVisits.figures.costArrival')} help={t('adVisits.figures.costArrivalHelp')} value={money(totals.cost_per_arrival)} hint={reason !== null || totals.cost_per_arrival !== null ? undefined : t('adVisits.why.few', { n: number(data.min) })} />
                {totals.chats > 0 ? (
                    <FigureItem
                        {...each}
                        label={t('adVisits.figures.sales')}
                        help={t('adVisits.figures.salesHelp')}
                        value={money(totals.sales.revenue)}
                        hint={times !== null && totals.sales.orders > 0 ? t('adVisits.count.times', { n: times }) : t('adVisits.count.chats', { count: totals.chats, n: number(totals.chats) })}
                    />
                ) : null}
            </FigureStrip>
        </Card>
    );
}

/** Las que ya pasaron y nadie marcó: sin eso no se sabe quién llegó. Lleva a la lista para marcarlas de una vez. */
function UnmarkedNotice({ counts }: { counts: VisitCounts }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canMark = useCan('useLeads');
    const { now, late } = toMark(counts);
    if (now === 0) {
        return late > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('adVisits.unmarked.old', { count: late, days: 60 })}</p> : null;
    }
    return (
        <Callout
            tone="warning"
            title={t('adVisits.unmarked.title', { count: now })}
            action={
                canMark ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/agenda?sin-marcar=1`}>{t('adVisits.unmarked.action', { count: now })}</Link>
                    </Button>
                ) : undefined
            }
        >
            <p>{t('adVisits.unmarked.body', { count: now })}</p>
            {late > 0 ? <p className="igr:mt-1">{t('adVisits.unmarked.old', { count: late, days: 60 })}</p> : null}
        </Callout>
    );
}

function AdVisitsSkeleton() {
    return (
        <div className="igr:space-y-4" aria-busy>
            <Skeleton className="igr:h-9 igr:w-full igr:max-w-lg" />
            <Card className="igr:overflow-hidden">
                <FigureStrip bleed className="igr:border-t-0">
                    {[0, 1, 2, 3, 4, 5].map((i) => (
                        <FigureItem key={i} size="lg" className={THIRD} label={<Skeleton className="igr:h-3 igr:w-20" />} value={<Skeleton className="igr:mt-1 igr:h-6 igr:w-16" />} />
                    ))}
                </FigureStrip>
            </Card>
            <Skeleton className="igr:h-64 igr:rounded-xl" />
        </div>
    );
}
