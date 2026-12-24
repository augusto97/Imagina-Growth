import { Fragment } from 'react';
import { useTranslation } from 'react-i18next';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { returnTimes, returnTone } from './adChats';
import { costWhy, listedAds, NETWORKS } from './adVisits';
import type { AdVisitsReport, AdVisitsRow, UnknownVisits } from './adVisitsApi';
import { Pending } from './Pending';

const RIGHT = 'igr:text-right igr:tabular-nums';

/** Cada campaña con sus anuncios, de izquierda a derecha como pasa: se gasta, escriben, agendan, llegan y compran. */
export function AdVisitsTable({ data, shown }: { data: AdVisitsReport; shown: number }) {
    const { t } = useTranslation();
    // Los chats y sus ventas son de Meta: sin chats de anuncios, esas dos columnas estarían vacías.
    const chats = data.totals.chats > 0;
    return (
        <Table aria-label={t('adVisits.table.label')}>
            <THead>
                <TR>
                    <TH>{t('adVisits.table.ad')}</TH>
                    <TH className="igr:text-right">{t('adVisits.table.spend')}</TH>
                    {chats ? <TH className="igr:text-right">{t('adVisits.table.chats')}</TH> : null}
                    <TH className="igr:text-right">{t('adVisits.table.visits')}</TH>
                    <TH className="igr:text-right">{t('adVisits.table.arrived')}</TH>
                    <TH className="igr:text-right">{t('adVisits.table.costVisit')}</TH>
                    <TH className="igr:text-right igr:whitespace-normal">{t('adVisits.table.costArrival')}</TH>
                    {chats ? <TH className="igr:text-right">{t('adVisits.table.sales')}</TH> : null}
                </TR>
            </THead>
            <TBody>
                {data.campaigns.slice(0, shown).map((c, i) => {
                    const ads = listedAds(c);
                    const only = c.ads.length === 1 ? c.ads[0]?.name : null;
                    return (
                        <Fragment key={`${c.platform}-${c.id ?? c.name ?? i}`}>
                            <Row row={c} min={data.min} currency={data.currency} chats={chats} name={c.name ?? t(c.id ? 'adVisits.table.unnamedCampaign' : 'adVisits.table.noCampaign')} under={[NETWORKS[c.platform], only ? t('adVisits.table.onlyAd', { name: only }) : null].filter(Boolean).join(' · ')} />
                            {ads.map((ad, j) => (
                                <Row key={ad.id ?? `sin-${j}`} row={ad} min={data.min} currency={data.currency} chats={chats} nested name={ad.name ?? t(ad.id ? 'adVisits.table.unnamedAd' : 'adVisits.table.wholeCampaign')} />
                            ))}
                        </Fragment>
                    );
                })}
                {data.unidentified.map((u) => (
                    <Unknown key={`${u.reason}-${u.platform ?? ''}`} row={u} chats={chats} currency={data.currency} />
                ))}
            </TBody>
        </Table>
    );
}

function Row({ row, name, under, nested = false, min, currency, chats }: { row: AdVisitsRow; name: string; under?: string; nested?: boolean; min: number; currency: string; chats: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string) => formatMoney(v, currency, workspace.locale);
    // Lo que se sabe de la campaña y no de cuál anuncio no tiene gasto propio: no le falta nada que explicar.
    const loose = nested && row.id === null;
    const why = costWhy(row);
    const spent = row.spend !== null && Number(row.spend) > 0;
    return (
        <TR>
            <TD className="igr:min-w-44 igr:max-w-72">
                <p className={cn('igr:break-words', nested ? 'igr:pl-4 igr:text-muted-foreground' : 'igr:font-medium')}>{name}</p>
                {under ? <p className="igr:text-caption igr:text-muted-foreground">{under}</p> : null}
            </TD>
            <TD className={cn(RIGHT, 'igr:whitespace-nowrap', !spent && 'igr:text-muted-foreground')}>{spent ? money(row.spend ?? '0') : '—'}</TD>
            {chats ? <TD className={cn(RIGHT, row.chats === null && 'igr:text-muted-foreground')}>{row.chats === null ? '—' : formatNumber(row.chats, workspace.locale)}</TD> : null}
            <TD className={cn(RIGHT, row.visits === 0 && 'igr:text-muted-foreground')}>{formatNumber(row.visits, workspace.locale)}</TD>
            <TD className={RIGHT}>
                <span className={row.arrived > 0 ? 'igr:font-semibold igr:text-foreground' : 'igr:text-muted-foreground'}>{formatNumber(row.arrived, workspace.locale)}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                    <Pending counts={row} missed={false} />
                </span>
            </TD>
            {why !== null || row.visits === 0 ? (
                <TD colSpan={2} className="igr:text-right igr:text-caption igr:text-muted-foreground">
                    {why === null || loose || (why === 'spend' && row.visits === 0) ? '—' : t(`adVisits.why.${why}`, { n: min })}
                </TD>
            ) : (
                <>
                    <TD className={cn(RIGHT, 'igr:whitespace-nowrap')}>{money(row.cost_per_visit ?? '0')}</TD>
                    <TD className={cn(RIGHT, row.cost_per_arrival === null ? 'igr:text-caption igr:text-muted-foreground' : 'igr:font-semibold igr:whitespace-nowrap igr:text-foreground')}>
                        {row.cost_per_arrival === null ? t('adVisits.why.few', { n: min }) : money(row.cost_per_arrival)}
                    </TD>
                </>
            )}
            {chats ? <Sales row={row} money={money} /> : null}
        </TR>
    );
}

function Sales({ row, money }: { row: Pick<AdVisitsRow, 'sales' | 'return'>; money: (v: string) => string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { sales } = row;
    if (sales === null || sales.orders === 0) {
        return <TD className="igr:text-right igr:text-muted-foreground igr:tabular-nums">{sales === null ? '—' : money('0')}</TD>;
    }
    const times = returnTimes(row.return, workspace.locale);
    const tone = returnTone(row.return);
    return (
        <TD className={RIGHT}>
            <span className="igr:whitespace-nowrap">{money(sales.revenue)}</span>
            <span className={cn('igr:block igr:text-caption', tone === 'good' ? 'igr:text-success' : tone === 'low' ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                {times !== null ? t('measurement.adChats.times', { n: times }) : t('adVisits.count.sales', { count: sales.orders, n: formatNumber(sales.orders, workspace.locale) })}
            </span>
        </TD>
    );
}

/** Lo que no se sabe de dónde vino, al final y con su nombre: sin estas filas la suma no daría el total. */
function Unknown({ row, chats, currency }: { row: UnknownVisits; chats: boolean; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <TR>
            <TD className="igr:max-w-72">
                <p className="igr:text-muted-foreground">{t(`adVisits.unknown.${row.reason}`, { platform: row.platform ? NETWORKS[row.platform] : '' })}</p>
                <p className="igr:text-caption igr:text-muted-foreground">{t(`adVisits.unknown.${row.reason}Help`)}</p>
            </TD>
            <TD className="igr:text-right igr:text-muted-foreground">—</TD>
            {chats ? <TD className={cn(RIGHT, row.chats === null && 'igr:text-muted-foreground')}>{row.chats === null ? '—' : formatNumber(row.chats, workspace.locale)}</TD> : null}
            <TD className={RIGHT}>{formatNumber(row.visits, workspace.locale)}</TD>
            <TD className={RIGHT}>
                {formatNumber(row.arrived, workspace.locale)}
                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                    <Pending counts={row} missed={false} />
                </span>
            </TD>
            <TD colSpan={2} className="igr:text-right igr:text-muted-foreground">
                —
            </TD>
            {chats ? <Sales row={{ sales: row.sales, return: null }} money={(v) => formatMoney(v, currency, workspace.locale)} /> : null}
        </TR>
    );
}
