import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { LockedState } from '@/components/ui/locked-state';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { blockedByError } from '@/lib/staleQuery';
import { useLostSales, type LostSalesSummary } from './api';
import { LOST_RANGES, causeBreakdown, estimateShare, hasRecoveries, lostSource, parseCause, parseDays, type LostCause, type LostDays } from './logic';

/**
 * «Ventas que se quedaron en los chats» (0.50.0, modulos.md M11): `ventas-sin-cerrar?dias=&causa=`. Cuántos chats con
 * intención de compra no cerraron, cuánto valían y por qué (`GET inbox/lost-sales`), y debajo la lista de «Escribirles
 * uno por uno» con la fuente `lost_sales:{días}[:{causa}]`: el mensaje sugerido según la causa, se revisa y sale a una
 * persona a la vez.
 *
 * Desde la 0.84.0 todo el informe va en una tarjeta: la cifra, lo recuperado y las causas, que también filtran la lista.
 * Si no se quedó nada, no hay cifras en cero: queda solo la buena noticia con el ejemplo.
 */
export function LostSalesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const allowed = seesAll && usesInbox;
    const days = parseDays(params.get('dias'));
    const cause = parseCause(params.get('causa'));
    const summary = useLostSales(workspace.id, days, allowed);
    const set = (nextDays: LostDays, nextCause: LostCause | null) => {
        const next = new URLSearchParams(params);
        next.set('dias', String(nextDays));
        if (nextCause) next.set('causa', nextCause);
        else next.delete('causa');
        setParams(next, { replace: true });
    };

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('lostSales.title')} description={t('lostSales.description')} />
                <LockedState title={t('segments.oneByOne.forbiddenTitle')} description={t('segments.oneByOne.forbidden')} />
            </div>
        );
    }
    const data = summary.data;
    const nothing = data !== undefined && data.chats === 0 && !hasRecoveries(data.recovered);

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('lostSales.title')}
                description={t('lostSales.description')}
                actions={
                    <SegmentedControl
                        size="sm"
                        label={t('lostSales.range')}
                        value={String(days) as `${LostDays}`}
                        onChange={(v) => set(parseDays(v), cause)}
                        options={LOST_RANGES.map((d) => ({ value: String(d) as `${LostDays}`, label: t('lostSales.days', { count: d }) }))}
                    />
                }
            />

            <StaleLine query={summary} />
            {blockedByError(summary) ? (
                <ErrorState error={summary.error} onRetry={() => void summary.refetch()} />
            ) : nothing ? null : (
                <Report data={data} busy={summary.isPlaceholderData} cause={cause} onPick={(c) => set(days, c)} />
            )}

            <OneByOneList
                key={lostSource(days, cause)}
                source={lostSource(days, cause)}
                emptyTitle={t('lostSales.emptyTitle')}
                emptyHelp={t('lostSales.emptyHelp', { count: days })}
                emptyExample={
                    cause === null
                        ? {
                              name: t('lostSales.example.name'),
                              facts: t('lostSales.example.facts'),
                              badge: t('segments.oneByOne.lost.causes.no_reply'),
                              message: t('lostSales.example.message'),
                          }
                        : undefined
                }
            />
            {nothing ? <p className="igr:max-w-3xl igr:text-support igr:text-muted-foreground">{t('lostSales.howItWorks', { hours: data.quiet_hours })}</p> : null}
        </div>
    );
}

/** El informe en una sola tarjeta: cuánto se quedó, cuánto volvió y por qué. Mientras carga se ven los nombres de las cifras. */
function Report({ data, busy, cause, onPick }: { data: LostSalesSummary | undefined; busy: boolean; cause: LostCause | null; onPick: (cause: LostCause | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string | null) => formatMoney(v ?? '0', data?.currency ?? workspace.currency, workspace.locale);
    const share = data ? estimateShare(data.chats, data.estimated) : 'none';
    return (
        <Card className="igr:overflow-hidden" aria-busy={busy || undefined}>
            <div className="igr:grid igr:gap-x-8 igr:gap-y-4 igr:p-4 igr:sm:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] igr:sm:p-5">
                <BigFigure
                    label={t('lostSales.stats.value')}
                    value={data ? money(data.value) : null}
                    hint={
                        data ? (
                            <>
                                {t('lostSales.stats.chatsLine', { count: data.chats, chats: formatNumber(data.chats, workspace.locale) })}{' '}
                                {data.chats === 0 ? null : share === 'none' ? t('lostSales.stats.valueHint') : t(`lostSales.stats.estimated.${share}`, { count: data.estimated, aov: money(data.average_order_value) })}
                            </>
                        ) : null
                    }
                />
                <BigFigure
                    className="igr:border-t igr:pt-4 igr:sm:border-t-0 igr:sm:border-l igr:sm:pt-0 igr:sm:pl-8"
                    label={t('lostSales.stats.recovered')}
                    value={data ? money(data.recovered.revenue) : null}
                    tone={data && Number(data.recovered.revenue) > 0 ? 'success' : undefined}
                    hint={
                        data
                            ? hasRecoveries(data.recovered)
                                ? `${t('lostSales.stats.sent', { count: data.recovered.sent })} · ${t('lostSales.stats.bought', { count: data.recovered.chats, days: data.recovery_days })}`
                                : t('lostSales.stats.recoveredNone')
                            : null
                    }
                />
            </div>
            {data && data.chats > 0 ? <Causes data={data} money={money} cause={cause} onPick={onPick} /> : null}
            {/* Lo que no cabe se dice (0.84.0): una lista cortada en silencio parecía ser todo. */}
            {data && (data.capped || data.chats > data.list_max) ? (
                <p className="igr:border-t igr:bg-muted/40 igr:px-4 igr:py-2.5 igr:text-support igr:text-pretty igr:text-muted-foreground igr:sm:px-5">
                    {data.capped ? `${t('lostSales.capped')} ` : null}
                    {data.chats > data.list_max ? t('lostSales.listMax', { max: formatNumber(data.list_max, workspace.locale) }) : null}
                </p>
            ) : null}
        </Card>
    );
}

function BigFigure({ label, value, hint, tone, className }: { label: string; value: string | null; hint: ReactNode; tone?: 'success'; className?: string }) {
    return (
        <div className={cn('igr:min-w-0', className)}>
            <p className="igr:text-support igr:text-muted-foreground">{label}</p>
            {value === null ? (
                <>
                    <Skeleton className="igr:mt-1.5 igr:h-7 igr:w-40" />
                    <Skeleton className="igr:mt-2.5 igr:h-4 igr:w-56 igr:max-w-full" />
                </>
            ) : (
                <>
                    <p className={cn('igr:mt-0.5 igr:text-figure igr:font-semibold igr:break-words igr:tabular-nums', tone === 'success' && 'igr:text-success')}>{value}</p>
                    <p className="igr:mt-1 igr:text-support igr:text-pretty igr:text-muted-foreground">{hint}</p>
                </>
            )}
        </div>
    );
}

/**
 * «Por qué se quedaron» (0.61.0): cada causa con su barra, sus chats y su valor, la que más pesa primero. Desde la 0.84.0
 * tocar una causa deja en la lista solo a esas personas (tocarla otra vez las muestra todas), así las causas salen una
 * vez y no otra más abajo como filtros. Es una comparación de tamaño: un solo color, sin leyenda.
 */
function Causes({ data, money, cause, onPick }: { data: LostSalesSummary; money: (v: string) => string; cause: LostCause | null; onPick: (cause: LostCause | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const items = causeBreakdown(data.by_cause);
    const top = Math.max(...items.map((c) => c.share), 0);
    return (
        <section aria-labelledby="lost-causes" className="igr:border-t igr:px-2 igr:pt-4 igr:pb-3 igr:sm:px-3">
            <div className="igr:flex igr:min-h-8 igr:items-center igr:justify-between igr:gap-3 igr:px-2">
                <h2 id="lost-causes" className="igr:text-heading igr:font-semibold">
                    {t('lostSales.breakdown.title')}
                </h2>
                {cause ? (
                    <Button variant="soft" size="sm" onClick={() => onPick(null)}>
                        {t('lostSales.showAll')}
                    </Button>
                ) : null}
            </div>
            <ul className="igr:mt-1">
                {items.map((c) => {
                    const on = cause === c.cause;
                    return (
                        <li key={c.cause} className="igr:relative">
                            <button
                                type="button"
                                aria-pressed={on}
                                onClick={() => onPick(on ? null : c.cause)}
                                className={cn(
                                    'igr:grid igr:w-full igr:cursor-pointer igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-1.5 igr:rounded-md igr:py-2 igr:pr-9 igr:pl-2 igr:text-left igr:transition-colors igr:sm:grid-cols-[13rem_minmax(0,1fr)_auto]',
                                    on ? 'igr:bg-brand-soft' : 'igr:hover:bg-muted/60',
                                    cause && !on && 'igr:text-muted-foreground',
                                )}
                            >
                                <span className="igr:min-w-0 igr:text-body igr:font-medium">{t(`segments.oneByOne.lost.causes.${c.cause}`)}</span>
                                <span aria-hidden className="igr:h-2 igr:rounded-full igr:bg-muted igr:max-sm:order-last igr:max-sm:col-span-2">
                                    <span
                                        className={cn('igr:block igr:h-full igr:min-w-1.5 igr:rounded-full igr:bg-chart-1', cause && !on && 'igr:opacity-35')}
                                        style={{ width: `${String(top > 0 ? (c.share / top) * 100 : 0)}%` }}
                                    />
                                </span>
                                <span className="igr:flex igr:items-baseline igr:justify-end igr:gap-2 igr:tabular-nums igr:sm:min-w-52">
                                    <span className="igr:text-support igr:text-muted-foreground">{t('lostSales.breakdown.line', { count: c.chats, chats: formatNumber(c.chats, workspace.locale) })}</span>
                                    <span className="igr:text-body igr:font-semibold igr:sm:min-w-24 igr:sm:text-right">{Number(c.value) > 0 ? money(c.value) : formatPercent(c.share, workspace.locale)}</span>
                                </span>
                            </button>
                            {c.cause === 'slow_reply' ? (
                                <HelpTip content={t('lostSales.breakdown.slowHelp')} label={t('segments.oneByOne.lost.causes.slow_reply')} className="igr:absolute igr:top-3 igr:right-2.5" />
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <p className="igr:mt-2 igr:max-w-3xl igr:px-2 igr:text-caption igr:text-muted-foreground">{t('lostSales.howItWorks', { hours: data.quiet_hours })}</p>
        </section>
    );
}
