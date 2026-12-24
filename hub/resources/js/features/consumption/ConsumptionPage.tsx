import { Bot, Gauge, MessageCircle, Phone, Sparkles } from 'lucide-react';
import { type ReactNode, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CARD_ROW, CARD_ROW_LINK, CARD_ROWS, Card, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Select } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { aiUnavailableNotice } from '@/features/agent/aiUnavailable';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import {
    type AiConsumption,
    type Consumption,
    type MetaFigure,
    type OwnAiUsage,
    aiOff,
    aiPaidBy,
    aiStopped,
    budgetTone,
    channelRow,
    closingState,
    dailySeries,
    hasAi,
    hasMetaDetail,
    historyRows,
    metaBill,
    otherChannels,
    shareOf,
    tokensOf,
    useConsumption,
    usesEstimates,
    whoUsedAi,
} from './api';
import { useSavings } from './savings';
import { SavingsSection } from './SavingsSection';

/*
 * Un color por lo que se gasta en toda la pantalla: la IA en su violeta y los mensajes en verde. Así la barra de arriba, los
 * días y la historia se leen juntos.
 */
const AI_COLOR = 'igr:bg-ai-icon';
const MESSAGES_COLOR = 'igr:bg-chart-3';

/** «Consumo» (0.40.0): la IA y los mensajes del mes, con lo que se paga a cada quien. */
export function ConsumptionPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const month = params.get('mes');
    const query = useConsumption(workspace.id, month);
    useSavings(workspace.id); // a la vez que el mes: al llegar no empuja la página
    const locale = workspace.locale;
    // Al tocar un mes de «Mes a mes» (abajo) se ve desde arriba: sus cifras están en el comienzo de la página.
    const box = useStepFocus(month ?? '');

    return (
        <div ref={box}>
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
            <StaleLine query={query} />
            {blockedByError(query) ? (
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
    const ai = hasAi(data.ai);
    const meta = hasMetaDetail(data);
    const history = historyRows(data.history).some((r) => r.ai_usd > 0 || r.messages_usd > 0);
    const other = otherChannels(data).length > 0;
    const side = history || other;
    return (
        <div className="igr:grid igr:gap-4 igr:sm:gap-6">
            <AiStopped data={data} />
            {/* Lo que va del mes frente al tope y a dónde llegaría al cierre, de un vistazo. Con el mes en cero no hay más que decir. */}
            <MonthHero data={data} locale={locale} />
            {data.current ? <SavingsSection locale={locale} /> : null}
            {ai || meta || side ? (
                <div className={cn('igr:grid igr:items-start igr:gap-4 igr:sm:gap-6', (ai || meta) && side && 'igr:xl:grid-cols-[minmax(0,1fr)_21rem]')}>
                    {ai || meta ? (
                        <div className="igr:grid igr:min-w-0 igr:gap-4 igr:sm:gap-6">
                            {ai ? <AiCard ai={data.ai} data={data} locale={locale} /> : null}
                            {meta ? <WhatsAppCard data={data} locale={locale} /> : null}
                        </div>
                    ) : null}
                    {side ? (
                        <div className="igr:grid igr:min-w-0 igr:gap-4 igr:sm:gap-6">
                            {history ? <HistoryCard data={data} locale={locale} /> : null}
                            {other ? <OtherChannelsCard data={data} locale={locale} /> : null}
                        </div>
                    ) : null}
                </div>
            ) : null}
            {usesEstimates(data) ? (
                <p className="igr:max-w-prose igr:text-caption igr:text-muted-foreground">
                    {t('consumption.fxNote', { currency: data.currency })}
                    {data.meta.fx.source !== null && data.meta.attribution_url !== null ? (
                        <>
                            {' '}
                            <a className="igr:underline igr:underline-offset-2" href={data.meta.attribution_url} target="_blank" rel="noopener noreferrer">
                                {data.meta.fx.source}
                            </a>
                        </>
                    ) : null}
                </p>
            ) : null}
        </div>
    );
}

/** Un apartado dentro de una tarjeta: su título, una línea de apoyo si hace falta y lo que va, separado por la línea de pelo. */
function Part({ title, hint, aside, children }: { title: ReactNode; hint?: ReactNode; aside?: ReactNode; children: ReactNode }) {
    const id = useId();
    return (
        <section aria-labelledby={id} className="igr:border-t">
            <div className="igr:grid igr:gap-0.5 igr:px-4 igr:pt-4 igr:pb-3 igr:sm:px-5">
                <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-4">
                    <h3 id={id} className="igr:text-support igr:font-semibold">
                        {title}
                    </h3>
                    {aside ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{aside}</span> : null}
                </div>
                {hint ? <p className="igr:max-w-prose igr:text-caption igr:text-muted-foreground">{hint}</p> : null}
            </div>
            {children}
        </section>
    );
}

/** Lo que queda sin prender (la IA, WhatsApp): qué falta y el botón que lo resuelve, o a quién pedírselo. */
function Missing({ text, to, action, ask }: { text: ReactNode; to?: string; action?: ReactNode; ask?: ReactNode }) {
    return (
        <>
            <p className="igr:max-w-prose igr:text-support igr:text-muted-foreground">{text}</p>
            {to !== undefined ? (
                <Button asChild size="sm" variant="outline" className="igr:justify-self-start">
                    <Link to={to}>{action}</Link>
                </Button>
            ) : ask ? (
                <p className="igr:text-caption igr:text-muted-foreground">{ask}</p>
            ) : null}
        </>
    );
}

/** Por qué no hay consumo, según lo que falta (`AiAvailability` en el hub). */
const OFF_TEXT: Record<string, string> = { own_key: 'consumption.ai.offOwnKey', own_models: 'consumption.ai.offOwnModels', plan: 'consumption.ai.offPlan' };

function AiOff({ ai }: { ai: AiConsumption }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const notice = aiUnavailableNotice(ai.reason, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace'));
    return (
        <Missing
            text={t(OFF_TEXT[ai.reason ?? ''] ?? 'consumption.ai.off')}
            to={notice.action ? `/w/${workspace.id}/${notice.action.to}` : undefined}
            action={notice.action ? t(notice.action.label) : undefined}
            ask={t(notice.ask ?? 'consumption.ai.offAsk')}
        />
    );
}

/** Se usó este mes y ya no responde: el motivo de verdad (el tope, el plan o la clave propia) y dónde se arregla. */
function AiStopped({ data }: { data: Consumption }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    if (!aiStopped(data)) {
        return null;
    }
    const reason = data.ai.reason ?? 'disabled';
    const notice = aiUnavailableNotice(reason, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace'));
    return (
        <Callout
            tone="warning"
            title={t('consumption.ai.stopped')}
            action={
                notice.action ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${notice.action.to}`}>{t(notice.action.label)}</Link>
                    </Button>
                ) : undefined
            }
        >
            {reason === 'budget' ? t('consumption.ai.budgetReached') : t(notice.body)}
            {notice.ask ? ` ${t(notice.ask)}` : null}
        </Callout>
    );
}

/** El mes de un vistazo: la IA frente a su tope y lo de Meta frente a su cierre, con el día del mes en que vamos. */
function MonthHero({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const money = (v: number | null) => (v === null ? '—' : formatMoney(v, data.currency, locale));
    const ai = data.ai;
    const meta = metaBill(data);
    const wa = channelRow(data, 'whatsapp');
    const tone = budgetTone(ai.pct);
    // El tope es de la IA que paga la plataforma: sin ella no hay «US$0 de US$80» (0.81.0).
    const budget = ai.configured ? ai.budget_usd : 0;
    const paidBy = aiPaidBy(ai);
    const metaClosing = closingState(meta.projected, data.current);
    const metaDetail = hasMetaDetail(data);
    const noNumber = !data.whatsapp.connected && !metaDetail && wa.messages === 0;
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:flex igr:items-center igr:gap-3 igr:border-b igr:bg-muted/40 igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                {data.current ? (
                    <>
                        <span className="igr:shrink-0 igr:tabular-nums">{t('consumption.hero.day', { day: data.days.elapsed, total: data.days.total })}</span>
                        <Progress value={shareOf(data.days.elapsed, data.days.total)} className="igr:max-w-40" label={t('consumption.hero.dayLabel')} />
                    </>
                ) : (
                    <span>{t('consumption.hero.closed')}</span>
                )}
            </div>
            <div className="igr:grid igr:divide-y igr:lg:grid-cols-2 igr:lg:divide-x igr:lg:divide-y-0">
                <section aria-labelledby="consumo-ia" className="igr:grid igr:content-start igr:gap-3 igr:p-4 igr:sm:p-5">
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <Sparkles className="igr:size-4 igr:shrink-0 igr:text-ai-icon" aria-hidden />
                        <h2 id="consumo-ia" className="igr:text-support igr:font-semibold">
                            {t('consumption.stat.ai')}
                        </h2>
                        {paidBy !== 'none' ? <span className="igr:ml-auto igr:text-right igr:text-caption igr:text-muted-foreground">{t(paidBy === 'plan' ? 'consumption.hero.included' : 'consumption.hero.ownKey')}</span> : null}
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
                    {budget > 0 && hasAi(ai) ? (
                        <>
                            <Meter
                                value={shareOf(Math.max(0, ai.spent_usd - (ai.own_usd ?? 0)), ai.budget_usd)}
                                projected={ai.projected_usd !== null && ai.projected_usd > 0 ? ai.projected_usd / ai.budget_usd : null}
                                tone={tone}
                                color={AI_COLOR}
                                label={t('consumption.ai.ofBudgetPct', { budget: usd(ai.budget_usd), pct: ai.pct ?? 0 })}
                            />
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                <span className={cn('igr:tabular-nums', tone !== 'ok' && 'igr:font-medium igr:text-warning')}>{t('consumption.hero.used', { pct: ai.pct ?? 0 })}</span>
                                {ai.projected_usd !== null && ai.projected_usd > 0 ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        <span aria-hidden className={cn('igr:h-2 igr:w-3 igr:rounded-sm igr:opacity-30', AI_COLOR)} />
                                        {t('consumption.hero.projectedKey')}
                                    </span>
                                ) : null}
                            </div>
                        </>
                    ) : null}
                    {!hasAi(ai) && paidBy !== 'none' ? (
                        <p className="igr:text-support igr:text-muted-foreground">
                            {t(data.current ? 'consumption.ai.none' : 'consumption.ai.noneClosed')}
                            {paidBy === 'own' ? ` ${t('consumption.ai.ownPays')}` : null}{' '}
                            <Link to={`/w/${workspace.id}/bandeja/agente`} className="igr:font-medium igr:text-primary igr:hover:underline">
                                {t('consumption.ai.goAgent')}
                            </Link>
                        </p>
                    ) : null}
                    {ai.projected_usd !== null && ai.projected_usd > 0 ? (
                        <p className={cn('igr:text-support', ai.budget_day !== null ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                            {ai.budget_day !== null
                                ? t('consumption.ai.budgetDay', { day: ai.budget_day, value: usd(ai.projected_usd) })
                                : t('consumption.ai.projected', { value: usd(ai.projected_usd) })}
                        </p>
                    ) : null}
                    {(ai.own_usd ?? 0) > 0 && paidBy !== 'own' ? (
                        <p className="igr:text-support igr:text-muted-foreground">
                            {ai.own?.projected_usd !== null && ai.own?.projected_usd !== undefined && ai.own.projected_usd > 0
                                ? t('consumption.ai.ownKeyPace', { value: usd(ai.own_usd ?? 0), projected: usd(ai.own.projected_usd) })
                                : t('consumption.ai.ownKey', { value: usd(ai.own_usd ?? 0) })}
                        </p>
                    ) : null}
                </section>
                <section aria-labelledby="consumo-meta" className="igr:grid igr:content-start igr:gap-3 igr:p-4 igr:sm:p-5">
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <MessageCircle className="igr:size-4 igr:shrink-0 igr:text-chart-3" aria-hidden />
                        <h2 id="consumo-meta" className="igr:text-support igr:font-semibold">
                            {t('consumption.stat.meta')}
                        </h2>
                        <span className="igr:ml-auto igr:text-right igr:text-caption igr:text-muted-foreground">{t('consumption.hero.paidToMeta')}</span>
                    </div>
                    {noNumber ? (
                        <Missing text={t('consumption.wa.notConnected')} to={`/w/${workspace.id}/conexiones`} action={t('consumption.wa.connect')} />
                    ) : (
                        <>
                            <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2 igr:tabular-nums">
                                <span className="igr:text-figure igr:font-semibold">{money(meta.spent)}</span>
                                <span className="igr:text-support igr:text-muted-foreground">{t('consumption.stat.metaHint', { count: wa.messages, n: formatNumber(wa.messages, locale) })}</span>
                            </p>
                            {metaClosing === 'pace' && meta.spent !== null && meta.projected !== null ? (
                                <>
                                    <Meter value={shareOf(meta.spent, meta.projected)} projected={1} tone="ok" color={MESSAGES_COLOR} label={t('consumption.hero.metaPace', { value: money(meta.projected) })} />
                                    <p className="igr:text-support igr:text-muted-foreground">{t('consumption.hero.metaPace', { value: money(meta.projected) })}</p>
                                </>
                            ) : (
                                <p className="igr:max-w-prose igr:text-support igr:text-muted-foreground">
                                    {metaClosing === 'none' ? t('consumption.hero.metaNone') : t(`consumption.stat.closing_${metaClosing === 'pace' ? 'early' : metaClosing}`)}
                                    {/* Con un número no oficial Meta no cobra nunca: se dice aquí, porque abajo no hay detalle. */}
                                    {!metaDetail && data.whatsapp.unofficial ? ` ${t('consumption.wa.unofficialNote')}` : null}
                                </p>
                            )}
                        </>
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
function Meter({ value, projected, tone, color, label }: { value: number; projected: number | null; tone: 'ok' | 'warning' | 'critical'; color: string; label: string }) {
    const pct = Math.round(Math.max(0, Math.min(1, value)) * 100);
    const ahead = projected === null ? 0 : Math.max(0, Math.min(1, projected)) * 100;
    const over = projected !== null && projected > 1;
    return (
        <div role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct} aria-label={label} className="igr:relative igr:h-2 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted">
            {ahead > 0 ? <span aria-hidden className={cn('igr:absolute igr:inset-y-0 igr:left-0 igr:rounded-full igr:opacity-30', over ? 'igr:bg-destructive-icon' : color)} style={{ width: `${ahead}%` }} /> : null}
            <span
                aria-hidden
                className={cn('igr:absolute igr:inset-y-0 igr:left-0 igr:rounded-full igr:transition-[width] igr:duration-500', tone === 'critical' ? 'igr:bg-destructive-icon' : tone === 'warning' ? 'igr:bg-warning-icon' : color)}
                style={{ width: `${Math.max(pct, value > 0 ? 1.5 : 0)}%` }}
            />
        </div>
    );
}

function AiCard({ ai, data, locale }: { ai: AiConsumption; data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const who = whoUsedAi(ai);
    const featureName = (key: string) => t(`intelligence.features.${key}`, { defaultValue: key });
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('consumption.ai.title')} description={t('consumption.ai.description')} />
            <FigureStrip bleed label={t('consumption.ai.title')}>
                <FigureItem label={t('consumption.ai.requests')} value={formatNumber(ai.requests, locale)} />
                <FigureItem label={t('consumption.ai.tokensIn')} value={formatNumber(ai.tokens_in + ai.cache_read + ai.cache_write, locale)} help={t('consumption.ai.tokensHelp')} />
                <FigureItem label={t('consumption.ai.tokensOut')} value={formatNumber(ai.tokens_out, locale)} />
                <FigureItem label={t('consumption.ai.cached')} value={formatNumber(ai.cache_read, locale)} help={t('consumption.ai.cachedHelp')} />
            </FigureStrip>

            <DailyChart data={data} locale={locale} />

            <Part title={t('consumption.ai.byFeature')}>
                <div className="igr:border-t">
                    <Table aria-label={t('consumption.ai.byFeature')}>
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
                                            <span className="igr:font-medium">{featureName(f.feature)}</span>
                                            <Bar value={shareOf(f.cost_usd, ai.spent_usd)} color={AI_COLOR} />
                                        </div>
                                    </TD>
                                    <TD className="igr:text-right igr:text-muted-foreground igr:tabular-nums">{formatNumber(f.requests, locale)}</TD>
                                    <TD className="igr:text-right igr:text-muted-foreground igr:tabular-nums igr:max-sm:hidden">{formatNumber(tokensOf(f), locale)}</TD>
                                    <TD className="igr:text-right igr:font-medium igr:tabular-nums">{usd(f.cost_usd)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </div>
            </Part>

            {ai.own && ai.own.providers.length > 0 ? <OwnKeySection own={ai.own} locale={locale} /> : null}

            {who.length > 0 ? (
                <Part title={t('consumption.ai.who')} hint={t(ai.people === null ? 'consumption.ai.whoHelpMine' : 'consumption.ai.whoHelp')}>
                    <ul className={CARD_ROWS}>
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
                                <li key={row.key} className={CARD_ROW}>
                                    {row.kind === 'automatic' ? (
                                        <span className="igr:grid igr:size-7 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-ai-soft igr:text-ai-icon">
                                            <Bot className="igr:size-3.5" aria-hidden />
                                        </span>
                                    ) : (
                                        <Avatar name={row.kind === 'others' ? '+' : name} seed={row.key} size="sm" />
                                    )}
                                    <div className="igr:grid igr:min-w-0 igr:flex-1 igr:gap-1">
                                        <span className="igr:text-support igr:font-medium igr:break-words">
                                            {name}
                                            {row.kind === 'you' && row.name !== null ? <span className="igr:font-normal igr:text-muted-foreground"> · {t('consumption.ai.youBadge')}</span> : null}
                                        </span>
                                        <Bar value={shareOf(row.part.cost_usd, ai.spent_usd)} color={AI_COLOR} />
                                    </div>
                                    <span className="igr:shrink-0 igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                        <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{usd(row.part.cost_usd)}</span>
                                        {t('consumption.ai.callsShort', { count: row.part.requests, n: formatNumber(row.part.requests, locale) })}
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                </Part>
            ) : null}

            {ai.models.length > 1 ? (
                <p className="igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                    {t('consumption.ai.models', { list: ai.models.map((m) => `${m.model} (${usd(m.cost_usd)})`).join(', ') })}
                </p>
            ) : null}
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
        <Part
            title={t('consumption.own.title')}
            aside={[usd(own.usd), own.estimated ? t('consumption.own.estimated') : null].filter(Boolean).join(' · ')}
            hint={own.projected_usd !== null && own.projected_usd > 0 ? t('consumption.own.helpPace', { value: usd(own.projected_usd) }) : t('consumption.own.help')}
        >
            <ul className={CARD_ROWS}>
                {own.providers.map((p) => (
                    <li key={p.provider} className={cn(CARD_ROW, 'igr:items-start')}>
                        <div className="igr:grid igr:min-w-0 igr:flex-1 igr:gap-0.5">
                            <span className="igr:text-support igr:font-medium">{p.label}</span>
                            <ul className="igr:grid igr:gap-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                {p.models.map((m) => (
                                    <li key={m.model} className="igr:break-words">
                                        {[m.model, t('consumption.ai.callsShort', { count: m.requests, n: formatNumber(m.requests, locale) }), p.models.length > 1 ? usd(m.cost_usd) : null].filter(Boolean).join(' · ')}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <span className="igr:shrink-0 igr:text-support igr:font-medium igr:tabular-nums">{usd(p.cost_usd)}</span>
                    </li>
                ))}
            </ul>
            {own.unpriced.length > 0 ? (
                <div className="igr:px-4 igr:pb-4 igr:sm:px-5">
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
                </div>
            ) : null}
        </Part>
    );
}

/**
 * El gasto de IA día por día (los días sin uso en cero y los que faltan del mes en gris), para ver los picos. Barras
 * propias y livianas: a esta escala (centavos de dólar) los ejes de la gráfica general redondean a dólares enteros.
 */
function DailyChart({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const rows = dailySeries(data);
    const max = Math.max(0, ...rows.map((r) => r.cost));
    if (rows.length < 2 || max <= 0) {
        return null;
    }
    const usd = (v: number) => formatMoney(v, 'USD', locale);
    const peak = rows.find((r) => r.cost === max);
    const future = Math.max(0, data.days.total - rows.length);
    return (
        <Part title={t('consumption.ai.byDay')} aside={peak ? t('consumption.ai.peak', { value: usd(max), day: formatDay(peak.date, locale) }) : null}>
            <div className="igr:px-4 igr:pb-4 igr:sm:px-5">
                <div
                    role="img"
                    aria-label={peak ? t('consumption.ai.byDayLabel', { value: usd(max), day: formatDay(peak.date, locale) }) : t('consumption.ai.byDay')}
                    className="igr:flex igr:h-28 igr:items-end igr:gap-[3px] igr:border-b"
                >
                    {rows.map((r) => (
                        <span
                            key={r.date}
                            title={`${formatDay(r.date, locale)} · ${usd(r.cost)}`}
                            className={cn('igr:min-w-0 igr:flex-1 igr:rounded-t-[3px] igr:opacity-85 igr:transition-opacity igr:hover:opacity-100', AI_COLOR)}
                            style={{ height: `${Math.max((r.cost / max) * 100, r.cost > 0 ? 3 : 0)}%` }}
                        />
                    ))}
                    {Array.from({ length: future }, (_, i) => (
                        <span key={`f${i}`} aria-hidden className="igr:h-1 igr:min-w-0 igr:flex-1 igr:rounded-t-[3px] igr:bg-muted-foreground/15" />
                    ))}
                </div>
                <div aria-hidden className="igr:mt-1.5 igr:flex igr:justify-between igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    <span>1</span>
                    <span>{Math.ceil(data.days.total / 2)}</span>
                    <span>{data.days.total}</span>
                </div>
            </div>
        </Part>
    );
}

function formatDay(iso: string, locale: string): string {
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
}

function WhatsAppCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: number | null) => (v === null ? '—' : formatMoney(v, data.currency, locale));
    const calls = data.calls;
    const kindTotal = data.whatsapp.by_kind.reduce((sum, k) => sum + k.messages, 0);

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('consumption.wa.title')} description={t('consumption.wa.description')} />
            {data.whatsapp.by_meta ? <ByMeta meta={data.whatsapp.by_meta} estimate={money(channelRow(data, 'whatsapp').cost)} money={money} locale={locale} timezone={workspace.timezone} /> : null}
            {data.whatsapp.by_kind.length > 0 ? (
                <Part title={t('consumption.wa.byKind')}>
                    <div className="igr:border-t">
                        <Table aria-label={t('consumption.wa.byKind')}>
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
                                                <span className="igr:font-medium">{t(`consumption.kinds.${k.kind}`, { defaultValue: k.kind })}</span>
                                                <span className="igr:text-caption igr:text-muted-foreground">{t(`consumption.kindsHelp.${k.kind}`, { defaultValue: '' })}</span>
                                                <Bar value={shareOf(k.messages, kindTotal)} color={MESSAGES_COLOR} className="igr:mt-1" />
                                            </div>
                                        </TD>
                                        <TD className="igr:text-right igr:text-muted-foreground igr:tabular-nums">{formatNumber(k.messages, locale)}</TD>
                                        <TD className="igr:text-right igr:font-medium igr:tabular-nums">{money(k.cost)}</TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                    </div>
                </Part>
            ) : null}
            {data.whatsapp.numbers.length > 0 || calls !== null ? (
                <Part title={t('consumption.wa.byNumber')}>
                    <ul className={CARD_ROWS}>
                        {data.whatsapp.numbers.map((n) => (
                            <li key={n.id} className={CARD_ROW}>
                                <StatusDot tone={n.official ? 'success' : 'muted'} />
                                <span className="igr:grid igr:min-w-0 igr:flex-1">
                                    <span className="igr:text-support igr:font-medium igr:break-words">{n.name}</span>
                                    <span className="igr:text-caption igr:text-muted-foreground">
                                        {[n.identity, n.official ? t('consumption.wa.official') : t('consumption.wa.unofficial')].filter(Boolean).join(' · ')}
                                    </span>
                                </span>
                                <span className="igr:shrink-0 igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                    <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{n.official ? money(n.cost) : t('consumption.wa.noMetaCost')}</span>
                                    {t('consumption.wa.messagesCount', { count: n.messages, n: formatNumber(n.messages, locale) })}
                                    {n.meta && n.meta.cost !== null ? <span className="igr:block">{t('consumption.wa.byMeta.number', { value: money(n.meta.cost) })}</span> : null}
                                </span>
                            </li>
                        ))}
                        {calls !== null ? (
                            <li className={CARD_ROW}>
                                <Phone className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1 igr:text-support">
                                    {t('consumption.wa.calls', { count: calls.answered, n: formatNumber(calls.answered, locale), minutes: formatNumber(Math.ceil(calls.talk_seconds / 60), locale) })}
                                </span>
                                <span className="igr:shrink-0 igr:text-support igr:font-medium igr:tabular-nums">{calls.cost === null ? '—' : formatMoney(calls.cost, calls.currency, locale)}</span>
                            </li>
                        ) : null}
                    </ul>
                </Part>
            ) : null}
            {data.whatsapp.official || data.whatsapp.unofficial ? (
                <div className="igr:grid igr:gap-1 igr:border-t igr:bg-muted/40 igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                    {data.whatsapp.official ? <p className="igr:max-w-prose">{t('consumption.wa.metaNote', { free: formatNumber(data.whatsapp.free_service, locale) })}</p> : null}
                    {data.whatsapp.unofficial ? <p className="igr:max-w-prose">{t('consumption.wa.unofficialNote')}</p> : null}
                </div>
            ) : null}
        </Card>
    );
}

function OtherChannelsCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('consumption.other.title')} description={t('consumption.other.description')} />
            <ul className={CARD_ROWS}>
                {otherChannels(data).map((c) => (
                    <li key={c.channel} className={CARD_ROW}>
                        <span className="igr:grid igr:min-w-0 igr:flex-1">
                            <span className="igr:text-support igr:font-medium">{t(`consumption.channels.${c.channel}`, { defaultValue: c.channel })}</span>
                            <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('consumption.wa.messagesCount', { count: c.messages, n: formatNumber(c.messages, locale) })}</span>
                        </span>
                        <span className="igr:shrink-0 igr:text-support igr:font-medium igr:tabular-nums">{c.cost === null ? '—' : formatMoney(c.cost, data.currency, locale)}</span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

/** Mes a mes: una barra por mes (IA y mensajes, en dólares para poder sumarlos) y lo de cada uno al lado. Cada mes se abre. */
function HistoryCard({ data, locale }: { data: Consumption; locale: string }) {
    const { t } = useTranslation();
    const [params] = useSearchParams();
    const key = (color: string) => <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-sm', color)} />;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={t('consumption.history.title')}
                description={
                    <span className="igr:flex igr:flex-wrap igr:gap-x-4 igr:text-caption">
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                            {key(AI_COLOR)}
                            {t('consumption.history.ai')}
                        </span>
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                            {key(MESSAGES_COLOR)}
                            {t('consumption.history.messages')}
                        </span>
                    </span>
                }
            />
            <ul className={CARD_ROWS}>
                {historyRows(data.history).map((r) => {
                    const next = new URLSearchParams(params);
                    next.set('mes', r.month);
                    const here = r.month === data.month;
                    return (
                        <li key={r.month}>
                            <Link to={`?${next.toString()}`} replace aria-current={here ? 'true' : undefined} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:grid igr:gap-1.5', here && 'igr:bg-muted/60')}>
                                <span className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-3 igr:text-support">
                                    <span className={cn('igr:first-letter:uppercase', here && 'igr:font-medium')}>{formatPeriod(r.month, locale)}</span>
                                    <span className="igr:flex igr:gap-x-3 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                            {key(AI_COLOR)}
                                            {formatMoney(r.ai_usd, 'USD', locale)}
                                        </span>
                                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                            {key(MESSAGES_COLOR)}
                                            {r.messages === null ? formatMoney(r.messages_usd, 'USD', locale) : formatMoney(r.messages, data.currency, locale)}
                                        </span>
                                    </span>
                                </span>
                                <span aria-hidden className="igr:flex igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                                    <span className="igr:flex igr:h-full igr:overflow-hidden igr:rounded-full" style={{ width: `${Math.max(r.share * 100, r.share > 0 ? 2 : 0)}%` }}>
                                        <span className={cn('igr:h-full', AI_COLOR)} style={{ width: `${r.aiShare * 100}%` }} />
                                        <span className={cn('igr:h-full igr:flex-1', MESSAGES_COLOR)} />
                                    </span>
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

/** El estimado junto a lo que dice Meta (0.80.0): el estimado está al momento y lo de Meta llega cada noche. */
function ByMeta({ meta, estimate, money, locale, timezone }: { meta: MetaFigure; estimate: string; money: (v: number | null) => string; locale: string; timezone: string }) {
    const { t } = useTranslation();
    return (
        <>
            <FigureStrip bleed>
                <FigureItem label={t('consumption.wa.byMeta.estimate')} value={estimate} />
                <FigureItem label={t('consumption.wa.byMeta.title')} value={money(meta.cost)} />
            </FigureStrip>
            <p className="igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                {meta.missing ? t(`consumption.wa.byMeta.missing.${meta.missing}`) : t('consumption.wa.byMeta.help', { when: formatDateTime(meta.synced_at, locale, timezone) })}
            </p>
        </>
    );
}

function Bar({ value, color, className }: { value: number; color: string; className?: string }) {
    return (
        <span className={cn('igr:block igr:h-1 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted', className)} aria-hidden>
            <span className={cn('igr:block igr:h-full igr:rounded-full', color)} style={{ width: `${Math.max(value * 100, value > 0 ? 2 : 0)}%` }} />
        </span>
    );
}
