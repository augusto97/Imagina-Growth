import { ArrowRight, Mail } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { resultsAudience } from '@/features/analytics/results';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';

/** Las 5 cifras del ejemplo: valor y variación frente a la semana anterior (marcadas «Ejemplo», nunca datos reales). */
const FIGURES: Record<'store' | 'services', { key: string; value: number; money: boolean; change: number }[]> = {
    store: [
        { key: 'sales', value: 12480000, money: true, change: 0.08 },
        { key: 'orders', value: 64, money: false, change: 0.05 },
        { key: 'generated', value: 1920000, money: true, change: 0.12 },
        { key: 'newCustomers', value: 21, money: false, change: -0.04 },
        { key: 'chats', value: 132, money: false, change: 0.1 },
    ],
    services: [
        { key: 'leads', value: 42, money: false, change: 0.09 },
        { key: 'appointments', value: 18, money: false, change: 0.06 },
        { key: 'won', value: 6, money: false, change: -0.14 },
        { key: 'wonValue', value: 9600000, money: true, change: 0.11 },
        { key: 'chats', value: 120, money: false, change: 0.04 },
    ],
};

/**
 * El semanal antes del primer informe (0.61.0): cómo llega el correo del lunes (5 cifras, qué pasó y 3 acciones),
 * marcado «Ejemplo», con el botón para escribir el de la última semana.
 */
export function WeeklyEmpty({ action, canGenerate }: { action: ReactNode; canGenerate: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const kind = resultsAudience(workspace).store ? 'store' : 'services';
    const currency = workspace.currency;
    const actions = Object.values(t(`intelligence.reports.example.${kind}.actions`, { returnObjects: true }) as Record<string, string>);

    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-3 igr:p-5 igr:sm:p-6">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-72 igr:gap-3">
                    <IconTile icon={Mail} tone="emerald" />
                    <div className="igr:min-w-0">
                        <h2 className="igr:text-section igr:font-semibold">{t('intelligence.reports.empty')}</h2>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t(canGenerate ? 'intelligence.reports.emptyHelpNow' : 'intelligence.reports.emptyHelpWait')}</p>
                    </div>
                </div>
                {action}
            </div>
            <div className="igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-6" role="group" aria-label={t('intelligence.reports.example.label')}>
                <div className="igr:mx-auto igr:max-w-3xl igr:rounded-xl igr:border igr:bg-card igr:shadow-sm">
                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-b igr:px-5 igr:py-3">
                        <div className="igr:min-w-0">
                            <p className="igr:truncate igr:text-[13px] igr:font-semibold">{t('intelligence.reports.example.subject', { name: workspace.name })}</p>
                            <p className="igr:text-xs igr:text-muted-foreground">{t('intelligence.reports.example.when')}</p>
                        </div>
                        <span className="igr:shrink-0 igr:rounded-full igr:bg-muted igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground">{t('intelligence.reports.example.badge')}</span>
                    </div>
                    <div className="igr:space-y-4 igr:p-5">
                        <div>
                            <p className="igr:text-[13px] igr:font-semibold">{t('intelligence.reports.example.whatTitle')}</p>
                            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t(`intelligence.reports.example.${kind}.what`)}</p>
                        </div>
                        {/* Las 5 cifras como llegan en el informe de verdad: cifra y cambio frente a la semana anterior. */}
                        <ul className="igr:list-disc igr:space-y-1 igr:pl-5 igr:text-[13px]">
                            {FIGURES[kind].map((f) => (
                                <li key={f.key}>
                                    <span className="igr:font-semibold">{t(`intelligence.reports.example.figures.${f.key}`)}</span>
                                    {': '}
                                    <span className="igr:tabular-nums">{f.money ? formatMoney(f.value, currency, workspace.locale) : formatNumber(f.value, workspace.locale)}</span>{' '}
                                    <span className="igr:text-muted-foreground">
                                        (
                                        <span className={f.change >= 0 ? 'igr:text-emerald-700 igr:dark:text-emerald-400' : 'igr:text-rose-700 igr:dark:text-rose-400'}>
                                            {f.change >= 0 ? '▲' : '▼'} {formatPercent(Math.abs(f.change), workspace.locale)}
                                        </span>{' '}
                                        {t('intelligence.reports.example.vsLastWeek')})
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <div>
                            <p className="igr:mb-1.5 igr:text-[13px] igr:font-semibold">{t('intelligence.reports.actions')}</p>
                            <ol className="igr:space-y-1.5">
                                {actions.map((a, i) => (
                                    <li key={a} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:rounded-md igr:border igr:px-3 igr:py-2 igr:text-[13px]">
                                        <span className="igr:min-w-0">
                                            {i + 1}. {a}
                                        </span>
                                        <span aria-hidden className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-xs igr:text-muted-foreground">
                                            {t('intelligence.reports.open')}
                                            <ArrowRight className="igr:size-3" />
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        </div>
                    </div>
                </div>
            </div>
        </Card>
    );
}
