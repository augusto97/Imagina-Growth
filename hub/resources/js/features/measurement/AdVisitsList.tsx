import { useTranslation } from 'react-i18next';
import { CARD_ROWS } from '@/components/ui/card';
import { InlineFold } from '@/components/ui/fold';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { costWhy, listedAds, NETWORKS } from './adVisits';
import type { AdVisitsReport, AdVisitsRow, UnknownVisits } from './adVisitsApi';
import { Pending } from './Pending';

/** En el celular, cada campaña en su bloque: cuántas personas llegaron y cuánto costó cada una primero; lo demás, en un renglón de apoyo. */
export function AdVisitsList({ data, shown }: { data: AdVisitsReport; shown: number }) {
    const { t } = useTranslation();
    return (
        <ul className={cn(CARD_ROWS, 'igr:border-t-0')} aria-label={t('adVisits.table.label')}>
            {data.campaigns.slice(0, shown).map((c, i) => {
                const ads = listedAds(c);
                return (
                    <li key={`${c.platform}-${c.id ?? c.name ?? i}`} className="igr:space-y-2 igr:p-4">
                        <Item row={c} min={data.min} currency={data.currency} name={c.name ?? t(c.id ? 'adVisits.table.unnamedCampaign' : 'adVisits.table.noCampaign')} under={NETWORKS[c.platform]} />
                        {ads.length > 0 ? (
                            <InlineFold label={t('adVisits.card.ads', { count: ads.length })}>
                                <ul className="igr:mt-3 igr:space-y-4 igr:border-l igr:pl-3">
                                    {ads.map((ad, j) => (
                                        <li key={ad.id ?? `sin-${j}`}>
                                            <Item row={ad} min={data.min} currency={data.currency} name={ad.name ?? t(ad.id ? 'adVisits.table.unnamedAd' : 'adVisits.table.wholeCampaign')} />
                                        </li>
                                    ))}
                                </ul>
                            </InlineFold>
                        ) : null}
                    </li>
                );
            })}
            {data.unidentified.map((u) => (
                <li key={`${u.reason}-${u.platform ?? ''}`} className="igr:p-4">
                    <UnknownItem row={u} />
                </li>
            ))}
        </ul>
    );
}

function Arrived({ row }: { row: Pick<AdVisitsRow, 'arrived' | 'visits'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (value: number) => formatNumber(value, workspace.locale);
    return (
        <p className="igr:text-body">
            <span className="igr:font-semibold igr:text-foreground">{t('adVisits.card.arrived', { count: row.arrived, n: n(row.arrived) })}</span>{' '}
            <span className="igr:text-muted-foreground">{t('adVisits.card.of', { count: row.visits, n: n(row.visits) })}</span>
        </p>
    );
}

function Item({ row, name, under, min, currency }: { row: AdVisitsRow; name: string; under?: string; min: number; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string) => formatMoney(v, currency, workspace.locale);
    // Lo que se sabe de la campaña y no de cuál anuncio no tiene gasto propio: no le falta nada que explicar.
    const why = under === undefined && row.id === null ? null : costWhy(row);
    const few = why === null && row.cost_per_visit !== null && row.cost_per_arrival === null;
    const more = [
        row.spend !== null && Number(row.spend) > 0 ? t('adVisits.card.spend', { amount: money(row.spend) }) : null,
        row.cost_per_visit !== null ? t('adVisits.card.costVisit', { amount: money(row.cost_per_visit) }) : null,
        row.chats ? t('adVisits.count.chats', { count: row.chats, n: formatNumber(row.chats, workspace.locale) }) : null,
        row.sales && row.sales.orders > 0 ? t('adVisits.card.sales', { amount: money(row.sales.revenue) }) : null,
    ].filter(Boolean);
    return (
        <div className="igr:space-y-1">
            <p className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                <span className={cn('igr:min-w-0 igr:break-words', under ? 'igr:text-body igr:font-medium' : 'igr:text-support igr:font-medium')}>{name}</span>
                {under ? <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{under}</span> : null}
            </p>
            <Arrived row={row} />
            {row.cost_per_arrival !== null ? (
                <p className="igr:text-section igr:font-semibold igr:tabular-nums">{t('adVisits.card.costArrival', { amount: money(row.cost_per_arrival) })}</p>
            ) : why !== null && !(why === 'spend' && row.visits === 0) ? (
                <p className="igr:text-support igr:text-muted-foreground">{t(`adVisits.why.${why}`, { n: min })}</p>
            ) : few ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('adVisits.why.few', { n: min })}</p>
            ) : null}
            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{more.join(' · ')}</p>
            {row.upcoming + row.missed + row.unmarked > 0 ? (
                <p className="igr:text-caption igr:text-muted-foreground">
                    <Pending counts={row} />
                </p>
            ) : null}
        </div>
    );
}

function UnknownItem({ row }: { row: UnknownVisits }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-1">
            <p className="igr:text-support igr:font-medium">{t(`adVisits.unknown.${row.reason}`, { platform: row.platform ? NETWORKS[row.platform] : '' })}</p>
            {row.visits > 0 ? <Arrived row={row} /> : null}
            <p className="igr:text-caption igr:text-muted-foreground">{t(`adVisits.unknown.${row.reason}Help`)}</p>
        </div>
    );
}
