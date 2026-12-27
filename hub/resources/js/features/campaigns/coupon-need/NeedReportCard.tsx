import { CircleCheck, CircleHelp, Hourglass, type LucideIcon, TrendingDown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import type { NeedHalf, NeedReport, NeedVerdict } from './need';

const VERDICT: Record<NeedVerdict, { Icon: LucideIcon; tone: string }> = {
    wait: { Icon: Hourglass, tone: 'igr:text-muted-foreground' },
    no_control: { Icon: CircleHelp, tone: 'igr:text-muted-foreground' },
    few: { Icon: CircleHelp, tone: 'igr:text-muted-foreground' },
    worse: { Icon: TrendingDown, tone: 'igr:text-warning-icon' },
    paid_off: { Icon: CircleCheck, tone: 'igr:text-success-icon' },
    same: { Icon: CircleHelp, tone: 'igr:text-muted-foreground' },
};

/**
 * ¿Convino dar el cupón solo a quien lo necesitaba? (0.94.0). Lo que compró cada grupo frente a su grupo de control, por persona, y una
 * conclusión solo si los casos alcanzan. Si a quienes iban sin cupón les fue peor de lo que se ahorró, se dice igual de claro.
 */
export function NeedReportCard({ need, currency }: { need: NeedReport; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const money = (v: number) => formatMoney(v, currency, locale);
    const bought = (half: NeedHalf) => t('couponNeed.report.boughtOf', { n: formatNumber(half.converted, locale), of: formatNumber(half.recipients, locale) });
    const { Icon, tone } = VERDICT[need.verdict];
    const compare = need.groups.some((g) => g.control !== null);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('couponNeed.report.title')} description={t(compare ? 'couponNeed.report.help' : 'couponNeed.report.helpAlone', { count: need.window_days })} />
            <div className="igr:flex igr:items-start igr:gap-2.5 igr:border-t igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
                <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', tone)} aria-hidden />
                <p className="igr:max-w-prose">
                    {t(`couponNeed.report.verdict.${need.verdict}`, { until: formatDate(need.until, locale, workspace.timezone), saved: money(need.saved), lost: need.lost === null ? '' : money(need.lost) })}
                </p>
            </div>
            <FigureStrip bleed label={t('couponNeed.report.title')}>
                <FigureItem label={t('couponNeed.report.saved')} value={money(need.saved)} hint={t('couponNeed.report.savedHint', { count: need.bought, n: formatNumber(need.bought, locale) })} help={t('couponNeed.report.savedHelp')} />
                <FigureItem label={t('couponNeed.report.given')} value={money(need.given)} help={t('couponNeed.report.givenHelp')} />
            </FigureStrip>
            <div className="igr:border-t igr:max-sm:hidden">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('couponNeed.report.group')}</TH>
                            <TH className="igr:text-right">{t('couponNeed.report.bought')}</TH>
                            <TH className="igr:text-right">{t('couponNeed.report.perPerson')}</TH>
                            {compare ? <TH className="igr:text-right">{t('couponNeed.report.controlBought')}</TH> : null}
                            {compare ? <TH className="igr:text-right">{t('couponNeed.report.controlPerPerson')}</TH> : null}
                        </TR>
                    </THead>
                    <TBody>
                        {need.groups.map((g) => (
                            <TR key={g.key}>
                                <TD className="igr:font-medium">{t(`couponNeed.version.${g.key}`)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">
                                    {formatPercent(g.treatment.rate, locale, 1)}
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{bought(g.treatment)}</span>
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">{money(g.treatment.revenue_per_recipient)}</TD>
                                {compare ? (
                                    <TD className="igr:text-right igr:tabular-nums">
                                        {g.control ? formatPercent(g.control.rate, locale, 1) : '—'}
                                        {g.control ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{bought(g.control)}</span> : null}
                                    </TD>
                                ) : null}
                                {compare ? <TD className="igr:text-right igr:tabular-nums">{g.control ? money(g.control.revenue_per_recipient) : '—'}</TD> : null}
                            </TR>
                        ))}
                    </TBody>
                </Table>
            </div>
            <ul className={cn(CARD_ROWS, 'igr:sm:hidden')}>
                {need.groups.map((g) => (
                    <li key={g.key} className={cn(CARD_ROW, 'igr:items-start igr:justify-between igr:text-support')}>
                        <span className="igr:min-w-0 igr:space-y-0.5">
                            <span className="igr:block igr:font-medium">{t(`couponNeed.version.${g.key}`)}</span>
                            <span className="igr:block igr:text-muted-foreground igr:tabular-nums">{t('couponNeed.report.line', { pct: formatPercent(g.treatment.rate, locale, 1), of: bought(g.treatment) })}</span>
                            {g.control ? <span className="igr:block igr:text-muted-foreground igr:tabular-nums">{t('couponNeed.report.controlLine', { pct: formatPercent(g.control.rate, locale, 1), of: bought(g.control) })}</span> : null}
                        </span>
                        <span className="igr:shrink-0 igr:text-right igr:tabular-nums">
                            <span className="igr:block igr:font-medium">{money(g.treatment.revenue_per_recipient)}</span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('couponNeed.report.each')}</span>
                        </span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}
