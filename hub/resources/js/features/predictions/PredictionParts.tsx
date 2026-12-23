import { BrainCircuit, Clock, UserRound, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { type IconTone, IconTile } from '@/components/ui/icon-tile';
import { BarList } from '@/features/analytics/components/charts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import type { ActionItem } from './actions';
import { ActionRows } from './ActionRows';
import { daysSince, type ModelKey, type PredictionsOverview, readinessText } from './api';
import { HowReliable } from './HowReliable';
import { localValues } from './summary';

/*
 * Las piezas de Predicciones (0.84.0): arriba las cifras que sí existen, dos tarjetas con la gente y lo que se hace con ella
 * al pie, y la vista previa marcada «Ejemplo» cuando todavía no hay nada calculado (0.61.0).
 */

const model = (data: PredictionsOverview, key: ModelKey) => data.models.find((m) => m.key === key);

/** Las cifras que encabezan la pantalla: solo las que ya se calcularon, nunca un cero ni un guion en su lugar. */
export function PredictionFigures({ data }: { data: PredictionsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const number = (v: number) => formatNumber(v, workspace.locale);
    const money = (v: string | number) => formatMoney(v, workspace.currency, workspace.locale);
    const { overdue, next_7, next_30 } = data.distributions.next_order;
    const figure = (key: 'atRisk' | 'overdue' | 'soon' | 'clv', value: string, hint?: string) => (
        <FigureItem key={key} size="lg" label={t(`predictions.figures.${key}`)} help={t(`predictions.figures.${key}Help`)} value={value} hint={hint ?? t(`predictions.figures.${key}Hint`)} />
    );
    return (
        <Card className="igr:overflow-hidden">
            <FigureStrip bleed label={t('predictions.figures.label')} className="igr:border-t-0">
                {data.coverage.with_churn > 0
                    ? figure('atRisk', number(data.at_risk?.count ?? data.distributions.churn.high ?? 0), data.at_risk ? t('predictions.figures.atRiskMoney', { revenue: money(data.at_risk.revenue) }) : undefined)
                    : null}
                {data.coverage.with_next_order > 0 ? [figure('overdue', number(overdue)), figure('soon', number(next_7 + next_30))] : null}
                {model(data, 'clv')?.status === 'completed' ? figure('clv', money(data.distributions.clv_total)) : null}
            </FigureStrip>
        </Card>
    );
}

/** A quién escribirle primero: de los que están por irse, los que más han comprado, con su perfil a un clic. */
export function AtRiskCard({ data, actions }: { data: PredictionsOverview; actions: ActionItem[] }) {
    const { t } = useTranslation();
    const top = data.at_risk?.top ?? [];
    const withAlive = top.some((c) => c.p_alive !== null);
    return (
        <Card className="igr:flex igr:flex-col igr:overflow-hidden">
            <CardHeading title={t('predictions.atRisk.title')} description={t(`predictions.atRisk.${top.length > 0 ? 'help' : 'none'}`)} />
            {top.length > 0 ? (
                <ul className={CARD_ROWS}>
                    {top.map((c) => (
                        <CustomerRow key={c.id} id={c.id} name={c.name} orders={c.orders} days={daysSince(c.last_order_at)} alive={withAlive ? c.p_alive : undefined} revenue={c.revenue} />
                    ))}
                </ul>
            ) : null}
            <CardEnd run={model(data, 'churn')} actions={actions} />
        </Card>
    );
}

/** Una persona de la lista. Sin `id` es del ejemplo: se ve igual y no lleva a ninguna parte. */
function CustomerRow({ id, name, orders, days, alive, revenue }: { id?: string; name: string | null; orders?: number; days: number | null; alive?: number | null; revenue: string | number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const detail = [
        orders !== undefined ? t('predictions.atRisk.orders', { count: orders, formatted: formatNumber(orders, workspace.locale) }) : null,
        days !== null ? t('predictions.atRisk.lastOrder', { count: days }) : null,
    ];
    const row = (
        <>
            <Avatar name={name} seed={id ?? name ?? undefined} size="sm" />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{name ?? t('predictions.atRisk.hidden')}</span>
                <span className="igr:block igr:text-caption igr:text-balance igr:text-muted-foreground">{detail.filter(Boolean).join(' · ')}</span>
            </span>
            {alive === undefined ? null : <AliveMeter value={alive} />}
            <span className="igr:shrink-0 igr:text-right igr:text-support igr:font-semibold igr:tabular-nums igr:sm:min-w-24">{formatMoney(revenue, workspace.currency, workspace.locale)}</span>
        </>
    );
    return (
        <li className={id === undefined ? CARD_ROW : undefined}>
            {id === undefined ? (
                row
            ) : (
                <Link to={`/w/${workspace.id}/contactos/${id}`} className={cn(CARD_ROW, CARD_ROW_LINK)}>
                    {row}
                </Link>
            )}
        </li>
    );
}

/** Qué tan probable es que siga comprando, en una barra corta con su porcentaje (texto, nunca solo color). */
function AliveMeter({ value }: { value: number | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (value === null) return <span className="igr:hidden igr:w-28 igr:sm:block" />;
    return (
        <span className="igr:hidden igr:w-28 igr:shrink-0 igr:sm:block" title={t('predictions.atRisk.aliveHelp')}>
            <span className="igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('predictions.atRisk.alive', { pct: formatPercent(value, workspace.locale, 0) })}</span>
            <span aria-hidden className="igr:mt-1 igr:block igr:h-1 igr:w-full igr:rounded-full igr:bg-muted">
                <span className="igr:block igr:h-1 igr:rounded-full igr:bg-muted-foreground/70" style={{ width: `${Math.max(3, value * 100)}%` }} />
            </span>
        </span>
    );
}

const AHEAD = ['next_7', 'next_30', 'later'] as const;

/** Cuándo vuelven a comprar, en barras. Los que ya se pasaron de su fecha van arriba, en las cifras. */
export function NextOrderCard({ data, actions }: { data: PredictionsOverview; actions: ActionItem[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = AHEAD.map((key) => ({ key, n: data.distributions.next_order[key] }));
    const some = rows.some((r) => r.n > 0);
    return (
        <Card className="igr:flex igr:flex-col igr:overflow-hidden">
            <CardHeading title={t('predictions.nextOrder.title')} description={t(`predictions.nextOrder.${some ? 'help' : 'none'}`)} />
            {some ? (
                // 4 px menos a los lados: las barras traen los suyos para la zona que se toca.
                <div className="igr:px-3 igr:pb-3 igr:sm:px-4 igr:sm:pb-4">
                    <BarList rows={rows} label={(r) => t(`predictions.nextOrder.${r.key}`)} value={(r) => r.n} format={(v) => formatNumber(v, workspace.locale)} />
                </div>
            ) : null}
            <CardEnd run={model(data, 'edno')} actions={actions} />
        </Card>
    );
}

/** El pie de las dos tarjetas: qué tan confiable es lo de arriba y qué hacer con esa gente. */
function CardEnd({ run, actions }: { run: PredictionsOverview['models'][number] | undefined; actions: ActionItem[] }) {
    return (
        <div className="igr:mt-auto">
            <HowReliable run={run} className="igr:border-t igr:px-4 igr:py-3 igr:sm:px-5" />
            <ActionRows items={actions} className="igr:bg-muted/40" />
        </div>
    );
}

/** El bloque de presentación: a la izquierda de qué se trata, a la derecha cómo se ve, marcado «Ejemplo». */
function Intro({ icon, tone, title, children, exampleTitle, example }: { icon: LucideIcon; tone: IconTone; title: string; children: ReactNode; exampleTitle: string; example: ReactNode }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                <div className="igr:flex igr:flex-col igr:p-5 igr:sm:p-7">
                    <IconTile icon={icon} tone={tone} />
                    <h2 className="igr:mt-4 igr:text-section igr:font-semibold igr:sm:text-xl">{title}</h2>
                    {children}
                </div>
                <div className="igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-7 igr:lg:border-t-0 igr:lg:border-l" role="group" aria-label={t('predictions.nothingYet.exampleLabel')}>
                    <p className="igr:text-support igr:text-muted-foreground">
                        <span className="igr:font-medium igr:text-foreground">{t('predictions.nothingYet.example')}</span> · {exampleTitle}
                    </p>
                    <div className="igr:mt-3 igr:overflow-hidden igr:rounded-lg igr:border igr:bg-card igr:shadow-xs">{example}</div>
                </div>
            </div>
        </Card>
    );
}

/** Antes de la primera corrida: qué falta, el botón para calcular y cómo se verá. */
export function NothingYet({ data, onRun, running, canRun }: { data: PredictionsOverview; onRun: () => void; running: boolean; canRun: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ready = readinessText(model(data, 'churn')?.ready);
    const customers = data.coverage.customers;
    return (
        <Intro icon={BrainCircuit} tone="brand" title={t('predictions.nothingYet.title')} exampleTitle={t('predictions.nothingYet.exampleTitle')} example={<ExamplePreview />}>
            <p className="igr:mt-2 igr:text-body igr:text-muted-foreground">
                {customers > 0 ? t('predictions.nothingYet.body', { count: customers, formatted: formatNumber(customers, workspace.locale) }) : t('predictions.nothingYet.bodyNoCustomers')}
            </p>
            {ready ? (
                <p className="igr:mt-3 igr:flex igr:gap-2 igr:text-support">
                    <Clock aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                    <span>{t(ready.key, localValues(ready.values, workspace))}</span>
                </p>
            ) : null}
            <ul className="igr:mt-5 igr:space-y-2 igr:text-support">
                {(['who', 'risk', 'value'] as const).map((k) => (
                    <li key={k} className="igr:flex igr:gap-2">
                        <span aria-hidden className="igr:mt-[7px] igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" />
                        {t(`predictions.nothingYet.${k}`)}
                    </li>
                ))}
            </ul>
            {canRun && customers > 0 ? (
                <div className="igr:mt-6 igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                    <Button loading={running} onClick={onRun}>
                        {t('predictions.nothingYet.run')}
                    </Button>
                    <span className="igr:text-caption igr:text-muted-foreground">{t('predictions.nothingYet.runHelp')}</span>
                </div>
            ) : null}
        </Intro>
    );
}

/** Cómo se verá la pantalla con datos (cifras inventadas y marcadas «Ejemplo»). */
function ExamplePreview() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const number = (v: number) => formatNumber(v, workspace.locale);
    return (
        <>
            <FigureStrip bleed className="igr:border-t-0">
                <FigureItem label={t('predictions.figures.atRisk')} value={number(36)} />
                <FigureItem label={t('predictions.figures.overdue')} value={number(58)} />
                <FigureItem label={t('predictions.figures.soon')} value={number(112)} />
            </FigureStrip>
            <ul className={CARD_ROWS}>
                <CustomerRow name="María G." days={96} alive={0.18} revenue={2_450_000} />
                <CustomerRow name="Andrés P." days={120} alive={0.12} revenue={1_980_000} />
                <CustomerRow name="Laura M." days={88} alive={0.24} revenue={1_310_000} />
            </ul>
        </>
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
        <Intro
            icon={UserRound}
            tone="violet"
            title={t('predictions.services.title')}
            exampleTitle={t('predictions.services.exampleTitle')}
            example={
                <ul className={cn(CARD_ROWS, 'igr:border-t-0')}>
                    {rows.map((r) => (
                        <li key={r.name} className={CARD_ROW}>
                            <Avatar name={r.name} seed={r.name} size="sm" />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{r.name}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{r.why}</span>
                            </span>
                            <span className="igr:shrink-0 igr:text-support igr:font-semibold igr:tabular-nums">{t('predictions.services.score', { score: r.score })}</span>
                        </li>
                    ))}
                </ul>
            }
        >
            <p className="igr:mt-2 igr:text-body igr:text-muted-foreground">{t('predictions.services.description')}</p>
            <div className="igr:mt-6">
                <Button asChild>
                    <Link to={`/w/${workspace.id}/leads`}>{t('predictions.services.action')}</Link>
                </Button>
            </div>
        </Intro>
    );
}
