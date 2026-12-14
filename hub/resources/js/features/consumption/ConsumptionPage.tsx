import { Bot, Gauge, MessageCircle, Phone, Sparkles, TrendingUp } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { type AiConsumption, type Consumption, budgetTone, channelRow, hasAi, metaBill, otherChannels, shareOf, tokensOf, useConsumption, whoUsedAi } from './api';

/** «Consumo» (0.40.0): la IA y los mensajes del mes, con lo que se paga a cada quien. */
export function ConsumptionPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const month = params.get('mes');
    const query = useConsumption(workspace.id, month);
    const locale = workspace.locale;

    return (
        <div>
            <PageHeader
                title={t('consumption.title')}
                description={t('consumption.description')}
                icon={Gauge}
                tone="violet"
                actions={
                    query.data ? (
                        <Select
                            aria-label={t('consumption.month')}
                            value={query.data.month}
                            onChange={(e) => {
                                const next = new URLSearchParams(params);
                                next.set('mes', e.target.value);
                                setParams(next, { replace: true });
                            }}
                            className="igr:w-48"
                        >
                            {query.data.months.map((m) => (
                                <option key={m} value={m}>
                                    {formatPeriod(m, locale)}
                                </option>
                            ))}
                        </Select>
                    ) : null
                }
            />
            {query.isError ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <div className="igr:grid igr:gap-3">
                    <Skeleton className="igr:h-32" />
                    <Skeleton className="igr:h-64" />
                </div>
            ) : (
                <ConsumptionView data={query.data} locale={locale} />
            )}
        </div>
    );
}

export function ConsumptionView({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const money = (v: number | null) => (v === null ? '—' : formatMoney(v, data.currency, locale));
    const meta = metaBill(data);
    const wa = channelRow(data, 'whatsapp');

    return (
        <div className="igr:grid igr:gap-4">
            <StatGrid>
                <StatCard
                    label={t('consumption.stat.ai')}
                    icon={Sparkles}
                    tone="violet"
                    value={usd(data.ai.spent_usd)}
                    hint={data.ai.budget_usd > 0 ? t('consumption.ai.ofBudget', { budget: usd(data.ai.budget_usd) }) : undefined}
                />
                <StatCard
                    label={t('consumption.stat.meta')}
                    icon={MessageCircle}
                    tone="emerald"
                    value={money(meta.spent)}
                    hint={t('consumption.stat.metaHint', { count: wa.messages, n: formatNumber(wa.messages, locale) })}
                />
                <StatCard
                    label={t('consumption.stat.aiProjected')}
                    icon={TrendingUp}
                    tone="indigo"
                    value={data.ai.projected_usd === null ? '—' : t('common.about', { amount: usd(data.ai.projected_usd) })}
                    hint={data.current ? (data.ai.projected_usd === null ? t('consumption.stat.early') : t('consumption.stat.atPace')) : t('consumption.stat.closed')}
                />
                <StatCard
                    label={t('consumption.stat.metaProjected')}
                    icon={TrendingUp}
                    tone="sky"
                    value={meta.projected === null ? '—' : t('common.about', { amount: money(meta.projected) })}
                    hint={data.current ? (meta.projected === null ? t('consumption.stat.early') : t('consumption.stat.atPace')) : t('consumption.stat.closed')}
                />
            </StatGrid>
            <AiCard ai={data.ai} data={data} locale={locale} />
            <WhatsAppCard data={data} locale={locale} />
            <OtherChannelsCard data={data} locale={locale} />
            <HistoryCard data={data} locale={locale} />
            <p className="igr:text-xs igr:text-muted-foreground">
                {t('consumption.fxNote', { currency: data.currency })}
                {data.meta.fx.source !== null && data.meta.attribution_url !== null ? (
                    <>
                        {' '}
                        <a className="igr:underline" href={data.meta.attribution_url} target="_blank" rel="noopener noreferrer">
                            {data.meta.fx.source}
                        </a>
                    </>
                ) : null}
            </p>
        </div>
    );
}

function AiCard({ ai, data, locale }: { ai: AiConsumption; data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const tone = budgetTone(ai.pct);
    const who = whoUsedAi(ai);
    const featureName = (key: string) => t(`intelligence.features.${key}`, { defaultValue: key });

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Sparkles className="igr:size-4 igr:text-violet-500" aria-hidden />
                    {t('consumption.ai.title')}
                </CardTitle>
                <CardDescription>{t('consumption.ai.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4">
                {!ai.configured ? (
                    <Callout tone="neutral">{t('consumption.ai.notConfigured')}</Callout>
                ) : !ai.available && data.current ? (
                    <Callout tone="warning">{t('consumption.ai.budgetReached')}</Callout>
                ) : null}
                <div className="igr:grid igr:gap-1.5">
                    <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-2">
                        <p className="igr:text-xl igr:font-semibold igr:tabular-nums">
                            {usd(ai.spent_usd)}
                            {ai.spent_local !== null && data.currency !== 'USD' ? (
                                <span className="igr:ms-2 igr:text-sm igr:font-normal igr:text-muted-foreground">{t('common.about', { amount: formatMoney(ai.spent_local, data.currency, locale) })}</span>
                            ) : null}
                        </p>
                        {ai.budget_usd > 0 ? (
                            <p className="igr:text-xs igr:text-muted-foreground">
                                {t('consumption.ai.ofBudgetPct', { budget: usd(ai.budget_usd), pct: ai.pct ?? 0 })}
                            </p>
                        ) : null}
                    </div>
                    {ai.budget_usd > 0 ? (
                        <Progress value={shareOf(ai.spent_usd, ai.budget_usd)} tone={tone === 'ok' ? 'brand' : 'warning'} label={t('consumption.ai.title')} />
                    ) : null}
                    {ai.projected_usd !== null ? (
                        <p className={cn('igr:text-xs', ai.budget_day !== null ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                            {ai.budget_day !== null
                                ? t('consumption.ai.budgetDay', { day: ai.budget_day, value: usd(ai.projected_usd) })
                                : t('consumption.ai.projected', { value: usd(ai.projected_usd) })}
                        </p>
                    ) : null}
                    <p className="igr:text-xs igr:text-muted-foreground">{t('consumption.ai.included')}</p>
                </div>

                {hasAi(ai) ? (
                    <>
                        <dl className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-4">
                            <Figure label={t('consumption.ai.requests')} value={formatNumber(ai.requests, locale)} />
                            <Figure label={t('consumption.ai.tokensIn')} value={formatNumber(ai.tokens_in + ai.cache_read + ai.cache_write, locale)} />
                            <Figure label={t('consumption.ai.tokensOut')} value={formatNumber(ai.tokens_out, locale)} />
                            <Figure label={t('consumption.ai.cached')} value={formatNumber(ai.cache_read, locale)} help={t('consumption.ai.cachedHelp')} />
                        </dl>

                        <section className="igr:grid igr:gap-2">
                            <h3 className="igr:text-sm igr:font-medium">{t('consumption.ai.byFeature')}</h3>
                            <div className="igr:overflow-x-auto">
                                <Table>
                                    <THead>
                                        <TR>
                                            <TH>{t('consumption.ai.feature')}</TH>
                                            <TH className="igr:text-right">{t('consumption.ai.requests')}</TH>
                                            <TH className="igr:text-right">{t('consumption.ai.tokens')}</TH>
                                            <TH className="igr:text-right">{t('consumption.ai.cost')}</TH>
                                        </TR>
                                    </THead>
                                    <TBody>
                                        {ai.features.map((f) => (
                                            <TR key={f.feature}>
                                                <TD>
                                                    <div className="igr:grid igr:gap-1">
                                                        <span>{featureName(f.feature)}</span>
                                                        <Bar value={shareOf(f.cost_usd, ai.spent_usd)} />
                                                    </div>
                                                </TD>
                                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(f.requests, locale)}</TD>
                                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(tokensOf(f), locale)}</TD>
                                                <TD className="igr:text-right igr:tabular-nums">{usd(f.cost_usd)}</TD>
                                            </TR>
                                        ))}
                                    </TBody>
                                </Table>
                            </div>
                        </section>

                        {who.length > 0 ? (
                            <section className="igr:grid igr:gap-2">
                                <h3 className="igr:text-sm igr:font-medium">{t('consumption.ai.who')}</h3>
                                <p className="igr:text-xs igr:text-muted-foreground">{t(ai.people === null ? 'consumption.ai.whoHelpMine' : 'consumption.ai.whoHelp')}</p>
                                <ul className="igr:grid igr:gap-2">
                                    {who.map((row) => (
                                        <li key={row.key} className="igr:grid igr:gap-1">
                                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-sm">
                                                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                                                    {row.kind === 'automatic' ? <Bot className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
                                                    <span className="igr:truncate">
                                                        {row.kind === 'automatic'
                                                            ? t('consumption.ai.automatic')
                                                            : row.kind === 'others'
                                                              ? t('consumption.ai.others')
                                                              : row.kind === 'you' && row.name === null
                                                                ? t('consumption.ai.you')
                                                                : (row.name ?? t('consumption.ai.gone'))}
                                                    </span>
                                                    {row.kind === 'you' && row.name !== null ? <Badge variant="secondary">{t('consumption.ai.youBadge')}</Badge> : null}
                                                </span>
                                                <span className="igr:shrink-0 igr:tabular-nums igr:text-muted-foreground">
                                                    {t('consumption.ai.callsShort', { count: row.part.requests, n: formatNumber(row.part.requests, locale) })} · {usd(row.part.cost_usd)}
                                                </span>
                                            </div>
                                            <Bar value={shareOf(row.part.cost_usd, ai.spent_usd)} />
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        ) : null}

                        {ai.models.length > 1 ? (
                            <p className="igr:text-xs igr:text-muted-foreground">
                                {t('consumption.ai.models', { list: ai.models.map((m) => `${m.model} (${usd(m.cost_usd)})`).join(', ') })}
                            </p>
                        ) : null}
                    </>
                ) : (
                    <p className="igr:text-sm igr:text-muted-foreground">{t('consumption.ai.none')}</p>
                )}
            </CardContent>
        </Card>
    );
}

function WhatsAppCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const money = (v: number | null) => (v === null ? '—' : formatMoney(v, data.currency, locale));
    const wa = channelRow(data, 'whatsapp');
    const calls = data.calls;

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <MessageCircle className="igr:size-4 igr:text-emerald-500" aria-hidden />
                    {t('consumption.wa.title')}
                </CardTitle>
                <CardDescription>{t('consumption.wa.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4">
                {!data.whatsapp.connected ? (
                    <p className="igr:text-sm igr:text-muted-foreground">{t('consumption.wa.notConnected')}</p>
                ) : (
                    <>
                        <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-2">
                            <p className="igr:text-xl igr:font-semibold igr:tabular-nums">{money(wa.cost)}</p>
                            {wa.projected !== null ? <p className="igr:text-xs igr:text-muted-foreground">{t('consumption.wa.projected', { value: money(wa.projected) })}</p> : null}
                        </div>
                        {data.whatsapp.by_kind.length > 0 ? (
                            <section className="igr:grid igr:gap-2">
                                <h3 className="igr:text-sm igr:font-medium">{t('consumption.wa.byKind')}</h3>
                                <div className="igr:overflow-x-auto">
                                    <Table>
                                        <THead>
                                            <TR>
                                                <TH>{t('consumption.wa.kind')}</TH>
                                                <TH className="igr:text-right">{t('consumption.wa.messages')}</TH>
                                                <TH className="igr:text-right">{t('consumption.wa.cost')}</TH>
                                            </TR>
                                        </THead>
                                        <TBody>
                                            {data.whatsapp.by_kind.map((k) => (
                                                <TR key={k.kind}>
                                                    <TD>
                                                        <div className="igr:grid igr:gap-0.5">
                                                            <span>{t(`consumption.kinds.${k.kind}`, { defaultValue: k.kind })}</span>
                                                            <span className="igr:text-xs igr:text-muted-foreground">{t(`consumption.kindsHelp.${k.kind}`, { defaultValue: '' })}</span>
                                                        </div>
                                                    </TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{formatNumber(k.messages, locale)}</TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{money(k.cost)}</TD>
                                                </TR>
                                            ))}
                                        </TBody>
                                    </Table>
                                </div>
                            </section>
                        ) : null}
                        {data.whatsapp.numbers.length > 0 ? (
                            <section className="igr:grid igr:gap-2">
                                <h3 className="igr:text-sm igr:font-medium">{t('consumption.wa.byNumber')}</h3>
                                <ul className="igr:grid igr:gap-2">
                                    {data.whatsapp.numbers.map((n) => (
                                        <li key={n.id} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-sm">
                                            <span className="igr:grid igr:min-w-0">
                                                <span className="igr:truncate igr:font-medium">{n.name}</span>
                                                <span className="igr:text-xs igr:text-muted-foreground">
                                                    {[n.identity, n.official ? t('consumption.wa.official') : t('consumption.wa.unofficial')].filter(Boolean).join(' · ')}
                                                </span>
                                            </span>
                                            <span className="igr:text-right igr:tabular-nums">
                                                {n.official ? money(n.cost) : t('consumption.wa.noMetaCost')}
                                                <span className="igr:block igr:text-xs igr:text-muted-foreground">
                                                    {t('consumption.wa.messagesCount', { count: n.messages, n: formatNumber(n.messages, locale) })}
                                                </span>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        ) : null}
                        {calls !== null ? (
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-sm">
                                <span className="igr:flex igr:items-center igr:gap-2">
                                    <Phone className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                                    {t('consumption.wa.calls', { count: calls.answered, n: formatNumber(calls.answered, locale), minutes: formatNumber(Math.ceil(calls.talk_seconds / 60), locale) })}
                                </span>
                                <span className="igr:tabular-nums">{calls.cost === null ? '—' : formatMoney(calls.cost, calls.currency, locale)}</span>
                            </div>
                        ) : null}
                        {data.whatsapp.official ? <p className="igr:text-xs igr:text-muted-foreground">{t('consumption.wa.metaNote', { free: formatNumber(data.whatsapp.free_service, locale) })}</p> : null}
                        {data.whatsapp.unofficial ? <p className="igr:text-xs igr:text-muted-foreground">{t('consumption.wa.unofficialNote')}</p> : null}
                    </>
                )}
            </CardContent>
        </Card>
    );
}

function OtherChannelsCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const rows = otherChannels(data);
    if (rows.length === 0) {
        return null;
    }
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('consumption.other.title')}</CardTitle>
                <CardDescription>{t('consumption.other.description')}</CardDescription>
            </CardHeader>
            <CardContent>
                <ul className="igr:grid igr:gap-2 igr:text-sm">
                    {rows.map((c) => (
                        <li key={c.channel} className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                            <span>
                                {t(`consumption.channels.${c.channel}`, { defaultValue: c.channel })}
                                <span className="igr:ms-2 igr:text-xs igr:text-muted-foreground">{t('consumption.wa.messagesCount', { count: c.messages, n: formatNumber(c.messages, locale) })}</span>
                            </span>
                            <span className="igr:tabular-nums">{c.cost === null ? '—' : formatMoney(c.cost, data.currency, locale)}</span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function HistoryCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const rows = [...data.history].reverse();
    if (rows.every((r) => r.ai_usd === 0 && r.messages_usd === 0)) {
        return null;
    }
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('consumption.history.title')}</CardTitle>
            </CardHeader>
            <CardContent className="igr:overflow-x-auto">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('consumption.history.month')}</TH>
                            <TH className="igr:text-right">{t('consumption.history.ai')}</TH>
                            <TH className="igr:text-right">{t('consumption.history.messages')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {rows.map((r) => (
                            <TR key={r.month} className={cn(r.month === data.month && 'igr:bg-muted/50')}>
                                <TD className="igr:first-letter:uppercase">{formatPeriod(r.month, locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatMoney(r.ai_usd, 'USD', locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{r.messages === null ? formatMoney(r.messages_usd, 'USD', locale) : formatMoney(r.messages, data.currency, locale)}</TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            </CardContent>
        </Card>
    );
}

function Figure({ label, value, help }: { label: string; value: string; help?: string }) {
    return (
        <div className="igr:rounded-lg igr:border igr:p-3">
            <dt className="igr:text-xs igr:text-muted-foreground" title={help}>
                {label}
            </dt>
            <dd className="igr:text-base igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

function Bar({ value }: { value: number }) {
    return (
        <span className="igr:block igr:h-1 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
            <span className="igr:block igr:h-full igr:rounded-full igr:bg-primary/70" style={{ width: `${Math.max(value * 100, value > 0 ? 2 : 0)}%` }} />
        </span>
    );
}
