import { Link2 } from 'lucide-react';
import { Fragment, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { FxNote } from '@/components/ui/fx-note';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { SpendNotes } from '@/components/ui/spend-note';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { AD_CHAT_PERIODS, adChatsEmpty, returnTimes, returnTone, visibleAds } from './adChats';
import { type AdChatsRow, type AdChatsSales, useAdChats } from './api';

/*
 * «Chats y ventas» de Anuncios y conversiones (0.29.0, R4): por campaña y por anuncio de Meta, lo que se gastó, los chats
 * que llegaron desde el anuncio, lo que vendieron esos chats y el retorno (ventas ÷ gasto). Las cifras las arma el hub
 * (`AdChatsReport`); las ventas son las de conversaciones de siempre (las mismas del Inicio), solo repartidas por anuncio.
 */

/** Cuántas campañas se ven de entrada y cuántas suma «Ver más» (las mismas de «Gasto en anuncios»). */
const PAGE = 25;

export function AdChatsTab({ withoutPlatforms = false }: { withoutPlatforms?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const [days, setDays] = useState<number>(30);
    const [shown, setShown] = useState(PAGE);
    const report = useAdChats(workspace.id, days, workspace.timezone);
    const connections = `/w/${workspace.id}/conexiones?tarjeta=meta`;

    if (report.isPending) {
        return (
            <div className="igr:space-y-3">
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
                <Skeleton className="igr:h-48 igr:rounded-xl" />
            </div>
        );
    }
    if (blockedByError(report)) {
        return <ErrorState error={report.error} onRetry={() => void report.refetch()} />;
    }
    const data = report.data;
    const left = data.campaigns.length - shown;
    const all = data.campaigns_total ?? data.campaigns.length;
    const money = (value: string) => formatMoney(value, data.currency, workspace.locale);
    const times = (ratio: number | null) => {
        const n = returnTimes(ratio, workspace.locale);
        return n === null ? t('measurement.adChats.noReturn') : t('measurement.adChats.times', { n });
    };

    const period = (
        <Select aria-label={t('measurement.filters.period')} className="igr:w-auto" value={days} onChange={(e) => setDays(Number(e.target.value))}>
            {AD_CHAT_PERIODS.map((d) => (
                <option key={d} value={d}>
                    {t('measurement.filters.lastDays', { count: d })}
                </option>
            ))}
        </Select>
    );

    if (adChatsEmpty(data)) {
        return (
            <div className="igr:space-y-3">
                <div className="igr:flex igr:justify-end">{period}</div>
                <SpendNotes notes={data.notes} missingRate={data.missing_rate} currency={data.currency} locale={workspace.locale} />
                <EmptyState
                    illustration="conversations"
                    title={t('measurement.adChats.empty.title')}
                    description={t('measurement.adChats.empty.description')}
                    steps={[t('measurement.adChats.empty.step1'), t('measurement.adChats.empty.step2'), t('measurement.adChats.empty.step3')]}
                    action={
                        canManage && !data.has_spend && data.notes.length === 0 ? (
                            <Button asChild>
                                <Link to={connections}>
                                    <Link2 aria-hidden />
                                    {t('measurement.adChats.connect')}
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />
            </div>
        );
    }

    return (
        <div className="igr:space-y-4">
            <StaleLine query={report} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-support igr:text-muted-foreground">{t('measurement.adChats.help', { count: data.window_days })}</p>
                {period}
            </div>

            <StatGrid>
                <StatCard label={t('measurement.adChats.spend')} value={data.has_spend && data.totals.spend !== null ? money(data.totals.spend) : '—'} help={t('measurement.adChats.spendHelp')} />
                <StatCard label={t('measurement.adChats.chats')} value={formatNumber(data.totals.chats, workspace.locale)} help={t('measurement.adChats.chatsHelp')} />
                <StatCard
                    label={t('measurement.adChats.sales')}
                    value={money(data.totals.sales.revenue)}
                    hint={t('measurement.adChats.orders', { count: data.totals.sales.orders, n: formatNumber(data.totals.sales.orders, workspace.locale) })}
                    help={t('measurement.adChats.salesHelp', { count: data.window_days })}
                />
                <StatCard label={t('measurement.adChats.return')} value={times(data.totals.return)} help={t('measurement.adChats.returnHelp')} />
            </StatGrid>

            <SpendNotes notes={data.notes} missingRate={data.missing_rate} currency={data.currency} locale={workspace.locale} />
            {!data.has_spend && data.notes.length === 0 && (
                <Callout
                    tone="info"
                    title={t(withoutPlatforms ? 'measurement.adChats.noPlatformTitle' : 'measurement.adChats.noSpendTitle')}
                    action={
                        canManage ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={connections}>{t('measurement.adChats.connect')}</Link>
                            </Button>
                        ) : undefined
                    }
                >
                    {t('measurement.adChats.noSpend')}
                </Callout>
            )}

            <Card className="igr:overflow-hidden">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('measurement.adChats.col.ad')}</TH>
                            <TH className="igr:text-right">{t('measurement.adChats.col.spend')}</TH>
                            <TH className="igr:text-right">{t('measurement.adChats.col.chats')}</TH>
                            <TH className="igr:text-right">{t('measurement.adChats.col.sales')}</TH>
                            <TH className="igr:text-right">{t('measurement.adChats.col.return')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {data.campaigns.slice(0, shown).map((campaign) => (
                            <Fragment key={`c-${campaign.id ?? 'none'}`}>
                                <Row row={campaign} name={campaign.name ?? t(campaign.id ? 'measurement.adChats.unnamedCampaign' : 'measurement.adChats.noCampaign')} strong money={money} times={times} />
                                {visibleAds(campaign).map((ad) => (
                                    <Row key={`a-${campaign.id ?? 'none'}-${ad.id ?? 'campaign'}`} row={ad} name={ad.name ?? t(ad.id ? 'measurement.adChats.unnamedAd' : 'measurement.adChats.wholeCampaign')} money={money} times={times} nested />
                                ))}
                            </Fragment>
                        ))}
                        {data.unidentified.chats > 0 && (
                            <TR>
                                <TD>
                                    <p className="igr:text-support igr:font-medium">{t('measurement.adChats.unidentified')}</p>
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('measurement.adChats.unidentifiedHelp')}</p>
                                </TD>
                                <TD className="igr:text-right igr:text-muted-foreground">—</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(data.unidentified.chats, workspace.locale)}</TD>
                                <TD className="igr:text-right"><Sales sales={data.unidentified.sales} money={money} /></TD>
                                <TD className="igr:text-right igr:text-muted-foreground">—</TD>
                            </TR>
                        )}
                    </TBody>
                </Table>
                {left > 0 ? (
                    <div className="igr:border-t igr:p-2 igr:text-center">
                        <Button variant="ghost" size="sm" onClick={() => setShown(shown + PAGE)}>
                            {t('measurement.spend.more', { count: left })}
                        </Button>
                    </div>
                ) : all > data.campaigns.length ? (
                    <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                        {t('measurement.adChats.cut', { shown: formatNumber(data.campaigns.length, workspace.locale), total: formatNumber(all, workspace.locale) })}
                    </p>
                ) : null}
            </Card>
            {/* El gasto de una cuenta publicitaria en otra moneda se pasó a la del negocio: la tasa y su fuente (revisión 2026-12). */}
            {!data.missing_rate && <FxNote meta={data.fx} locale={workspace.locale} perDay />}
        </div>
    );
}

function Row({ row, name, strong = false, nested = false, money, times }: { row: AdChatsRow; name: string; strong?: boolean; nested?: boolean; money: (v: string) => string; times: (r: number | null) => string }) {
    const { workspace } = useWorkspace();
    const tone = returnTone(row.return);
    return (
        <TR>
            <TD className={cn(nested && 'igr:pl-8')}>
                <span className={cn('igr:text-support', strong ? 'igr:font-medium' : 'igr:text-muted-foreground')}>{name}</span>
            </TD>
            <TD className="igr:text-right igr:tabular-nums">{row.spend !== null && Number(row.spend) > 0 ? money(row.spend) : '—'}</TD>
            <TD className="igr:text-right igr:tabular-nums">{formatNumber(row.chats, workspace.locale)}</TD>
            <TD className="igr:text-right">
                <Sales sales={row.sales} money={money} />
            </TD>
            <TD className={cn('igr:text-right igr:tabular-nums', tone === 'good' && 'igr:text-success', tone === 'low' && 'igr:text-warning', tone === null && 'igr:text-muted-foreground')}>{times(row.return)}</TD>
        </TR>
    );
}

function Sales({ sales, money }: { sales: AdChatsSales; money: (v: string) => string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (sales.orders === 0) {
        return <span className="igr:text-muted-foreground igr:tabular-nums">{money('0')}</span>;
    }
    return (
        <span className="igr:tabular-nums">
            {money(sales.revenue)}
            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('measurement.adChats.orders', { count: sales.orders, n: formatNumber(sales.orders, workspace.locale) })}</span>
        </span>
    );
}
