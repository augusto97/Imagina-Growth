import { Wallet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { SpendNotes } from '@/components/ui/spend-note';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useSpend } from './api';
import { PlatformMark, PlatformName } from './bits';

/** Cuántas campañas se ven de entrada y cuántas suma «Ver más» (0.81.0: antes se cortaba en 50 sin decirlo). */
const PAGE = 25;

export function SpendTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState(30);
    const [shown, setShown] = useState(PAGE);
    const spend = useSpend(workspace.id, days, workspace.timezone);

    if (spend.isPending) {
        return <Skeleton className="igr:h-48" />;
    }
    if (blockedByError(spend)) {
        return <ErrorState error={spend.error} onRetry={() => void spend.refetch()} />;
    }
    const data = spend.data;
    const left = data.by_campaign.length - shown;
    const clicks = (n: number | undefined) => t('measurement.spend.clicks', { count: n ?? 0, n: formatNumber(n ?? 0, workspace.locale) });

    return (
        <div className="igr:space-y-4">
            <StaleLine query={spend} />
            <SpendNotes notes={data.notes} currency={workspace.currency} locale={workspace.locale} />
            <Card className="igr:overflow-hidden">
                <CardHeading
                    title={t('measurement.spend.title')}
                    description={t('measurement.spend.help')}
                    action={
                        <Select aria-label={t('measurement.filters.period')} className="igr:w-auto" value={days} onChange={(e) => setDays(Number(e.target.value))}>
                            {[7, 30, 90].map((d) => (
                                <option key={d} value={d}>
                                    {t('measurement.filters.lastDays', { count: d })}
                                </option>
                            ))}
                        </Select>
                    }
                />
                {data.by_platform.length > 0 ? (
                    <ul className={CARD_ROWS}>
                        {data.by_platform.map((row) => (
                            <li key={`${row.platform}-${row.currency}`} className={CARD_ROW}>
                                <PlatformMark platform={row.platform} />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-body igr:font-medium">
                                        <PlatformName platform={row.platform} />
                                    </p>
                                    <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{clicks(row.clicks)}</p>
                                </div>
                                <p className="igr:text-section igr:font-semibold igr:tabular-nums">{formatMoney(row.spend, row.currency, workspace.locale)}</p>
                            </li>
                        ))}
                    </ul>
                ) : data.notes.length > 0 ? null : (
                    // Con un aviso arriba (falta la cuenta, el token venció…) ya está dicho por qué no hay gasto.
                    <EmptyState bordered={false} className="igr:border-t" icon={Wallet} title={t('measurement.spend.emptyTitle')} description={t('measurement.spend.emptyHelp')} />
                )}
            </Card>
            {data.by_campaign.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <CardHeading title={t('measurement.spend.campaigns')} />
                    <div className="igr:border-t">
                        <Table aria-label={t('measurement.spend.campaigns')}>
                            <THead>
                                <TR>
                                    <TH>{t('measurement.spend.campaign')}</TH>
                                    <TH className="igr:max-sm:hidden">{t('measurement.spend.platform')}</TH>
                                    <TH className="igr:text-right igr:max-sm:hidden">{t('measurement.spend.impressions')}</TH>
                                    <TH className="igr:text-right igr:max-sm:hidden">{t('measurement.spend.clicksHeader')}</TH>
                                    <TH className="igr:text-right">{t('measurement.spend.spend')}</TH>
                                </TR>
                            </THead>
                            <TBody>
                                {data.by_campaign.slice(0, shown).map((row) => (
                                    <TR key={`${row.platform}-${row.campaign_id ?? ''}-${row.currency}`}>
                                        <TD className="igr:break-words">
                                            {row.campaign_name ?? row.campaign_id}
                                            {/* En el celular solo caben el nombre y el gasto: lo demás va debajo. */}
                                            <span className="igr:block igr:text-support igr:text-muted-foreground igr:sm:hidden">
                                                <PlatformName platform={row.platform} /> · {clicks(row.clicks)}
                                            </span>
                                        </TD>
                                        <TD className="igr:max-sm:hidden">
                                            <PlatformName platform={row.platform} />
                                        </TD>
                                        <TD className="igr:text-right igr:tabular-nums igr:max-sm:hidden">{formatNumber(row.impressions ?? 0, workspace.locale)}</TD>
                                        <TD className="igr:text-right igr:tabular-nums igr:max-sm:hidden">{formatNumber(row.clicks ?? 0, workspace.locale)}</TD>
                                        <TD className="igr:text-right igr:whitespace-nowrap igr:tabular-nums">{formatMoney(row.spend, row.currency, workspace.locale)}</TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                    </div>
                    {left > 0 ? (
                        <div className="igr:border-t igr:p-2 igr:text-center">
                            <Button variant="ghost" size="sm" onClick={() => setShown(shown + PAGE)}>
                                {t('measurement.spend.more', { count: left })}
                            </Button>
                        </div>
                    ) : null}
                </Card>
            ) : null}
        </div>
    );
}
