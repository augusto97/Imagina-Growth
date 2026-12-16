import { BrainCircuit, Clock, UserRound } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { BarList } from '@/features/analytics/components/charts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { daysSince, type PredictionsOverview, readinessText } from './api';

/*
 * Las piezas nuevas de Predicciones (0.61.0): la vista previa marcada «Ejemplo» cuando todavía no hay nada calculado
 * (en lugar de ceros y gráficas vacías), la lista de clientes valiosos en riesgo de irse (los de más valor primero,
 * con su perfil a un clic) y cuándo vuelven a comprar en barras.
 */

/** Antes de la primera corrida: qué falta, el botón para calcular y cómo se verá. */
export function NothingYet({ data, onRun, running, canRun }: { data: PredictionsOverview; onRun: () => void; running: boolean; canRun: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const churn = data.models.find((m) => m.key === 'churn');
    const ready = readinessText(churn?.ready);
    const readyValues = ready
        ? Object.fromEntries(
              Object.entries(ready.values).map(([k, v]) => [k, typeof v === 'number' ? formatNumber(v, workspace.locale) : k === 'date' ? formatDateTime(v, workspace.locale, workspace.timezone) : v]),
          )
        : {};
    const customers = data.coverage.customers;
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                <div className="igr:flex igr:flex-col igr:p-5 igr:sm:p-7">
                    <IconTile icon={BrainCircuit} tone="brand" />
                    <h2 className="igr:mt-4 igr:text-section igr:font-semibold igr:sm:text-[20px] igr:sm:leading-7">{t('predictions.nothingYet.title')}</h2>
                    <p className="igr:mt-2 igr:text-body igr:text-muted-foreground">
                        {customers > 0 ? t('predictions.nothingYet.body', { count: customers, formatted: formatNumber(customers, workspace.locale) }) : t('predictions.nothingYet.bodyNoCustomers')}
                    </p>
                    {ready ? (
                        <p className="igr:mt-3 igr:flex igr:items-start igr:gap-1.5 igr:text-support">
                            <Clock aria-hidden className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" />
                            <span>{t(ready.key, readyValues)}</span>
                        </p>
                    ) : null}
                    <ul className="igr:mt-5 igr:space-y-2 igr:text-support">
                        {(['who', 'risk', 'value'] as const).map((k) => (
                            <li key={k} className="igr:flex igr:gap-2">
                                <span aria-hidden className="igr:mt-1.5 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" />
                                {t(`predictions.nothingYet.${k}`)}
                            </li>
                        ))}
                    </ul>
                    {canRun && customers > 0 ? (
                        <div className="igr:mt-6 igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                            <Button loading={running} onClick={onRun}>
                                <BrainCircuit aria-hidden />
                                {t('predictions.nothingYet.run')}
                            </Button>
                            <span className="igr:text-caption igr:text-muted-foreground">{t('predictions.nothingYet.runHelp')}</span>
                        </div>
                    ) : null}
                </div>
                <ExamplePreview />
            </div>
        </Card>
    );
}

/** Cómo se verá la pantalla con datos (cifras inventadas y marcadas «Ejemplo»). */
function ExamplePreview() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: number) => formatMoney(v, workspace.currency, workspace.locale);
    const tiles: [string, string][] = [
        [t('predictions.coverage.clvTotal'), money(48_500_000)],
        [t('predictions.coverage.atRisk'), formatNumber(36, workspace.locale)],
        [t('predictions.coverage.soon'), formatNumber(112, workspace.locale)],
    ];
    const rows = [
        { name: 'María G.', revenue: 2_450_000, days: 96, alive: 0.18 },
        { name: 'Andrés P.', revenue: 1_980_000, days: 120, alive: 0.12 },
        { name: 'Laura M.', revenue: 1_310_000, days: 88, alive: 0.24 },
    ];
    return (
        <div className="igr:relative igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-7 igr:lg:border-t-0 igr:lg:border-l" aria-label={t('predictions.nothingYet.exampleLabel')} role="group">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('predictions.nothingYet.exampleTitle')}</p>
                <span className="igr:rounded-full igr:bg-card igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:ring-1 igr:ring-border">{t('predictions.nothingYet.example')}</span>
            </div>
            <dl className="igr:mt-3 igr:grid igr:grid-cols-3 igr:gap-2">
                {tiles.map(([label, value]) => (
                    <div key={label} className="igr:rounded-lg igr:border igr:bg-card igr:px-3 igr:py-2.5">
                        <dt className="igr:text-caption igr:leading-4 igr:text-muted-foreground">{label}</dt>
                        <dd className="igr:mt-1 igr:text-[17px] igr:font-semibold igr:tabular-nums">{value}</dd>
                    </div>
                ))}
            </dl>
            <div className="igr:mt-3 igr:rounded-lg igr:border igr:bg-card igr:p-3">
                <p className="igr:text-[13px] igr:font-medium">{t('predictions.atRisk.title')}</p>
                <ul className="igr:mt-2 igr:divide-y">
                    {rows.map((r) => (
                        <li key={r.name} className="igr:flex igr:items-center igr:gap-3 igr:py-2">
                            <span className="igr:inline-flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-[11px] igr:font-semibold igr:text-muted-foreground">
                                {r.name.slice(0, 1)}
                            </span>
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:truncate igr:text-[13px]">{r.name}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('predictions.atRisk.lastOrder', { count: r.days })}</span>
                            </span>
                            <AliveMeter value={r.alive} />
                            <span className="igr:w-24 igr:shrink-0 igr:text-right igr:text-[13px] igr:font-medium igr:tabular-nums">{money(r.revenue)}</span>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}

/** Qué tan probable es que siga comprando, en una barra corta con su porcentaje (texto, nunca solo color). */
function AliveMeter({ value }: { value: number | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (value === null) {
        return <span className="igr:hidden igr:w-28 igr:sm:block" />;
    }
    return (
        <span className="igr:hidden igr:w-28 igr:shrink-0 igr:sm:block" title={t('predictions.atRisk.aliveHelp')}>
            <span className="igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('predictions.atRisk.alive', { pct: formatPercent(value, workspace.locale, 0) })}</span>
            <span aria-hidden className="igr:mt-1 igr:block igr:h-1 igr:w-full igr:rounded-full igr:bg-muted">
                <span className="igr:block igr:h-1 igr:rounded-full igr:bg-warning" style={{ width: `${Math.max(3, value * 100)}%` }} />
            </span>
        </span>
    );
}

/** Los clientes valiosos con riesgo alto de irse, con su perfil a un clic, y lo que se hace con ellos. */
export function AtRiskCard({ data, actions }: { data: PredictionsOverview; actions: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const risk = data.at_risk;
    const money = (v: string | number) => formatMoney(v, workspace.currency, workspace.locale);
    return (
        <Card className="igr:flex igr:flex-col">
            <CardHeader className="igr:pb-2">
                <CardTitle className="igr:text-sm">{t('predictions.atRisk.title')}</CardTitle>
                <CardDescription className="igr:text-xs">
                    {risk && risk.count > 0
                        ? t('predictions.atRisk.summary', { count: risk.count, formatted: formatNumber(risk.count, workspace.locale), revenue: money(risk.revenue) })
                        : t('predictions.atRisk.none')}
                </CardDescription>
            </CardHeader>
            <CardContent className="igr:flex igr:flex-1 igr:flex-col">
                {risk && risk.top.length > 0 ? (
                    <ul className="igr:divide-y">
                        {risk.top.map((c) => {
                            const days = daysSince(c.last_order_at);
                            const label = c.name ?? t('predictions.atRisk.hidden');
                            return (
                                <li key={c.id}>
                                    <Link
                                        to={`/w/${workspace.id}/contactos/${c.id}`}
                                        className="igr:-mx-2 igr:flex igr:items-center igr:gap-3 igr:rounded-md igr:px-2 igr:py-2 igr:outline-none igr:hover:bg-muted/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                    >
                                        <span className="igr:inline-flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-[11px] igr:font-semibold igr:text-muted-foreground">
                                            {c.name ? c.name.slice(0, 1).toUpperCase() : <UserRound className="igr:size-3.5" aria-hidden />}
                                        </span>
                                        <span className="igr:min-w-0 igr:flex-1">
                                            <span className="igr:block igr:truncate igr:text-[13px] igr:font-medium">{label}</span>
                                            <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                                {[
                                                    t('predictions.atRisk.orders', { count: c.orders, formatted: formatNumber(c.orders, workspace.locale) }),
                                                    days !== null ? t('predictions.atRisk.lastOrder', { count: days }) : null,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </span>
                                        </span>
                                        <AliveMeter value={c.p_alive} />
                                        <span className="igr:w-24 igr:shrink-0 igr:text-right igr:text-[13px] igr:font-semibold igr:tabular-nums">{money(c.revenue)}</span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                ) : (
                    <p className="igr:py-6 igr:text-center igr:text-[13px] igr:text-muted-foreground">{t('predictions.atRisk.empty')}</p>
                )}
                <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:pt-3">{actions}</div>
            </CardContent>
        </Card>
    );
}

/** Cuándo vuelven a comprar, en barras (los que ya se pasaron, los próximos 7 días, de 8 a 30 y después). */
export function NextOrderCard({ data, action }: { data: PredictionsOverview; action?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const d = data.distributions.next_order;
    const rows = (['next_7', 'next_30', 'overdue', 'later'] as const).map((k) => ({ key: k, n: d[k] }));
    const soon = d.next_7 + d.next_30;
    return (
        <Card>
            <CardHeader className="igr:pb-2">
                <CardTitle className="igr:text-sm">{t('predictions.nextOrder.title')}</CardTitle>
                <CardDescription className="igr:text-xs">
                    {soon > 0 ? t('predictions.nextOrder.summary', { count: soon, formatted: formatNumber(soon, workspace.locale) }) : t('predictions.nextOrder.summaryNone')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <BarList rows={rows} label={(r) => t(`predictions.nextOrder.${r.key}`)} value={(r) => r.n} format={(v) => formatNumber(v, workspace.locale)} />
                {soon > 0 && action ? <div className="igr:mt-3">{action}</div> : null}
            </CardContent>
        </Card>
    );
}

/**
 * Un negocio sin tienda (0.61.0): las predicciones salen de las compras, así que aquí se explica y se lleva al puntaje
 * de cada contacto, con un ejemplo de cómo se ve la lista de a quién atender primero.
 */
export function ServicesPredictions() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = [
        { name: 'Carolina R.', why: t('predictions.services.sample.a'), score: 92 },
        { name: 'Jorge M.', why: t('predictions.services.sample.b'), score: 78 },
        { name: 'Paula S.', why: t('predictions.services.sample.c'), score: 64 },
    ];
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                <div className="igr:flex igr:flex-col igr:p-5 igr:sm:p-7">
                    <IconTile icon={UserRound} tone="violet" />
                    <h2 className="igr:mt-4 igr:text-section igr:font-semibold igr:sm:text-[20px] igr:sm:leading-7">{t('predictions.services.title')}</h2>
                    <p className="igr:mt-2 igr:text-body igr:text-muted-foreground">{t('predictions.services.description')}</p>
                    <div className="igr:mt-6">
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/leads`}>{t('predictions.services.action')}</Link>
                        </Button>
                    </div>
                </div>
                <div className="igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-7 igr:lg:border-t-0 igr:lg:border-l" role="group" aria-label={t('predictions.nothingYet.exampleLabel')}>
                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <p className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('predictions.services.exampleTitle')}</p>
                        <span className="igr:rounded-full igr:bg-card igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:ring-1 igr:ring-border">{t('predictions.nothingYet.example')}</span>
                    </div>
                    <ul className="igr:mt-3 igr:divide-y igr:rounded-lg igr:border igr:bg-card igr:px-3">
                        {rows.map((r) => (
                            <li key={r.name} className="igr:flex igr:items-center igr:gap-3 igr:py-2.5">
                                <span className="igr:inline-flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-[11px] igr:font-semibold igr:text-muted-foreground">
                                    {r.name.slice(0, 1)}
                                </span>
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:truncate igr:text-[13px] igr:font-medium">{r.name}</span>
                                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{r.why}</span>
                                </span>
                                <span className="igr:shrink-0 igr:rounded-full igr:bg-primary/10 igr:px-2 igr:py-0.5 igr:text-caption igr:font-semibold igr:text-brand-soft-foreground igr:tabular-nums">
                                    {t('predictions.services.score', { score: r.score })}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </Card>
    );
}
