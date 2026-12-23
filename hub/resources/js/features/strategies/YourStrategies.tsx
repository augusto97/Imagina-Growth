import { ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { TOUCH_BELOW } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney } from '@/lib/format';
import { ChangeArrow } from '@/features/home/HomeStrategies';
import { hasAchieved, revenueShare, statusBadge, strategyStyle } from './presentation';
import { ResultLine } from './StrategyCard';
import type { StrategyKey, StrategySummary } from './types';

/*
 * «Tus estrategias» arriba del catálogo (0.34.0, revisión de módulos A7): las prendidas con el dinero que trajo cada una
 * este mes (MoneyGenerated, la misma cifra del Inicio), la flecha del cambio frente al mismo tramo del mes anterior y
 * «Ver los pedidos», que abre la hoja con las ventas que forman la cifra (`home/detail?metric=strategy_sales`).
 *
 * 0.84.0 (rediseño v5 §2.4): cada dato, una vez. La cifra y su barra salen solo en la que trajo algo (la barra compara, así que
 * hace falta más de una); las demás dicen lo que lograron o desde cuándo están prendidas, sin una columna de «$0» ni la misma
 * frase en todas.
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
    const money = (s: StrategySummary) => Number(s.result?.revenue ?? 0);
    const sold = strategies.filter((s) => money(s) > 0).length;
    return (
        <section className={cn('igr:min-w-0', className)} aria-labelledby="str-yours">
            <Card className="igr:h-full igr:overflow-hidden">
                <CardHeading
                    id="str-yours"
                    className="igr:sm:pb-4"
                    title={t('strategies.yours.title')}
                    description={t(sold === 0 ? 'strategies.yours.hintEmpty' : 'strategies.yours.hint')}
                />
                <ul className={CARD_ROWS}>
                    {strategies.map((s) => {
                        const style = strategyStyle(s);
                        const revenue = money(s);
                        const orders = s.result?.orders ?? 0;
                        return (
                            <li key={s.key} className={cn('igr:group/row igr:relative igr:transition-colors igr:hover:bg-accent/60', CARD_ROW)}>
                                <IconTile icon={style.icon} tone={style.tone} size="sm" />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-0.5">
                                        {/* El enlace es el nombre, pero se toca en toda la fila. */}
                                        <Link
                                            to={open(s.key)}
                                            className="igr:text-support igr:font-medium igr:text-foreground igr:after:absolute igr:after:inset-0 igr:focus-visible:outline-none igr:focus-visible:after:ring-2 igr:focus-visible:after:ring-ring igr:focus-visible:after:ring-inset"
                                        >
                                            {s.name}
                                        </Link>
                                        {s.status === 'active' ? null : <Badge variant={statusBadge(s.status)}>{t(`strategies.status.${s.status}`)}</Badge>}
                                    </p>
                                    <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                        <SupportLine strategy={s} currency={currency} />
                                        {orders > 0 ? (
                                            <button
                                                type="button"
                                                onClick={() => onOrders(s)}
                                                className={cn(
                                                    'igr:relative igr:z-10 igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none',
                                                    TOUCH_BELOW,
                                                )}
                                            >
                                                {t(services ? 'strategies.yours.sales' : 'strategies.yours.orders', { count: orders })}
                                            </button>
                                        ) : null}
                                    </p>
                                </div>
                                {revenue > 0 ? (
                                    <div className="igr:shrink-0 igr:text-right igr:md:w-36">
                                        <p className="igr:text-support igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(revenue, currency, workspace.locale)}</p>
                                        {sold > 1 ? (
                                            <span aria-hidden className="igr:mt-1 igr:hidden igr:h-1 igr:overflow-hidden igr:rounded-full igr:bg-muted igr:md:flex">
                                                <span className="igr:h-full igr:rounded-full igr:bg-primary/70" style={{ width: `${Math.round(revenueShare(revenue, strategies) * 100)}%` }} />
                                            </span>
                                        ) : null}
                                    </div>
                                ) : null}
                                {sold > 0 ? (
                                    <span className="igr:flex igr:w-12 igr:shrink-0 igr:justify-end igr:max-sm:hidden">
                                        <ChangeArrow pct={s.change_pct} />
                                    </span>
                                ) : null}
                                <ChevronRight aria-hidden className="igr:size-4 igr:shrink-0 igr:text-muted-foreground/60 igr:transition-transform igr:group-hover/row:translate-x-0.5 igr:max-sm:hidden" />
                            </li>
                        );
                    })}
                </ul>
            </Card>
        </section>
    );
}

/** La línea de apoyo de cada fila: lo que pide atención, lo que logró (sin repetir el dinero) o desde cuándo está prendida. */
function SupportLine({ strategy, currency }: { strategy: StrategySummary; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const orders = (strategy.result?.orders ?? 0) > 0;
    let text = null;
    if (strategy.status === 'attention' && strategy.problems[0]) {
        text = strategy.problems[0].message;
    } else if (strategy.status === 'waiting') {
        text = t('strategies.waTemplates.waitingLine');
    } else if (Number(strategy.result?.revenue ?? 0) === 0 && hasAchieved(strategy)) {
        text = <ResultLine strategy={strategy} currency={currency} />;
    } else if (strategy.activated_at && strategy.status !== 'paused') {
        text = t('strategies.yours.since', { date: formatDate(strategy.activated_at, workspace.locale, workspace.timezone) });
    }
    if (text === null) return null;
    return (
        <>
            {text}
            {orders ? <span aria-hidden> · </span> : null}
        </>
    );
}
