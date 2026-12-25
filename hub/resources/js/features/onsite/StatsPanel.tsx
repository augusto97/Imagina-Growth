import { Download, Eye, Trophy } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TrendChart } from '@/features/analytics/components/charts';
import { Section } from '@/features/analytics/components/Section';
import { makeFormatters } from '@/features/analytics/format';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { capturesExportUrl, useWidgetCaptures, useWidgetStats } from './api';
import { useAudience } from './audience';
import { ChatStats } from './ChatStats';
import { type Days, ResultsHeader } from './ResultsHeader';
import type { OnsiteOptions, WidgetCaptureRow, WidgetDetail } from './types';
import { reviewSitePath } from './where';

/** Resultados del widget: el chat con tu agente tiene los suyos (`ChatStats`); los demás, `WidgetStats`. */
export function StatsPanel({ widget, sites = [] }: { widget: WidgetDetail; sites?: OnsiteOptions['sites'] }) {
    return widget.kind === 'web_chat' ? <ChatStats widget={widget} /> : <WidgetStats widget={widget} sites={sites} />;
}

/** Estadísticas del widget (skill dataviz): las cifras, los envíos por día con su tabla, la comparación A/B y quién dejó sus datos. */
function WidgetStats({ widget, sites }: { widget: WidgetDetail; sites: OnsiteOptions['sites'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { orders: store } = useAudience();
    const [days, setDays] = useState<Days>('30');
    const stats = useWidgetStats(workspace.id, widget.id, Number(days));
    const fmt = useMemo(() => makeFormatters(workspace.locale, stats.data?.currency ?? workspace.currency), [workspace.locale, workspace.currency, stats.data?.currency]);
    const header = <ResultsHeader days={days} onDays={setDays} />;

    if (blockedByError(stats)) return <ErrorState error={stats.error} onRetry={() => void stats.refetch()} />;
    if (stats.isPending) {
        return (
            <Card className="igr:overflow-hidden" aria-busy>
                {header}
                <Skeleton className="igr:h-22 igr:rounded-none" />
            </Card>
        );
    }
    const s = stats.data;
    const tot = s.totals;
    const ab = s.ab;

    // Sin vistas ni envíos en el periodo (0.61.0): qué revisar, en una frase, en lugar de tarjetas, gráfica y tablas en cero.
    if (tot.views === 0 && tot.submissions === 0) {
        const active = widget.status === 'active';
        return (
            <div className="igr:space-y-4">
                <Card className="igr:overflow-hidden">
                    {header}
                    <div className="igr:border-t">
                        <EmptyState
                            size="compact"
                            icon={Eye}
                            title={t('onsite.stats.empty.title', { count: Number(days) })}
                            description={t(active ? 'onsite.stats.empty.active' : 'onsite.stats.empty.off')}
                            action={
                                active ? (
                                    <Button asChild variant="outline" size="sm">
                                        <Link to={reviewSitePath(workspace.id, sites)}>{t('onsite.stats.empty.check')}</Link>
                                    </Button>
                                ) : undefined
                            }
                        />
                    </div>
                </Card>
                <Captures widget={widget} hideEmpty />
            </div>
        );
    }

    return (
        <div className="igr:space-y-4">
            <StaleLine query={stats} />
            <Card className="igr:overflow-hidden">
                {header}
                <FigureStrip bleed label={t('onsite.stats.label', { count: Number(days) })}>
                    <FigureItem size="lg" label={t('onsite.stats.views')} value={fmt.number(tot.views)} hint={t('onsite.stats.visitors', { count: tot.visitors, value: fmt.number(tot.visitors) })} />
                    <FigureItem
                        size="lg"
                        label={t('onsite.stats.submissions')}
                        value={fmt.number(tot.submissions)}
                        hint={
                            tot.whatsapp
                                ? t('onsite.stats.newContactsWhatsapp', { count: tot.new_contacts, value: fmt.number(tot.new_contacts), whatsapp: fmt.number(tot.whatsapp) })
                                : t('onsite.stats.newContacts', { count: tot.new_contacts, value: fmt.number(tot.new_contacts) })
                        }
                    />
                    <FigureItem size="lg" label={t('onsite.stats.submitRate')} value={fmt.percent(tot.submit_rate, 1)} help={t('onsite.stats.submitRateHelp')} />
                    {store ? (
                        <>
                            <FigureItem
                                size="lg"
                                label={t('onsite.stats.buyers')}
                                value={fmt.number(tot.buyers)}
                                hint={tot.conversion_rate != null ? t('onsite.stats.conversion', { value: fmt.percent(tot.conversion_rate, 1) }) : undefined}
                                help={t('onsite.stats.conversionHelp')}
                            />
                            <FigureItem
                                size="lg"
                                label={t('onsite.stats.revenue')}
                                value={fmt.money(Number(tot.revenue))}
                                hint={t('onsite.stats.orders', { count: tot.orders, value: fmt.number(tot.orders) })}
                                help={t('onsite.stats.revenueHelp')}
                            />
                        </>
                    ) : null}
                </FigureStrip>
            </Card>

            <Section
                title={t('onsite.stats.daily')}
                chart={<TrendChart data={s.daily} metric="submissions" label={t('onsite.stats.submissions')} unit="count" granularity="day" fmt={fmt} height={220} />}
                table={
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsite.stats.day')}</TH>
                                <TH className="igr:text-right">{t('onsite.stats.views')}</TH>
                                <TH className="igr:text-right">{t('onsite.stats.submissions')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {s.daily.map((d) => (
                                <TR key={d.date}>
                                    <TD>{fmt.date(d.date)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.number(d.views)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.number(d.submissions)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                }
            />

            {/* Con una sola versión la tabla repetiría las cifras de arriba. */}
            {s.variants.length > 1 ? (
                <Section title={t('onsite.stats.variants')} description={t('onsite.stats.variantsHelp')} flush>
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsite.stats.variant')}</TH>
                                <TH className="igr:text-right">{t('onsite.stats.views')}</TH>
                                <TH className="igr:text-right">{t('onsite.stats.submissions')}</TH>
                                <TH className="igr:text-right">{t('onsite.stats.submitRate')}</TH>
                                <TH className="igr:text-right">{t('onsite.stats.newShort')}</TH>
                                {store ? <TH className="igr:text-right">{t('onsite.stats.ordersShort')}</TH> : null}
                                {store ? <TH className="igr:text-right">{t('onsite.stats.revenue')}</TH> : null}
                            </TR>
                        </THead>
                        <TBody>
                            {s.variants.map((v) => (
                                <TR key={v.key}>
                                    <TD className="igr:font-medium igr:whitespace-nowrap">
                                        {t('onsite.editor.variants.name', { key: v.key.toUpperCase() })}
                                        {s.winner?.key === v.key ? (
                                            <Badge variant="success" className="igr:ml-2">
                                                <Trophy className="igr:size-3" aria-hidden />
                                                {t('onsite.stats.winner')}
                                            </Badge>
                                        ) : null}
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.number(v.views)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.number(v.submissions)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.percent(v.submit_rate, 2)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.number(v.new_contacts)}</TD>
                                    {store ? <TD className="igr:text-right igr:tabular-nums">{fmt.number(v.orders)}</TD> : null}
                                    {store ? <TD className="igr:text-right igr:tabular-nums">{fmt.money(v.revenue)}</TD> : null}
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                    {ab ? (
                        <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">
                            {ab.significant && ab.leader
                                ? t('onsite.stats.ab.significant', {
                                      leader: ab.leader.toUpperCase(),
                                      other: (ab.runner_up ?? '').toUpperCase(),
                                      lift: fmt.percent(ab.lift ?? 0, 0),
                                      confidence: fmt.percent(ab.confidence ?? 0, 0),
                                  })
                                : ab.enough_data
                                  ? t('onsite.stats.ab.notYet', { confidence: fmt.percent(ab.confidence ?? 0, 0) })
                                  : t('onsite.stats.ab.needData')}
                        </p>
                    ) : null}
                </Section>
            ) : null}

            <Captures widget={widget} />
        </div>
    );
}

/** El cupón o el premio que recibió; si la tienda no lo ha creado (0.84.0), qué pasa con él. */
function CouponCell({ row }: { row: WidgetCaptureRow }) {
    const { t } = useTranslation();
    const state = row.coupon_state;
    return (
        <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
            {row.coupon ? <span className="igr:font-mono igr:text-caption">{row.coupon}</span> : null}
            {row.prize ? <span>{row.prize}</span> : null}
            {state ? (
                <Badge variant={state === 'failed' ? 'destructive' : 'info'} title={t(state === 'failed' ? 'onsite.stats.couponFailedHelp' : 'onsite.stats.couponPendingHelp')}>
                    {t(state === 'failed' ? 'onsite.stats.couponFailed' : 'onsite.stats.couponPending')}
                </Badge>
            ) : null}
            {!row.coupon && !row.prize && !state ? <span className="igr:text-muted-foreground/60">—</span> : null}
        </span>
    );
}

/** Quién dejó sus datos, con el enlace a su ficha; «Ya era contacto» como texto, no como otra caja en cada fila. */
function CaptureName({ row: c }: { row: WidgetCaptureRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!c.contact) return <span className="igr:text-muted-foreground">{t('onsite.stats.hidden')}</span>;
    return (
        <span className="igr:min-w-0">
            <Link to={`/w/${workspace.id}/contactos/${c.contact.id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                {c.contact.name ?? c.contact.email ?? t('onsite.stats.unnamed')}
            </Link>
            {c.was_known ? <span className="igr:text-muted-foreground"> · {t('onsite.stats.known')}</span> : null}
        </span>
    );
}

function Captures({ widget, hideEmpty = false }: { widget: WidgetDetail; hideEmpty?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const captures = useWidgetCaptures(workspace.id, widget.id);
    const canExport = useCan('exportContacts');
    // «Guardar en una hoja» (0.90.0): cada respuesta de este formulario.
    const save = useSaveToSheet({ subject: 'form', form: 'widget', form_id: widget.id });
    const sheet = widget.status === 'active' || widget.status === 'paused' ? save : null;
    if (captures.isPending || blockedByError(captures)) return null;
    const rows = captures.data.pages.flatMap((p) => p.data);
    if (hideEmpty && rows.length === 0) return null;
    const compare = widget.variants.length > 1;
    return (
        <Section
            title={t('onsite.stats.captures')}
            actions={
                (canExport && rows.length > 0) || sheet?.button ? (
                    <>
                        {canExport && rows.length > 0 ? (
                            <Button variant="outline" size="sm" asChild>
                                <a href={capturesExportUrl(workspace.id, widget.id)} download>
                                    <Download aria-hidden />
                                    {t('onsite.stats.capturesExport')}
                                </a>
                            </Button>
                        ) : null}
                        {sheet?.button}
                    </>
                ) : undefined
            }
            flush
        >
            {sheet?.dialog}
            {rows.length === 0 ? (
                <p className="igr:border-t igr:px-4 igr:py-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('onsite.stats.noCaptures')}</p>
            ) : (
                <>
                    <div className="igr:hidden igr:md:block">
                        <Table>
                            <THead>
                                <TR>
                                    <TH>{t('onsite.stats.contact')}</TH>
                                    {compare ? <TH>{t('onsite.stats.variant')}</TH> : null}
                                    <TH>{t('onsite.stats.result')}</TH>
                                    <TH className="igr:text-right">{t('onsite.stats.when')}</TH>
                                </TR>
                            </THead>
                            <TBody>
                                {rows.map((c, i) => (
                                    <TR key={i}>
                                        <TD>
                                            <CaptureName row={c} />
                                        </TD>
                                        {compare ? <TD>{(c.variant ?? 'a').toUpperCase()}</TD> : null}
                                        <TD>
                                            <CouponCell row={c} />
                                        </TD>
                                        <TD className="igr:text-right igr:whitespace-nowrap igr:text-muted-foreground">{formatDateTime(c.captured_at, workspace.locale, workspace.timezone)}</TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                    </div>
                    <ul className={cn(CARD_ROWS, 'igr:border-t igr:md:hidden')} aria-label={t('onsite.stats.captures')}>
                        {rows.map((c, i) => (
                            <li key={i} className="igr:px-4 igr:py-3 igr:text-support">
                                <CaptureName row={c} />
                                <p className="igr:mt-0.5 igr:text-muted-foreground">{formatDateTime(c.captured_at, workspace.locale, workspace.timezone)}</p>
                                {c.coupon || c.prize || c.coupon_state ? (
                                    <div className="igr:mt-1">
                                        <CouponCell row={c} />
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {captures.hasNextPage ? (
                <div className="igr:border-t igr:p-3 igr:text-center">
                    <Button variant="ghost" size="sm" loading={captures.isFetchingNextPage} onClick={() => void captures.fetchNextPage()}>
                        {t('onsite.stats.capturesMore')}
                    </Button>
                </div>
            ) : null}
        </Section>
    );
}
