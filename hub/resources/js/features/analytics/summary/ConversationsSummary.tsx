import { ArrowRight, MessagesSquare, Phone, Star } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Illustration } from '@/components/ui/illustrations';
import { useWorkspace } from '@/hooks/useWorkspace';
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

    return (
        <Card aria-labelledby="results-chats-title" className="igr:hero-surface">
            <CardContent className="igr:grid igr:gap-6 igr:py-5 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)]">
                <div className="igr:min-w-0 igr:space-y-3">
                    <p id="results-chats-title" className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                        <MessagesSquare className="igr:size-3.5" aria-hidden />
                        {t('analytics.conversations.eyebrow')}
                    </p>
                    <div className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-3 igr:gap-y-1">
                        <Figure metric="conversation_sales" period="range" label={t('home.detail.open.results_sales')} className="igr:text-hero igr:font-semibold">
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
                    <p className="igr:text-support igr:text-muted-foreground">
                        {data.orders > 0
                            ? t('analytics.conversations.line', { count: data.orders, formatted: fmt.number(data.orders), share: fmt.percent(data.share_pct / 100, 1) })
                            : t('analytics.conversations.noSales')}
                    </p>
                    {split.length > 0 ? (
                        <ul className="igr:space-y-1.5" aria-label={t('analytics.conversations.splitLabel')}>
                            {split.map((p) => (
                                <li key={p.key} className="igr:flex igr:items-center igr:gap-3 igr:text-support">
                                    <span className="igr:w-28 igr:shrink-0 igr:text-muted-foreground">{t(`analytics.conversations.by.${p.key}`)}</span>
                                    <span className="igr:h-1.5 igr:flex-1 igr:rounded-full igr:bg-muted" aria-hidden>
                                        <span className={cn('igr:block igr:h-1.5 igr:rounded-full', p.key === 'ai' ? 'igr:bg-primary' : 'igr:bg-brand-2')} style={{ width: `${Math.max(2, p.share * 100)}%` }} />
                                    </span>
                                    <Figure metric={SPLIT_DETAIL[p.key]} period="range" label={t(`home.detail.open.results_${p.key}`)} className="igr:shrink-0 igr:font-semibold">
                                        {fmt.money(p.revenue)}
                                    </Figure>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </div>

                <div className="igr:min-w-0 igr:space-y-3">
                    <ol className="igr:grid igr:grid-cols-2 igr:gap-2 igr:sm:grid-cols-4" aria-label={t('analytics.conversations.funnelLabel')}>
                        {steps.map((s) => (
                            <li key={s.key} className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5">
                                <p className="igr:text-figure igr:font-semibold igr:tabular-nums">
                                    {s.value > 0 ? (
                                        <Figure metric={STEP_DETAIL[s.key]} period="range" label={t(`home.detail.open.results_${s.key}`)}>
                                            {fmt.number(s.value)}
                                        </Figure>
                                    ) : (
                                        fmt.number(s.value)
                                    )}
                                </p>
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {t(`analytics.conversations.funnel.${s.key}`, { count: s.value })}
                                    {s.pct !== null ? <span className="igr:tabular-nums"> · {fmt.percent(s.pct, 0)}</span> : null}
                                </p>
                            </li>
                        ))}
                    </ol>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:text-support">
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                            <Star className="igr:size-3.5" aria-hidden />
                            {quality.average !== null && quality.scored > 0
                                ? t('analytics.conversations.quality', { average: fmt.decimal(quality.average, 1), count: quality.scored, formatted: fmt.number(quality.scored) })
                                : t('analytics.conversations.qualityNone')}
                        </p>
                        {workspace.abilities.includes('useInbox') ? (
                            <Link to={`${base}/${QUALITY_LINK}`} className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline">
                                {t('analytics.conversations.performance')}
                                <ArrowRight className="igr:size-3.5" aria-hidden />
                            </Link>
                        ) : null}
                    </div>
                    {hasCalls(data.calls) || hasOutbound(data.calls) ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:text-support">
                            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-muted-foreground">
                                <Phone className="igr:size-3.5" aria-hidden />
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
                            {workspace.abilities.includes('useInbox') ? (
                                <Link to={`${base}/${CALLS_LINK}`} className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline">
                                    {t('analytics.conversations.callsLink')}
                                    <ArrowRight className="igr:size-3.5" aria-hidden />
                                </Link>
                            ) : null}
                        </div>
                    ) : null}
                    <p className="igr:text-caption igr:text-muted-foreground">{t('analytics.conversations.how', { count: data.window_days })}</p>
                </div>
            </CardContent>
        </Card>
    );
}
