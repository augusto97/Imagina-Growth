import { ArrowRight, Phone, Star } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeading } from '@/components/ui/card';
import { Illustration } from '@/components/ui/illustrations';
import { useWorkspace } from '@/hooks/useWorkspace';
import { websCan } from '@/lib/webs';
import { cn } from '@/lib/cn';
import type { Formatters } from '../format';
import { Figure } from '@/features/home/Figure';
import { hasCalls, hasOutbound } from '@/features/inbox/calls/stats';
import { CALLS_LINK, emptyAction, funnelSteps, QUALITY_LINK, salesSplit, SPLIT_DETAIL, STEP_DETAIL, type ConversationResults } from './conversations';

/*
 * «Ventas desde conversaciones» arriba de Resultados (0.29.0, R1): lo que se vendió por los chats en el periodo, quién
 * lo cerró (la IA o el equipo), el embudo chats → con respuesta → con enlace o carrito → venta y la nota promedio de los
 * chats, con el enlace a «Desempeño». Sin chats, qué hacer: conectar WhatsApp, prender el agente o esperar. Cada cifra
 * abre sus chats o sus ventas en la hoja del Inicio con las fechas del periodo (0.33.0, R6; `Figure` con el abridor de
 * ResultsSummaryPage). Con las llamadas de WhatsApp (0.35.0), cuántas entraron, se contestaron y se perdieron.
 */
export function ConversationsSummary({ data, fmt, base, compare }: { data: ConversationResults; fmt: Formatters; base: string; compare: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (data.state !== 'live') {
        const action = emptyAction(data.state);
        return (
            <Card aria-labelledby="results-chats-title">
                <CardContent className="igr:flex igr:flex-col igr:items-start igr:gap-4 igr:py-5 igr:sm:flex-row igr:sm:items-center">
                    <Illustration name="conversations" className="igr:w-24 igr:shrink-0 igr:max-sm:hidden" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.conversations.eyebrow')}</p>
                        <h2 id="results-chats-title" className="igr:text-section igr:font-semibold">
                            {t(`analytics.conversations.empty.${data.state}.title`)}
                        </h2>
                        <p className="igr:text-support igr:text-muted-foreground">{t(`analytics.conversations.empty.${data.state}.description`)}</p>
                    </div>
                    {action && workspace.abilities.includes(action.ability) ? (
                        <Button asChild variant={data.state === 'quiet' ? 'outline' : 'brand'}>
                            <Link to={`${base}/${action.to}`}>
                                {t(`analytics.conversations.empty.${data.state}.action`)}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    ) : null}
                </CardContent>
            </Card>
        );
    }

    const split = salesSplit(data);
    const steps = funnelSteps(data);
    const quality = data.quality;
    const change = data.change_pct;
    const inbox = workspace.abilities.includes('useInbox');
    // El carrito armado en el chat se paga en la tienda: donde sus pedidos no llegan (0.95.0), lo que se manda es un enlace de pago.
    const context = websCan(workspace, 'orders') ? undefined : 'link';

    return (
        <Card aria-labelledby="results-chats-title" className="igr:@container igr:overflow-hidden">
            <CardHeading
                id="results-chats-title"
                title={t('analytics.conversations.eyebrow')}
                description={
                    data.orders > 0
                        ? t('analytics.conversations.line', { count: data.orders, formatted: fmt.number(data.orders), share: fmt.percent(data.share_pct / 100, 1) })
                        : t('analytics.conversations.noSales')
                }
                action={
                    inbox ? (
                        <Button asChild variant="ghost" size="sm">
                            <Link to={`${base}/${QUALITY_LINK}`}>
                                {t('analytics.conversations.performance')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    ) : null
                }
            />
            <div className="igr:grid igr:border-t igr:@4xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
                <div className="igr:min-w-0 igr:space-y-3 igr:p-4 igr:sm:p-5">
                    <div className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-3 igr:gap-y-1">
                        <Figure metric="conversation_sales" period="range" label={t('home.detail.open.results_sales')} className="igr:text-figure igr:font-semibold">
                            {fmt.money(data.total)}
                        </Figure>
                        {data.previous && change !== null ? (
                            <span className={cn('igr:text-support igr:font-medium igr:tabular-nums', change >= 0 ? 'igr:text-success' : 'igr:text-destructive')}>
                                {change >= 0 ? '↑' : '↓'} {fmt.percent(Math.abs(change) / 100, 0)}{' '}
                                <span className="igr:font-normal igr:text-muted-foreground">{t(`analytics.conversations.versus.${compare}`, { defaultValue: '' })}</span>
                            </span>
                        ) : data.previous && data.previous.total <= 0 && data.total > 0 ? (
                            <Badge variant="info">{t('analytics.summary.new')}</Badge>
                        ) : null}
                    </div>
                    {split.length > 0 ? (
                        <ul className="igr:space-y-2" aria-label={t('analytics.conversations.splitLabel')}>
                            {split.map((p) => (
                                <li key={p.key} className="igr:flex igr:items-center igr:gap-3 igr:text-support">
                                    <span className="igr:w-28 igr:shrink-0 igr:text-muted-foreground">{t(`analytics.conversations.by.${p.key}`)}</span>
                                    <span className="igr:h-1.5 igr:flex-1 igr:rounded-full igr:bg-muted" aria-hidden>
                                        <span className={cn('igr:block igr:h-1.5 igr:rounded-full', p.key === 'ai' ? 'igr:bg-primary' : 'igr:bg-brand-2')} style={{ width: `${Math.max(2, p.share * 100)}%` }} />
                                    </span>
                                    <Figure metric={SPLIT_DETAIL[p.key]} period="range" label={t(`home.detail.open.results_${p.key}`)} className="igr:shrink-0 igr:font-medium">
                                        {fmt.money(p.revenue)}
                                    </Figure>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </div>

                {/* El embudo en una sola franja: cada paso con su barra sobre el total de chats, sin cajas adentro. */}
                <ol className="igr:grid igr:grid-cols-2 igr:gap-px igr:border-t igr:bg-border igr:@xl:grid-cols-4 igr:@4xl:border-t-0 igr:@4xl:border-l" aria-label={t('analytics.conversations.funnelLabel')}>
                    {steps.map((s) => (
                        <li key={s.key} className="igr:flex igr:min-w-0 igr:flex-col igr:bg-card igr:p-4 igr:sm:p-5">
                            <p className="igr:flex igr:items-baseline igr:gap-2">
                                <span className="igr:text-figure igr:font-semibold igr:tabular-nums">
                                    {s.value > 0 ? (
                                        <Figure metric={STEP_DETAIL[s.key]} period="range" label={t(`home.detail.open.results_${s.key}`)}>
                                            {fmt.number(s.value)}
                                        </Figure>
                                    ) : (
                                        fmt.number(s.value)
                                    )}
                                </span>
                                {s.pct !== null ? <span className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{fmt.percent(s.pct, 0)}</span> : null}
                            </p>
                            <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t(`analytics.conversations.funnel.${s.key}`, { count: s.value, context })}</p>
                            <span className="igr:mt-auto igr:block igr:pt-3" aria-hidden>
                                <span className="igr:block igr:h-1 igr:rounded-full igr:bg-muted">
                                    <span
                                        className={cn('igr:block igr:h-1 igr:rounded-full', s.key === 'bought' ? 'igr:bg-success-icon' : 'igr:bg-primary')}
                                        style={{ width: `${s.pct === null ? (s.value > 0 ? 100 : 0) : Math.max(s.value > 0 ? 3 : 0, Math.min(100, s.pct * 100))}%` }}
                                    />
                                </span>
                            </span>
                        </li>
                    ))}
                </ol>
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-6 igr:gap-y-2 igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                <p className="igr:flex igr:items-center igr:gap-1.5">
                    <Star className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    {quality.average !== null && quality.scored > 0
                        ? t('analytics.conversations.quality', { average: fmt.decimal(quality.average, 1), count: quality.scored, formatted: fmt.number(quality.scored) })
                        : t('analytics.conversations.qualityNone')}
                </p>
                {hasCalls(data.calls) || hasOutbound(data.calls) ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2">
                        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5">
                            <Phone className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            {hasCalls(data.calls)
                                ? t('analytics.conversations.calls', {
                                      count: data.calls.received,
                                      formatted: fmt.number(data.calls.received),
                                      answered: fmt.number(data.calls.answered),
                                      missed: fmt.number(data.calls.missed),
                                  })
                                : null}
                            {hasOutbound(data.calls) ? (
                                <span>
                                    {hasCalls(data.calls) ? '· ' : ''}
                                    {t('analytics.conversations.callsMade', {
                                        count: data.calls.outbound.made,
                                        formatted: fmt.number(data.calls.outbound.made),
                                        answered: fmt.number(data.calls.outbound.answered),
                                    })}
                                </span>
                            ) : null}
                        </p>
                        {inbox ? (
                            <Link to={`${base}/${CALLS_LINK}`} className="igr:font-medium igr:text-primary igr:hover:underline">
                                {t('analytics.conversations.callsLink')}
                            </Link>
                        ) : null}
                    </div>
                ) : null}
                <p>{t('analytics.conversations.how', { count: data.window_days, context })}</p>
            </div>
        </Card>
    );
}
