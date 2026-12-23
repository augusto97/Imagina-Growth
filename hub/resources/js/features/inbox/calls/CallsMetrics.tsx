import { Clock, Coins, Phone, PhoneIncoming, PhoneMissed, PhoneOutgoing } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Card } from '@/components/ui/card';
import { FxNote } from '@/components/ui/fx-note';
import { StatCard, StatGrid } from '@/components/ui/stat-card';
import { TBody, TD, TH, THead, TR, Table } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { formatDuration } from '../lib';
import { callPeople, hasCalls, hasOutbound, missedTone, type CallStats } from './stats';

/*
 * «Llamadas de WhatsApp» en Métricas de la bandeja (0.35.0, docs/diseno/llamadas-whatsapp.md §6): recibidas, contestadas,
 * perdidas con su porcentaje, cuánto tardan en contestar y cuánto duran, y por persona. Solo se pinta si el hub las da
 * (`calls` no nulo: la plataforma las ofrece y el negocio prendió algún número o ya recibió llamadas). Desde la 0.36.0, también
 * las que hizo el equipo desde el chat: hechas, contestadas, tiempo y costo (el real de Meta o el estimado).
 */
export function CallsMetrics({ stats }: { stats: CallStats }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (v: number) => formatNumber(v, workspace.locale);
    const people = hasCalls(stats) ? callPeople(stats) : [];

    return (
        <section className="igr:space-y-3" aria-labelledby="inbox-calls-metrics">
            <h3 id="inbox-calls-metrics" className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                <Phone className="igr:size-4 igr:text-primary" aria-hidden />
                {t('inbox.metrics.calls.title')}
            </h3>
            {hasOutbound(stats) ? (
                <>
                    <StatGrid>
                        <StatCard
                            icon={PhoneOutgoing}
                            label={t('inbox.metrics.calls.made')}
                            value={n(stats.outbound.made)}
                            hint={t('inbox.metrics.calls.answered', { count: stats.outbound.answered, formatted: n(stats.outbound.answered) })}
                        />
                        <StatCard icon={Phone} label={t('inbox.metrics.calls.madeTalk')} value={formatDuration(stats.outbound.talk_seconds)} />
                        <StatCard
                            icon={Coins}
                            label={t('inbox.metrics.calls.cost')}
                            value={stats.outbound.cost !== null ? formatMoney(stats.outbound.cost, stats.outbound.currency, workspace.locale) : '—'}
                            hint={stats.outbound.estimated ? t('inbox.metrics.calls.costEstimated') : t('inbox.metrics.calls.costReal')}
                            help={t('inbox.metrics.calls.costHelp')}
                        />
                    </StatGrid>
                    {/* El costo en dólares (el de Meta o el estimado) se pasó a la moneda del negocio (revisión 2026-12). */}
                    {stats.outbound.cost !== null && <FxNote meta={stats.outbound.fx} locale={workspace.locale} perDay />}
                </>
            ) : null}
            {hasCalls(stats) ? (
                <>
                    <StatGrid>
                        <StatCard icon={PhoneIncoming} label={t('inbox.metrics.calls.received')} value={n(stats.received)} hint={t('inbox.metrics.calls.answered', { count: stats.answered, formatted: n(stats.answered) })} />
                        <StatCard
                            icon={PhoneMissed}
                            label={t('inbox.metrics.calls.missed')}
                            value={n(stats.missed)}
                            hint={
                                stats.missed_rate !== null ? (
                                    <span className={missedTone(stats) === 'warn' ? 'igr:text-warning' : undefined}>
                                        {t('inbox.metrics.calls.missedRate', { rate: formatPercent(stats.missed_rate, workspace.locale, 0) })}
                                    </span>
                                ) : (
                                    t('inbox.metrics.noData')
                                )
                            }
                            help={t('inbox.metrics.calls.missedHelp')}
                        />
                        <StatCard icon={Clock} label={t('inbox.metrics.calls.answerTime')} value={formatDuration(stats.answer_seconds)} help={t('inbox.metrics.calls.answerTimeHelp')} />
                        <StatCard
                            icon={Phone}
                            label={t('inbox.metrics.calls.duration')}
                            value={formatDuration(stats.duration_seconds)}
                            hint={t('inbox.metrics.calls.talk', { time: formatDuration(stats.talk_seconds) })}
                        />
                    </StatGrid>
                    {people.length > 0 ? (
                        <Card>
                            <Table>
                                <THead>
                                    <TR>
                                        <TH>{t('inbox.metrics.agent')}</TH>
                                        <TH className="igr:text-right">{t('inbox.metrics.calls.colAnswered')}</TH>
                                        <TH className="igr:text-right">{t('inbox.metrics.calls.colRejected')}</TH>
                                        <TH className="igr:text-right">{t('inbox.metrics.calls.answerTime')}</TH>
                                        <TH className="igr:text-right">{t('inbox.metrics.calls.duration')}</TH>
                                        <TH className="igr:text-right">{t('inbox.metrics.calls.colTalk')}</TH>
                                    </TR>
                                </THead>
                                <TBody>
                                    {people.map((p) => (
                                        <TR key={p.id}>
                                            <TD className="igr:font-medium">{p.name}</TD>
                                            <TD className="igr:text-right igr:tabular-nums">{n(p.answered)}</TD>
                                            <TD className="igr:text-right igr:tabular-nums">{n(p.rejected)}</TD>
                                            <TD className="igr:text-right igr:tabular-nums">{formatDuration(p.answer_seconds)}</TD>
                                            <TD className="igr:text-right igr:tabular-nums">{formatDuration(p.duration_seconds)}</TD>
                                            <TD className="igr:text-right igr:tabular-nums">{formatDuration(p.talk_seconds)}</TD>
                                        </TR>
                                    ))}
                                </TBody>
                            </Table>
                        </Card>
                    ) : null}
                    <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.metrics.calls.note')}</p>
                </>
            ) : hasOutbound(stats) ? null : (
                <p className="igr:text-support igr:text-muted-foreground">{t('inbox.metrics.calls.none')}</p>
            )}
        </section>
    );
}
