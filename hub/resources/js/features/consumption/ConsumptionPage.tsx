import { ArrowRight, Bot, Gauge, MessageCircle, Phone, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { Select } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { aiUnavailableNotice, isOwnKeyReason } from '@/features/agent/aiUnavailable';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import {
    type AiConsumption,
    type Consumption,
    type MetaFigure,
    type OwnAiUsage,
    budgetTone,
    channelRow,
    closingState,
    dailySeries,
    hasAi,
    historyRows,
    metaBill,
    otherChannels,
    shareOf,
    tokensOf,
    useConsumption,
    whoUsedAi,
} from './api';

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
                <div aria-busy className="igr:grid igr:gap-6">
                    <Skeleton className="igr:h-56 igr:rounded-xl" />
                    <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_22rem]">
                        <Skeleton className="igr:h-96 igr:rounded-xl" />
                        <Skeleton className="igr:h-72 igr:rounded-xl igr:max-xl:hidden" />
                    </div>
                </div>
            ) : (
                <ConsumptionView data={query.data} locale={locale} />
            )}
        </div>
    );
}

export function ConsumptionView({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:grid igr:gap-6">
            {/* Como el uso de Stripe: lo que va del mes frente al tope y a dónde llegaría al cierre, arriba y de un vistazo. */}
            <MonthHero data={data} locale={locale} />
            <div className="igr:grid igr:items-start igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_22rem]">
                <div className="igr:grid igr:min-w-0 igr:gap-6">
                    <AiCard ai={data.ai} data={data} locale={locale} />
                    <WhatsAppCard data={data} locale={locale} />
                </div>
                <aside className="igr:grid igr:min-w-0 igr:gap-6">
                    <HistoryCard data={data} locale={locale} />
                    <OtherChannelsCard data={data} locale={locale} />
                    <p className="igr:px-1 igr:text-caption igr:text-muted-foreground">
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
                </aside>
            </div>
        </div>
    );
}

/** Sin IA y sin nada gastado en el mes: no hay cifra que mostrar, sino cómo encenderla. */
function aiOff(ai: AiConsumption): boolean {
    return !ai.configured && !ai.available && ai.spent_usd <= 0;
}

function AiOff({ ai }: { ai: AiConsumption }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const notice = aiUnavailableNotice(ai.reason, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace'));
    return (
        <>
            <p className="igr:text-support">{t(isOwnKeyReason(ai.reason) ? 'consumption.ai.offOwnKey' : 'consumption.ai.off')}</p>
            {notice.action ? (
                <Button asChild size="sm" variant="outline" className="igr:justify-self-start">
                    <Link to={`/w/${workspace.id}/${notice.action.to}`}>{t(notice.action.label)}</Link>
                </Button>
            ) : (
                <p className="igr:text-caption igr:text-muted-foreground">{t(notice.ask ?? 'consumption.ai.offAsk')}</p>
            )}
        </>
    );
}

/** El mes de un vistazo: la IA frente a su tope y lo de Meta frente a su cierre, con el día del mes en que vamos. */
function MonthHero({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const money = (v: number | null) => (v === null ? '—' : formatMoney(v, data.currency, locale));
    const ai = data.ai;
    const meta = metaBill(data);
    const wa = channelRow(data, 'whatsapp');
    const tone = budgetTone(ai.pct);
    // El tope es de la IA que paga la plataforma: sin ella no hay «US$0 de US$80» (0.81.0).
    const budget = ai.configured ? ai.budget_usd : 0;
    const metaClosing = closingState(meta.projected, data.current);
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2 igr:border-b igr:bg-muted/40 igr:px-5 igr:py-3 igr:sm:px-6">
                <p className="igr:text-support igr:font-medium igr:first-letter:uppercase">{formatPeriod(data.month, locale)}</p>
                {data.current ? (
                    <div className="igr:flex igr:items-center igr:gap-3 igr:text-caption igr:text-muted-foreground">
                        <span className="igr:tabular-nums">{t('consumption.hero.day', { day: data.days.elapsed, total: data.days.total })}</span>
                        <Progress value={shareOf(data.days.elapsed, data.days.total)} className="igr:w-24 igr:sm:w-32" label={t('consumption.hero.dayLabel')} />
                    </div>
                ) : (
                    <Badge variant="secondary">{t('consumption.hero.closed')}</Badge>
                )}
            </div>
            <div className="igr:grid igr:divide-y igr:divide-border/70 igr:lg:grid-cols-2 igr:lg:divide-x igr:lg:divide-y-0">
                <section aria-labelledby="consumo-ia" className="igr:grid igr:content-start igr:gap-3 igr:p-5 igr:sm:p-6">
                    <div className="igr:flex igr:items-center igr:gap-2.5">
                        <IconTile icon={Sparkles} tone="violet" size="sm" />
                        <h2 id="consumo-ia" className="igr:text-support igr:font-medium">
                            {t('consumption.stat.ai')}
                        </h2>
                        {ai.configured ? (
                            <Badge variant="outline" className="igr:ml-auto">
                                {t('consumption.hero.included')}
                            </Badge>
                        ) : null}
                    </div>
                    {aiOff(ai) ? (
                        <AiOff ai={ai} />
                    ) : (
                        <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2 igr:tabular-nums">
                            <span className="igr:text-figure igr:font-semibold">{usd(ai.spent_usd)}</span>
                            {budget > 0 ? <span className="igr:text-support igr:text-muted-foreground">{t('consumption.ai.ofBudget', { budget: usd(ai.budget_usd) })}</span> : null}
                            {ai.spent_local !== null && ai.spent_local > 0 && data.currency !== 'USD' ? (
                                <span className="igr:text-caption igr:text-muted-foreground">{t('common.about', { amount: formatMoney(ai.spent_local, data.currency, locale) })}</span>
                            ) : null}
                        </p>
                    )}
                    {budget > 0 ? (
                        <>
                            <Meter
                                value={shareOf(Math.max(0, ai.spent_usd - (ai.own_usd ?? 0)), ai.budget_usd)}
                                projected={ai.projected_usd !== null && ai.projected_usd > 0 ? ai.projected_usd / ai.budget_usd : null}
                                tone={tone}
                                label={t('consumption.ai.ofBudgetPct', { budget: usd(ai.budget_usd), pct: ai.pct ?? 0 })}
                            />
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                <span className={cn('igr:tabular-nums', tone !== 'ok' && 'igr:font-medium igr:text-warning')}>{t('consumption.hero.used', { pct: ai.pct ?? 0 })}</span>
                                {ai.projected_usd !== null && ai.projected_usd > 0 ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        <span aria-hidden className="igr:h-2 igr:w-3 igr:rounded-sm igr:bg-primary/25" />
                                        {t('consumption.hero.projectedKey')}
                                    </span>
                                ) : null}
                            </div>
                        </>
                    ) : null}
                    {(ai.own_usd ?? 0) > 0 ? (
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {ai.own?.projected_usd !== null && ai.own?.projected_usd !== undefined && ai.own.projected_usd > 0
                                ? t('consumption.ai.ownKeyPace', { value: usd(ai.own_usd ?? 0), projected: usd(ai.own.projected_usd) })
                                : t('consumption.ai.ownKey', { value: usd(ai.own_usd ?? 0) })}
                        </p>
                    ) : null}
                    {ai.projected_usd !== null && ai.projected_usd > 0 ? (
                        <p className={cn('igr:text-support', ai.budget_day !== null ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                            {ai.budget_day !== null
                                ? t('consumption.ai.budgetDay', { day: ai.budget_day, value: usd(ai.projected_usd) })
                                : t('consumption.ai.projected', { value: usd(ai.projected_usd) })}
                        </p>
                    ) : null}
                </section>
                <section aria-labelledby="consumo-meta" className="igr:grid igr:content-start igr:gap-3 igr:p-5 igr:sm:p-6">
                    <div className="igr:flex igr:items-center igr:gap-2.5">
                        <IconTile icon={MessageCircle} tone="emerald" size="sm" />
                        <h2 id="consumo-meta" className="igr:text-support igr:font-medium">
                            {t('consumption.stat.meta')}
                        </h2>
                        <Badge variant="outline" className="igr:ml-auto">
                            {t('consumption.hero.paidToMeta')}
                        </Badge>
                    </div>
                    <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2 igr:tabular-nums">
                        <span className="igr:text-figure igr:font-semibold">{money(meta.spent)}</span>
                        <span className="igr:text-support igr:text-muted-foreground">{t('consumption.stat.metaHint', { count: wa.messages, n: formatNumber(wa.messages, locale) })}</span>
                    </p>
                    {metaClosing === 'pace' && meta.spent !== null && meta.projected !== null ? (
                        <>
                            <Meter value={shareOf(meta.spent, meta.projected)} projected={1} tone="ok" label={t('consumption.hero.metaPace', { value: money(meta.projected) })} />
                            <p className="igr:text-support igr:text-muted-foreground">{t('consumption.hero.metaPace', { value: money(meta.projected) })}</p>
                        </>
                    ) : (
                        <p className="igr:text-support igr:text-muted-foreground igr:first-letter:uppercase">
                            {metaClosing === 'none' ? t('consumption.hero.metaNone') : t(`consumption.stat.closing_${metaClosing === 'pace' ? 'early' : metaClosing}`)}
                        </p>
                    )}
                </section>
            </div>
        </Card>
    );
}

/**
 * La barra de uso frente al tope (como Stripe): lo que va, lleno; a dónde llegaría al cierre, en un tono suave detrás;
 * si pasaría el tope, la barra termina en rojo.
 */
function Meter({ value, projected, tone, label }: { value: number; projected: number | null; tone: 'ok' | 'warning' | 'critical'; label: string }) {
    const pct = Math.round(Math.max(0, Math.min(1, value)) * 100);
    const ahead = projected === null ? 0 : Math.max(0, Math.min(1, projected)) * 100;
    const over = projected !== null && projected > 1;
    return (
        <div role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct} aria-label={label} className="igr:relative igr:h-2.5 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted">
            {ahead > 0 ? <span aria-hidden className={cn('igr:absolute igr:inset-y-0 igr:left-0 igr:rounded-full', over ? 'igr:bg-destructive/25' : 'igr:bg-primary/20')} style={{ width: `${ahead}%` }} /> : null}
            <span
                aria-hidden
                className={cn('igr:absolute igr:inset-y-0 igr:left-0 igr:rounded-full igr:transition-[width] igr:duration-500', tone === 'critical' ? 'igr:bg-destructive' : tone === 'warning' ? 'igr:bg-warning' : 'igr:bg-primary')}
                style={{ width: `${Math.max(pct, value > 0 ? 1.5 : 0)}%` }}
            />
        </div>
    );
}

function AiCard({ ai, data, locale }: { ai: AiConsumption; data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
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
            <CardContent className="igr:grid igr:gap-6">
                {!ai.configured && !ai.available ? (
                    // Lo dice el resumen de arriba; aquí solo si hubo gasto y ahora no responde.
                    ai.spent_usd > 0 ? <Callout tone="neutral">{t('consumption.ai.notConfigured')}</Callout> : null
                ) : !ai.available && data.current ? (
                    <Callout tone="warning">{t('consumption.ai.budgetReached')}</Callout>
                ) : null}

                {hasAi(ai) ? (
                    <>
                        <dl className="igr:grid igr:grid-cols-2 igr:gap-px igr:overflow-hidden igr:rounded-lg igr:bg-border/70 igr:sm:grid-cols-4">
                            <Figure label={t('consumption.ai.requests')} value={formatNumber(ai.requests, locale)} />
                            <Figure label={t('consumption.ai.tokensIn')} value={formatNumber(ai.tokens_in + ai.cache_read + ai.cache_write, locale)} />
                            <Figure label={t('consumption.ai.tokensOut')} value={formatNumber(ai.tokens_out, locale)} />
                            <Figure label={t('consumption.ai.cached')} value={formatNumber(ai.cache_read, locale)} help={t('consumption.ai.cachedHelp')} />
                        </dl>

                        <DailyChart data={data} locale={locale} />

                        <section className="igr:grid igr:gap-2">
                            <h3 className="igr:text-support igr:font-medium">{t('consumption.ai.byFeature')}</h3>
                            <div className="igr:overflow-x-auto">
                                <Table>
                                    <THead>
                                        <TR>
                                            <TH>{t('consumption.ai.feature')}</TH>
                                            <TH className="igr:text-right">{t('consumption.ai.requests')}</TH>
                                            <TH className="igr:text-right igr:max-sm:hidden">{t('consumption.ai.tokens')}</TH>
                                            <TH className="igr:text-right">{t('consumption.ai.cost')}</TH>
                                        </TR>
                                    </THead>
                                    <TBody>
                                        {ai.features.map((f) => (
                                            <TR key={f.feature}>
                                                <TD className="igr:min-w-36 igr:sm:min-w-44">
                                                    <div className="igr:grid igr:gap-1.5">
                                                        <span>{featureName(f.feature)}</span>
                                                        <Bar value={shareOf(f.cost_usd, ai.spent_usd)} />
                                                    </div>
                                                </TD>
                                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(f.requests, locale)}</TD>
                                                <TD className="igr:text-right igr:tabular-nums igr:max-sm:hidden">{formatNumber(tokensOf(f), locale)}</TD>
                                                <TD className="igr:text-right igr:font-medium igr:tabular-nums">{usd(f.cost_usd)}</TD>
                                            </TR>
                                        ))}
                                    </TBody>
                                </Table>
                            </div>
                        </section>

                        {ai.own && ai.own.providers.length > 0 ? <OwnKeySection own={ai.own} locale={locale} /> : null}

                        {who.length > 0 ? (
                            <section className="igr:grid igr:gap-2">
                                <div>
                                    <h3 className="igr:text-support igr:font-medium">{t('consumption.ai.who')}</h3>
                                    <p className="igr:text-caption igr:text-muted-foreground">{t(ai.people === null ? 'consumption.ai.whoHelpMine' : 'consumption.ai.whoHelp')}</p>
                                </div>
                                <ul className="igr:divide-y igr:divide-border/70 igr:rounded-lg igr:bg-muted/50">
                                    {who.map((row) => {
                                        const name =
                                            row.kind === 'automatic'
                                                ? t('consumption.ai.automatic')
                                                : row.kind === 'others'
                                                  ? t('consumption.ai.others')
                                                  : row.kind === 'you' && row.name === null
                                                    ? t('consumption.ai.you')
                                                    : (row.name ?? t('consumption.ai.gone'));
                                        return (
                                            <li key={row.key} className="igr:grid igr:grid-cols-[auto_minmax(0,1fr)_auto] igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                                                {row.kind === 'automatic' ? (
                                                    <span className="igr:grid igr:size-7 igr:place-items-center igr:rounded-full igr:bg-card igr:text-muted-foreground igr:ring-1 igr:ring-border">
                                                        <Bot className="igr:size-3.5" aria-hidden />
                                                    </span>
                                                ) : (
                                                    <Avatar name={row.kind === 'others' ? '+' : name} seed={row.key} size="sm" />
                                                )}
                                                <div className="igr:grid igr:min-w-0 igr:gap-1">
                                                    <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2 igr:text-support">
                                                        <span className="igr:truncate">{name}</span>
                                                        {row.kind === 'you' && row.name !== null ? <Badge variant="secondary">{t('consumption.ai.youBadge')}</Badge> : null}
                                                    </span>
                                                    <Bar value={shareOf(row.part.cost_usd, ai.spent_usd)} />
                                                </div>
                                                <span className="igr:shrink-0 igr:text-right igr:text-caption igr:tabular-nums igr:text-muted-foreground">
                                                    <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{usd(row.part.cost_usd)}</span>
                                                    {t('consumption.ai.callsShort', { count: row.part.requests, n: formatNumber(row.part.requests, locale) })}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </section>
                        ) : null}

                        {ai.models.length > 1 ? (
                            <p className="igr:text-caption igr:text-muted-foreground">
                                {t('consumption.ai.models', { list: ai.models.map((m) => `${m.model} (${usd(m.cost_usd)})`).join(', ') })}
                            </p>
                        ) : null}
                    </>
                ) : (
                    <div className="igr:flex igr:flex-col igr:items-start igr:gap-3 igr:rounded-lg igr:bg-muted/50 igr:p-4 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between">
                        <div className="igr:flex igr:items-center igr:gap-3">
                            <IconTile icon={Bot} tone="violet" size="sm" />
                            <div>
                                <p className="igr:text-support igr:font-medium">{t('consumption.ai.none')}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">{t('consumption.ai.included')}</p>
                            </div>
                        </div>
                        <Button asChild size="sm" variant="outline" className="igr:shrink-0">
                            <Link to={`/w/${workspace.id}/bandeja/agente`}>
                                {t('consumption.ai.goAgent')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

/**
 * Lo de la clave del negocio (0.71.0): por proveedor y modelo, lo que va y a dónde llegaría al cierre. Lo cobra su
 * proveedor; OpenAI y Gemini son un estimado con la lista pública o con el precio que escribió en Ajustes → IA.
 */
function OwnKeySection({ own, locale }: { own: OwnAiUsage; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    return (
        <section className="igr:grid igr:gap-2">
            <div>
                <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                    {t('consumption.own.title')}
                    <span className="igr:tabular-nums igr:text-muted-foreground">{usd(own.usd)}</span>
                    {own.estimated ? <Badge variant="outline">{t('consumption.own.estimated')}</Badge> : null}
                </h3>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {own.projected_usd !== null && own.projected_usd > 0 ? t('consumption.own.helpPace', { value: usd(own.projected_usd) }) : t('consumption.own.help')}
                </p>
            </div>
            <ul className="igr:divide-y igr:divide-border/70 igr:rounded-lg igr:bg-muted/50">
                {own.providers.map((p) => (
                    <li key={p.provider} className="igr:grid igr:gap-1 igr:px-3 igr:py-2.5">
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:text-support">
                            <span className="igr:font-medium">{p.label}</span>
                            <span className="igr:font-medium igr:tabular-nums">{usd(p.cost_usd)}</span>
                        </div>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {p.models
                                .map((m) => `${m.model} · ${t('consumption.ai.callsShort', { count: m.requests, n: formatNumber(m.requests, locale) })} · ${usd(m.cost_usd)}`)
                                .join(' — ')}
                        </p>
                    </li>
                ))}
            </ul>
            {own.unpriced.length > 0 ? (
                <Callout
                    tone="warning"
                    action={
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/ia`}>{t('consumption.own.setPrice')}</Link>
                        </Button>
                    }
                >
                    {t('consumption.own.unpriced', { list: own.unpriced.map((u) => u.model).join(', ') })}
                </Callout>
            ) : null}
        </section>
    );
}

/**
 * El gasto de IA día por día (los días sin uso en cero y los que faltan del mes en gris), para ver los picos. Barras
 * propias y livianas: a esta escala (centavos de dólar) los ejes de la gráfica general redondean a dólares enteros.
 */
function DailyChart({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const rows = dailySeries(data);
    if (rows.length < 2) {
        return null;
    }
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const max = Math.max(...rows.map((r) => r.cost));
    const peak = rows.find((r) => r.cost === max);
    const future = Math.max(0, data.days.total - rows.length);
    return (
        <section className="igr:grid igr:gap-2">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <h3 className="igr:text-support igr:font-medium">{t('consumption.ai.byDay')}</h3>
                {peak !== undefined && max > 0 ? <span className="igr:text-caption igr:text-muted-foreground">{t('consumption.ai.peak', { value: usd(max), day: formatDay(peak.date, locale) })}</span> : null}
            </div>
            <div className="igr:relative igr:rounded-lg igr:bg-muted/40 igr:px-3 igr:pt-3 igr:pb-2">
                <div
                    role="img"
                    aria-label={peak !== undefined ? t('consumption.ai.byDayLabel', { value: usd(max), day: formatDay(peak.date, locale) }) : t('consumption.ai.byDay')}
                    className="igr:flex igr:h-32 igr:items-end igr:gap-[3px] igr:border-b igr:border-border"
                >
                    {rows.map((r) => (
                        <span
                            key={r.date}
                            title={`${formatDay(r.date, locale)} · ${usd(r.cost)}`}
                            className="igr:min-w-0 igr:flex-1 igr:rounded-t-[3px] igr:bg-primary/75 igr:transition-colors igr:hover:bg-primary"
                            style={{ height: `${max > 0 ? Math.max((r.cost / max) * 100, r.cost > 0 ? 3 : 0) : 0}%` }}
                        />
                    ))}
                    {Array.from({ length: future }, (_, i) => (
                        <span key={`f${i}`} aria-hidden className="igr:h-1 igr:min-w-0 igr:flex-1 igr:rounded-t-[3px] igr:bg-muted-foreground/15" />
                    ))}
                </div>
                <div aria-hidden className="igr:mt-1.5 igr:flex igr:justify-between igr:text-[11px] igr:text-muted-foreground igr:tabular-nums">
                    <span>1</span>
                    <span>{Math.ceil(data.days.total / 2)}</span>
                    <span>{data.days.total}</span>
                </div>
            </div>
        </section>
    );
}

function formatDay(iso: string, locale: string): string {
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
}

function WhatsAppCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: number | null) => (v === null ? '—' : formatMoney(v, data.currency, locale));
    const wa = channelRow(data, 'whatsapp');
    const calls = data.calls;
    const kindTotal = data.whatsapp.by_kind.reduce((sum, k) => sum + k.messages, 0);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <MessageCircle className="igr:size-4 igr:text-emerald-500" aria-hidden />
                    {t('consumption.wa.title')}
                </CardTitle>
                <CardDescription>{t('consumption.wa.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-6">
                {!data.whatsapp.connected ? (
                    <div className="igr:flex igr:flex-col igr:items-start igr:gap-3 igr:rounded-lg igr:bg-muted/50 igr:p-4 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between">
                        <div className="igr:flex igr:items-center igr:gap-3">
                            <IconTile icon={MessageCircle} tone="emerald" size="sm" />
                            <p className="igr:text-support igr:font-medium">{t('consumption.wa.notConnected')}</p>
                        </div>
                        <Button asChild size="sm" variant="outline" className="igr:shrink-0">
                            <Link to={`/w/${workspace.id}/conexiones`}>
                                {t('consumption.wa.connect')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <>
                        {data.whatsapp.by_meta ? <ByMeta meta={data.whatsapp.by_meta} estimate={money(wa.cost)} money={money} locale={locale} timezone={workspace.timezone} /> : null}
                        {data.whatsapp.by_kind.length > 0 ? (
                            <section className="igr:grid igr:gap-2">
                                <h3 className="igr:text-support igr:font-medium">{t('consumption.wa.byKind')}</h3>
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
                                                    <TD className="igr:min-w-36 igr:sm:min-w-48">
                                                        <div className="igr:grid igr:gap-0.5">
                                                            <span>{t(`consumption.kinds.${k.kind}`, { defaultValue: k.kind })}</span>
                                                            <span className="igr:text-caption igr:text-muted-foreground">{t(`consumption.kindsHelp.${k.kind}`, { defaultValue: '' })}</span>
                                                            <Bar value={shareOf(k.messages, kindTotal)} tone="emerald" className="igr:mt-1" />
                                                        </div>
                                                    </TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{formatNumber(k.messages, locale)}</TD>
                                                    <TD className="igr:text-right igr:font-medium igr:tabular-nums">{money(k.cost)}</TD>
                                                </TR>
                                            ))}
                                        </TBody>
                                    </Table>
                                </div>
                            </section>
                        ) : null}
                        {data.whatsapp.numbers.length > 0 || calls !== null ? (
                            <section className="igr:grid igr:gap-2">
                                <h3 className="igr:text-support igr:font-medium">{t('consumption.wa.byNumber')}</h3>
                                <ul className="igr:divide-y igr:divide-border/70 igr:rounded-lg igr:bg-muted/50">
                                    {data.whatsapp.numbers.map((n) => (
                                        <li key={n.id} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:px-3 igr:py-2.5 igr:text-support">
                                            <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                                                <span className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', n.official ? 'igr:bg-success' : 'igr:bg-muted-foreground/50')} aria-hidden />
                                                <span className="igr:grid igr:min-w-0">
                                                    <span className="igr:truncate igr:font-medium">{n.name}</span>
                                                    <span className="igr:text-caption igr:text-muted-foreground">
                                                        {[n.identity, n.official ? t('consumption.wa.official') : t('consumption.wa.unofficial')].filter(Boolean).join(' · ')}
                                                    </span>
                                                </span>
                                            </span>
                                            <span className="igr:text-right igr:tabular-nums">
                                                <span className="igr:font-medium">{n.official ? money(n.cost) : t('consumption.wa.noMetaCost')}</span>
                                                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                                    {t('consumption.wa.messagesCount', { count: n.messages, n: formatNumber(n.messages, locale) })}
                                                </span>
                                                {n.meta && n.meta.cost !== null ? (
                                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('consumption.wa.byMeta.number', { value: money(n.meta.cost) })}</span>
                                                ) : null}
                                            </span>
                                        </li>
                                    ))}
                                    {calls !== null ? (
                                        <li className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:px-3 igr:py-2.5 igr:text-support">
                                            <span className="igr:flex igr:items-center igr:gap-3">
                                                <Phone className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                                                {t('consumption.wa.calls', { count: calls.answered, n: formatNumber(calls.answered, locale), minutes: formatNumber(Math.ceil(calls.talk_seconds / 60), locale) })}
                                            </span>
                                            <span className="igr:font-medium igr:tabular-nums">{calls.cost === null ? '—' : formatMoney(calls.cost, calls.currency, locale)}</span>
                                        </li>
                                    ) : null}
                                </ul>
                            </section>
                        ) : null}
                        {wa.messages === 0 && data.whatsapp.by_kind.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('consumption.wa.noneYet')}</p> : null}
                        <div className="igr:grid igr:gap-1">
                            {data.whatsapp.official ? <p className="igr:text-caption igr:text-muted-foreground">{t('consumption.wa.metaNote', { free: formatNumber(data.whatsapp.free_service, locale) })}</p> : null}
                            {data.whatsapp.unofficial ? <p className="igr:text-caption igr:text-muted-foreground">{t('consumption.wa.unofficialNote')}</p> : null}
                        </div>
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
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:text-body">{t('consumption.other.title')}</CardTitle>
                <CardDescription>{t('consumption.other.description')}</CardDescription>
            </CardHeader>
            <CardContent>
                <ul className="igr:divide-y igr:divide-border/70 igr:rounded-lg igr:bg-muted/50 igr:text-support">
                    {rows.map((c) => (
                        <li key={c.channel} className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:px-3 igr:py-2.5">
                            <span className="igr:grid">
                                <span className="igr:font-medium">{t(`consumption.channels.${c.channel}`, { defaultValue: c.channel })}</span>
                                <span className="igr:text-caption igr:text-muted-foreground">{t('consumption.wa.messagesCount', { count: c.messages, n: formatNumber(c.messages, locale) })}</span>
                            </span>
                            <span className="igr:font-medium igr:tabular-nums">{c.cost === null ? '—' : formatMoney(c.cost, data.currency, locale)}</span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

/** Los meses de antes con una barra por mes (IA y mensajes, en dólares para poder sumarlos) y lo de cada uno al lado. */
function HistoryCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const rows = historyRows(data.history);
    if (rows.every((r) => r.ai_usd === 0 && r.messages_usd === 0)) {
        return null;
    }
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:text-body">{t('consumption.history.title')}</CardTitle>
                <div className="igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <span aria-hidden className="igr:size-2 igr:rounded-sm igr:bg-violet-500" />
                        {t('consumption.history.ai')}
                    </span>
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <span aria-hidden className="igr:size-2 igr:rounded-sm igr:bg-emerald-500" />
                        {t('consumption.history.messages')}
                    </span>
                </div>
            </CardHeader>
            <CardContent>
                <ul className="igr:grid igr:gap-3">
                    {rows.map((r) => (
                        <li key={r.month} aria-current={r.month === data.month ? 'true' : undefined} className={cn('igr:grid igr:gap-1.5 igr:rounded-lg igr:px-2 igr:py-1.5', r.month === data.month && 'igr:bg-muted/60')}>
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2 igr:text-support">
                                <span className="igr:font-medium igr:first-letter:uppercase">{formatPeriod(r.month, locale)}</span>
                                <span className="igr:text-caption igr:tabular-nums igr:text-muted-foreground">
                                    {formatMoney(r.ai_usd, 'USD', locale)} · {r.messages === null ? formatMoney(r.messages_usd, 'USD', locale) : formatMoney(r.messages, data.currency, locale)}
                                </span>
                            </div>
                            <span aria-hidden className="igr:flex igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                                <span className="igr:flex igr:h-full igr:overflow-hidden igr:rounded-full" style={{ width: `${Math.max(r.share * 100, r.share > 0 ? 2 : 0)}%` }}>
                                    <span className="igr:h-full igr:bg-violet-500" style={{ width: `${r.aiShare * 100}%` }} />
                                    <span className="igr:h-full igr:flex-1 igr:bg-emerald-500" />
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

/** El estimado junto a lo que dice Meta (0.80.0): el estimado está al momento y lo de Meta llega cada noche. */
function ByMeta({ meta, estimate, money, locale, timezone }: { meta: MetaFigure; estimate: string; money: (v: number | null) => string; locale: string; timezone: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:grid igr:gap-1.5">
            <dl className="igr:grid igr:grid-cols-2 igr:gap-px igr:overflow-hidden igr:rounded-lg igr:bg-border/70">
                <Figure label={t('consumption.wa.byMeta.estimate')} value={estimate} />
                <Figure label={t('consumption.wa.byMeta.title')} value={money(meta.cost)} />
            </dl>
            <p className="igr:text-caption igr:text-muted-foreground">
                {meta.missing ? t(`consumption.wa.byMeta.missing.${meta.missing}`) : t('consumption.wa.byMeta.help', { when: formatDateTime(meta.synced_at, locale, timezone) })}
            </p>
        </div>
    );
}

function Figure({ label, value, help }: { label: string; value: string; help?: string }) {
    return (
        <div className="igr:bg-card igr:px-3.5 igr:py-3">
            <dt className="igr:truncate igr:text-caption igr:text-muted-foreground" title={help}>
                {label}
            </dt>
            <dd className="igr:mt-0.5 igr:text-body igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

function Bar({ value, tone = 'brand', className }: { value: number; tone?: 'brand' | 'emerald'; className?: string }) {
    return (
        <span className={cn('igr:block igr:h-1 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted', className)} aria-hidden>
            <span className={cn('igr:block igr:h-full igr:rounded-full', tone === 'emerald' ? 'igr:bg-emerald-500/80' : 'igr:bg-primary/70')} style={{ width: `${Math.max(value * 100, value > 0 ? 2 : 0)}%` }} />
        </span>
    );
}
