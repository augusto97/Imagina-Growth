import { Receipt } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { ChangeArrow } from '@/features/home/HomeStrategies';
import { strategyStyle } from './presentation';
import { ResultLine } from './StrategyCard';
import type { StrategyKey, StrategySummary } from './types';

/*
 * «Tus estrategias» arriba del catálogo (0.34.0, revisión de módulos A7): las prendidas con el dinero que trajo cada una
 * este mes (MoneyGenerated, la misma cifra del Inicio), la flecha del cambio frente al mismo tramo del mes anterior y
 * «Ver los pedidos», que abre la hoja con las ventas que forman la cifra (`home/detail?metric=strategy_sales`).
 */
export function YourStrategies({
    strategies,
    currency,
    services = false,
    open,
    onOrders,
}: {
    strategies: StrategySummary[];
    currency: string;
    /** Un negocio solo de servicios vende con leads ganados: «Ver las ventas» en lugar de «Ver los pedidos». */
    services?: boolean;
    open: (key: StrategyKey) => string;
    onOrders: (strategy: StrategySummary) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (strategies.length === 0) {
        return null;
    }
    return (
        <section className="igr:mt-6" aria-labelledby="str-yours">
            <Card className="igr:p-4 igr:sm:p-5">
            <div className="igr:mb-3">
                <h2 id="str-yours" className="igr:text-section igr:font-semibold igr:text-foreground">
                    {t('strategies.yours.title')}
                </h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('strategies.yours.hint')}</p>
            </div>
            <ul className="igr:divide-y igr:divide-border/70 igr:rounded-xl igr:bg-muted/45">
                {strategies.map((s) => {
                    const style = strategyStyle(s);
                    const revenue = Number(s.result?.revenue ?? 0);
                    const orders = s.result?.orders ?? 0;
                    return (
                        <li key={s.key} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:px-3.5 igr:py-3">
                            <Link
                                to={open(s.key)}
                                className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-3 igr:rounded-md igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                            >
                                <IconTile icon={style.icon} tone={style.tone} size="sm" />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:truncate igr:text-support igr:font-medium igr:text-foreground">{s.name}</span>
                                    <span className="igr:line-clamp-2 igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                        {s.status === 'attention' && s.problems[0] ? s.problems[0].message : <ResultLine strategy={s} currency={currency} />}
                                    </span>
                                </span>
                            </Link>
                            <span className="igr:flex igr:items-center igr:gap-2 igr:max-sm:w-full igr:max-sm:pl-11">
                                <span className="igr:text-support igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(revenue, currency, workspace.locale)}</span>
                                <ChangeArrow pct={s.change_pct} />
                                {orders > 0 ? (
                                    <Button variant="link" size="sm" className="igr:ml-auto igr:h-auto igr:px-0 igr:sm:ml-2" onClick={() => onOrders(s)}>
                                        <Receipt aria-hidden />
                                        {t(services ? 'strategies.yours.sales' : 'strategies.yours.orders', { count: orders })}
                                    </Button>
                                ) : null}
                            </span>
                        </li>
                    );
                })}
            </ul>
            </Card>
        </section>
    );
}
