import { ChevronRight, Sparkles } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { CARD_ROW, CARD_ROW_LINK, CARD_ROWS } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { SideFacts } from '@/components/ui/side-section';
import { BarList } from '@/features/analytics/components/charts-lite';
import { useFormatters } from '@/features/analytics/format';
import { SeverityBadge } from '@/features/insights/severity';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { Change, Markdown } from './components';
import { ReportSheet } from './ReportFrame';
import type { MonthlyFacts } from './reportsApi';

/**
 * El informe del mes como lo va a leer el dueño (v5): el dinero que generó la plataforma manda, a su lado de dónde salió, debajo las
 * cifras del mes en una franja y qué hacer. El resumen solo va si lo escribió la IA: el de siempre repite estas mismas cifras.
 */
export function MonthlyDocument({ facts, summary, source, status, actions }: { facts: MonthlyFacts; summary: string | null; source: 'ai' | 'fallback' | null; status: ReactNode; actions: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    const can = useCan('viewDashboards');
    const money = facts.dinero_generado;
    // Un mes sin terminar se compara con los mismos días del mes anterior (0.76.0), y lo dice.
    const versus = t(facts.periodo.datos_hasta ? 'intelligence.hub.vsSameDays' : 'intelligence.hub.vsPrevious');
    const modules = [...money.por_modulo].sort((a, b) => b.ventas - a.ventas);
    return (
        <ReportSheet id="monthly-report" title={t('intelligence.hub.docTitle', { month: facts.mes })} status={status} actions={actions}>
            <div className={cn('igr:grid igr:gap-x-12 igr:gap-y-6 igr:border-t igr:p-4 igr:sm:p-5', modules.length > 1 && 'igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]')}>
                <div className="igr:min-w-0">
                    <h3 className="igr:text-support igr:font-medium igr:text-muted-foreground">{t('intelligence.hub.generatedLabel')}</h3>
                    <p className="igr:mt-1 igr:text-hero igr:font-semibold igr:break-words igr:tabular-nums">{fmt.money(money.total)}</p>
                    <p className="igr:mt-1 igr:text-support igr:text-muted-foreground igr:empty:hidden">
                        <Change value={money.total} previous={money.cambio_vs_anterior_pct === null ? null : money.mes_anterior} unit="money" fmt={fmt} versus={versus} />
                    </p>
                    {money.total > 0 ? (
                        <p className="igr:mt-3 igr:max-w-prose igr:text-body">
                            {t(`intelligence.hub.${facts.modo === 'tienda' ? 'generatedStore' : 'generatedServices'}`, {
                                count: money.pedidos,
                                formatted: fmt.number(money.pedidos),
                                share: fmt.percent(money.participacion_pct / 100, 1),
                            })}
                        </p>
                    ) : (
                        <p className="igr:mt-3 igr:max-w-prose igr:text-body igr:text-muted-foreground">
                            {t('intelligence.hub.noModules')}{' '}
                            <Link to={`/w/${workspace.id}/estrategias`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                {t('intelligence.hub.toStrategies')}
                            </Link>
                        </p>
                    )}
                    {modules.length === 1 ? <p className="igr:mt-1 igr:text-body">{t('intelligence.hub.onlyModule', { module: modules[0]?.modulo })}</p> : null}
                    <Proof facts={facts} />
                </div>
                {modules.length > 1 ? (
                    <div className="igr:min-w-0">
                        <h3 className="igr:mb-3 igr:text-support igr:font-semibold">{t('intelligence.hub.byModule')}</h3>
                        <BarList rows={modules} label={(m) => m.modulo} value={(m) => m.ventas} format={fmt.money} />
                    </div>
                ) : null}
            </div>
            {summary && source === 'ai' ? (
                <section aria-labelledby="monthly-summary" className="igr:border-t igr:p-4 igr:sm:p-5">
                    <h3 id="monthly-summary" className="igr:mb-2 igr:text-support igr:font-semibold">
                        {t('intelligence.hub.summary')}
                    </h3>
                    {/* El correo lleva el texto sin formato, con «•»: aquí es una lista de verdad. */}
                    <Markdown body={summary.replace(/^•\s*/gm, '- ')} />
                    <AiNote />
                </section>
            ) : null}
            <section aria-labelledby="monthly-figures" className="igr:border-t">
                <h3 id="monthly-figures" className="igr:px-4 igr:pt-4 igr:pb-3 igr:text-support igr:font-semibold igr:sm:px-5">
                    <span>{t('intelligence.hub.kpis')}</span> <span className="igr:font-normal igr:text-muted-foreground">{versus}</span>
                </h3>
                <FigureStrip bleed>
                    {facts.kpis.map((k) => (
                        <FigureItem
                            key={k.clave}
                            label={k.nombre}
                            value={k.unidad === 'money' ? fmt.money(k.valor) : fmt.number(k.valor)}
                            hint={<Change value={k.valor} previous={k.anterior} unit={k.unidad === 'money' ? 'money' : 'count'} fmt={fmt} versus={null} />}
                        />
                    ))}
                </FigureStrip>
            </section>
            {facts.hallazgos.length > 0 && can ? (
                <section aria-labelledby="monthly-todo" className="igr:border-t">
                    <h3 id="monthly-todo" className="igr:px-4 igr:pt-4 igr:pb-3 igr:text-support igr:font-semibold igr:sm:px-5">
                        {t('intelligence.hub.todo')}
                    </h3>
                    <ul className={CARD_ROWS}>
                        {facts.hallazgos.map((h) => (
                            <li key={h.titulo}>
                                <Link to={`/w/${workspace.id}/hallazgos`} className={cn(CARD_ROW, CARD_ROW_LINK)}>
                                    <span className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-wrap igr:items-baseline igr:gap-x-3 igr:gap-y-0.5 igr:text-body">
                                        <span className="igr:min-w-0 igr:flex-[1_1_16rem]">
                                            {h.titulo}
                                            {/* Solo lo urgente lleva insignia: si todas la llevan, no dice nada. */}
                                            {h.severidad === 'critical' ? <SeverityBadge severity="critical" className="igr:ml-2" /> : null}
                                        </span>
                                        {h.impacto ? (
                                            <span className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{t('intelligence.hub.atStake', { amount: fmt.estimate(h.impacto) })}</span>
                                        ) : null}
                                    </span>
                                    <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
        </ReportSheet>
    );
}

/** Quién lo logró y frente a qué: lo vendido por los chats (solo las partes que hay) y las veces que devolvió lo que cuesta el plan. */
function Proof({ facts }: { facts: MonthlyFacts }) {
    const { t } = useTranslation();
    const fmt = useFormatters();
    const chats = facts.conversaciones?.mes;
    const plan = facts.retorno;
    const parts = chats
        ? ([['ai', chats.vendido_por_la_ia], ['team', chats.vendido_por_el_equipo], ['leads', chats.negocios_cerrados_por_chat]] as const).filter(([, value]) => value > 0)
        : [];
    const items: { label: ReactNode; value: ReactNode }[] = [];
    if (chats && chats.vendido > 0) {
        const detail = parts.length === 1 ? parts.map(([key]) => t(`intelligence.hub.chats.only.${key}`)) : parts.map(([key, value]) => t(`intelligence.hub.chats.${key}`, { amount: fmt.money(value) }));
        items.push({ label: <TwoLines title={t('intelligence.hub.chats.label')} detail={detail.join(' · ')} />, value: fmt.money(chats.vendido) });
    }
    if (plan?.veces && plan.precio_plan) {
        items.push({
            label: <TwoLines title={t('intelligence.hub.plan.label')} detail={t('intelligence.hub.plan.price', { amount: fmt.money(plan.precio_plan) })} />,
            value: t('intelligence.hub.plan.times', { times: fmt.decimal(plan.veces, plan.veces < 10 ? 1 : 0) }),
        });
    }
    return <SideFacts items={items} className="igr:mt-4 igr:max-w-md igr:space-y-2.5 igr:text-support" />;
}

function TwoLines({ title, detail }: { title: string; detail: string }) {
    return (
        <>
            {title}
            <span className="igr:block igr:text-caption">{detail}</span>
        </>
    );
}

/** «Escrito con IA», en su violeta, y que cada cifra se revisó. */
export function AiNote({ checked }: { checked?: number | undefined }) {
    const { t } = useTranslation();
    return (
        <p className="igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-caption igr:text-muted-foreground">
            <Sparkles className="igr:size-3.5 igr:text-ai-icon" aria-hidden />
            {t('intelligence.source.ai')} · {checked ? t('intelligence.reports.checked', { count: checked }) : t('intelligence.hub.checked')}
        </p>
    );
}
