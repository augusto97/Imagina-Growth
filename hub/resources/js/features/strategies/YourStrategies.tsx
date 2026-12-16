import { ChevronRight, Receipt } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { ChangeArrow } from '@/features/home/HomeStrategies';
import { revenueShare, statusBadge, strategyStyle } from './presentation';
import { ResultLine } from './StrategyCard';
import type { StrategyKey, StrategySummary } from './types';

/*
 * «Tus estrategias» arriba del catálogo (0.34.0, revisión de módulos A7): las prendidas con el dinero que trajo cada una
 * este mes (MoneyGenerated, la misma cifra del Inicio), la flecha del cambio frente al mismo tramo del mes anterior y
 * «Ver los pedidos», que abre la hoja con las ventas que forman la cifra (`home/detail?metric=strategy_sales`).
 *
 * 0.61.0: una tabla con columnas en el escritorio (la estrategia con su estado y lo que logró, el dinero con su barra
 * frente a la que más trajo, el cambio y la acción); en el celular cada fila baja a dos renglones.
 */
export function YourStrategies({
    strategies,
    currency,
    services = false,
    open,
    onOrders,
    className,
}: {
    strategies: StrategySummary[];
    currency: string;
    /** Un negocio solo de servicios vende con leads ganados: «Ver las ventas» en lugar de «Ver los pedidos». */
    services?: boolean;
    open: (key: StrategyKey) => string;
    onOrders: (strategy: StrategySummary) => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (strategies.length === 0) {
        return null;
    }
    return (
        <section className={cn('igr:min-w-0', className)} aria-labelledby="str-yours">
            <Card className="igr:h-full igr:overflow-hidden">
                <div className="igr:flex igr:items-end igr:justify-between igr:gap-3 igr:px-4 igr:pt-4 igr:pb-3 igr:sm:px-5">
                    <div className="igr:min-w-0">
                        <h2 id="str-yours" className="igr:text-body igr:font-semibold igr:text-foreground">
                            {t('strategies.yours.title')}
                        </h2>
                        <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('strategies.yours.hint')}</p>
                    </div>
                </div>
                <div
                    aria-hidden
                    className="igr:grid igr:grid-cols-[minmax(0,1fr)_12rem_4.5rem_8.5rem] igr:gap-4 igr:border-y igr:bg-muted/50 igr:px-5 igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:max-md:hidden"
                >
                    <span>{t('strategies.yours.colStrategy')}</span>
                    <span>{t('strategies.yours.colMonth')}</span>
                    <span>{t('strategies.yours.colChange')}</span>
                    <span />
                </div>
                <ul className="igr:divide-y igr:divide-border/70 igr:max-md:border-t">
                    {strategies.map((s) => {
                        const style = strategyStyle(s);
                        const revenue = Number(s.result?.revenue ?? 0);
                        const orders = s.result?.orders ?? 0;
                        return (
                            <li
                                key={s.key}
                                className="igr:group/row igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/40 igr:sm:px-5 igr:md:grid-cols-[minmax(0,1fr)_12rem_4.5rem_8.5rem]"
                            >
                                <Link
                                    to={open(s.key)}
                                    className="igr:flex igr:min-w-0 igr:items-center igr:gap-3 igr:rounded-md igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:max-md:col-span-2"
                                >
                                    <IconTile icon={style.icon} tone={style.tone} size="sm" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                                            <span className="igr:truncate igr:text-support igr:font-medium igr:text-foreground igr:group-hover/row:text-primary">{s.name}</span>
                                            {s.status !== 'active' ? (
                                                <Badge variant={statusBadge(s.status)} className="igr:shrink-0">
                                                    {t(`strategies.status.${s.status}`)}
                                                </Badge>
                                            ) : null}
                                        </span>
                                        <span className="igr:line-clamp-1 igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                            {s.status === 'attention' && s.problems[0] ? s.problems[0].message : <ResultLine strategy={s} currency={currency} />}
                                        </span>
                                    </span>
                                </Link>
                                <span className="igr:flex igr:min-w-0 igr:flex-col igr:gap-1.5 igr:max-md:pl-10">
                                    <span className="igr:text-support igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(revenue, currency, workspace.locale)}</span>
                                    <span aria-hidden className="igr:h-1 igr:w-full igr:max-w-48 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                                        <span className="igr:block igr:h-full igr:rounded-full igr:bg-primary/70" style={{ width: `${Math.round(revenueShare(revenue, strategies) * 100)}%` }} />
                                    </span>
                                </span>
                                <span className="igr:flex igr:items-center igr:max-md:justify-end">
                                    <ChangeArrow pct={s.change_pct} />
                                </span>
                                <span className="igr:flex igr:items-center igr:justify-end igr:gap-1 igr:max-md:col-span-2 igr:max-md:pl-10 igr:max-md:justify-start">
                                    {orders > 0 ? (
                                        <Button variant="link" size="sm" className="igr:h-auto igr:px-0" onClick={() => onOrders(s)}>
                                            <Receipt aria-hidden />
                                            {t(services ? 'strategies.yours.sales' : 'strategies.yours.orders', { count: orders })}
                                        </Button>
                                    ) : null}
                                    <ChevronRight aria-hidden className="igr:size-4 igr:text-muted-foreground/60 igr:max-md:hidden" />
                                </span>
                            </li>
                        );
                    })}
                </ul>
            </Card>
        </section>
    );
}
