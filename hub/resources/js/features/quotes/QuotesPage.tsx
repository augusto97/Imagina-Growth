import { Calculator as CalculatorIcon, ExternalLink, FileText, Plus, Target, Wallet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { useCalculators, useQuoteRequests } from './api';
import { formatRange, sampleEstimate } from './model';
import type { Calculator, CalculatorStatus } from './types';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { readableOn } from '@/lib/brand';

export const statusVariant = (s: CalculatorStatus) => (s === 'active' ? 'success' : s === 'paused' ? 'warning' : 'outline');

/** Cotizador (M18): las calculadoras y las cotizaciones que piden en el sitio. */
export function QuotesPage() {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useCalculators(workspace.id);
    const [page, setPage] = useState(1);
    const requests = useQuoteRequests(workspace.id, '', page);
    const wizard = `/w/${workspace.id}/en-el-sitio/cotizador/nuevo`;

    return (
        <>
            <PageHeader
                title={t('quotes.title')}
                description={t('quotes.description')}
                actions={
                    // Sin calculadoras, el botón vive en el ejemplo (una sola acción principal).
                    list.data?.can_manage && list.data.data.length > 0 ? (
                        <Button asChild>
                            <Link to={wizard}>
                                <Plus aria-hidden />
                                {t('quotes.new')}
                            </Link>
                        </Button>
                    ) : null
                }
            />
            <StrategyPendingSteps screen="quotes" />
            {list.isError ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <>
                    <StatGrid className="igr:mb-6 igr:lg:grid-cols-3">
                        {[0, 1, 2].map((i) => (
                            <StatCardSkeleton key={i} />
                        ))}
                    </StatGrid>
                    <Skeleton className="igr:h-48 igr:rounded-xl" />
                </>
            ) : list.data.data.length === 0 ? (
                <QuotesEmpty wizard={list.data.can_manage ? wizard : null} currency={list.data.currency} />
            ) : (
                <>
                    <Totals calculators={list.data.data} currency={list.data.currency} />
                    <Card className="igr:overflow-hidden">
                        <Table>
                            <THead>
                                <TR>
                                    <TH>{t('quotes.list.name')}</TH>
                                    <TH>{t('quotes.list.kind')}</TH>
                                    <TH>{t('quotes.list.status')}</TH>
                                    <TH className="igr:text-right">{t('quotes.list.quotes')}</TH>
                                    <TH className="igr:text-right">{t('quotes.list.leads')}</TH>
                                    <TH className="igr:text-right">{t('quotes.list.avg')}</TH>
                                    <TH>
                                        <span className="igr:sr-only">{t('quotes.list.open')}</span>
                                    </TH>
                                </TR>
                            </THead>
                            <TBody>
                                {list.data.data.map((c) => (
                                    <TR key={c.id}>
                                        <TD>
                                            <Link to={`/w/${workspace.id}/en-el-sitio/cotizador/${c.id}`} className="igr:font-medium igr:hover:underline">
                                                {c.name}
                                            </Link>
                                        </TD>
                                        <TD>{t(`quotes.kind.${c.kind}`)}</TD>
                                        <TD>
                                            <Badge variant={statusVariant(c.status)}>{t(`quotes.status.${c.status}`)}</Badge>
                                        </TD>
                                        <TD className="igr:text-right igr:tabular-nums">{c.stats?.quotes_30d ?? 0}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">{c.stats?.leads_30d ?? 0}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">
                                            {c.stats?.avg_mid ? formatRange(c.stats.avg_mid, c.stats.avg_mid, c.definition.currency ?? list.data.currency, i18n.language) : '—'}
                                        </TD>
                                        <TD className="igr:w-10 igr:text-right">
                                            <Button variant="ghost" size="icon" asChild>
                                                <a href={c.page_url} target="_blank" rel="noreferrer" aria-label={t('quotes.list.openNamed', { name: c.name })}>
                                                    <ExternalLink aria-hidden />
                                                </a>
                                            </Button>
                                        </TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                        <p className="igr:border-t igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground">{t('quotes.list.last30')}</p>
                    </Card>
                </>
            )}

            {/* Sin calculadoras no hay cotizaciones: la tarjeta vacía sobraba debajo del estado vacío (0.59.0). */}
            {list.data?.data.length === 0 && requests.data?.data.length === 0 ? null : (
                <Card className="igr:mt-6">
                    <CardHeader>
                        <CardTitle>{t('quotes.requests.title')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {requests.isPending ? (
                            <Skeleton className="igr:h-32" />
                        ) : requests.isError ? (
                            <ErrorState error={requests.error} onRetry={() => void requests.refetch()} />
                        ) : requests.data.data.length === 0 ? (
                            <p className="igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('quotes.requests.empty')}</p>
                        ) : (
                            <>
                                <Table>
                                    <THead>
                                        <TR>
                                            <TH>{t('quotes.requests.when')}</TH>
                                            <TH>{t('quotes.requests.contact')}</TH>
                                            <TH>{t('quotes.requests.calculator')}</TH>
                                            <TH className="igr:text-right">{t('quotes.requests.estimate')}</TH>
                                        </TR>
                                    </THead>
                                    <TBody>
                                        {requests.data.data.map((r) => (
                                            <TR key={r.id}>
                                                <TD className="igr:whitespace-nowrap igr:tabular-nums">
                                                    {new Intl.DateTimeFormat(i18n.language, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(r.created_at))}
                                                </TD>
                                                <TD>
                                                    {r.contact ? (
                                                        <Link to={`/w/${workspace.id}/contactos/${r.contact.id}`} className="igr:hover:underline">
                                                            {r.contact.name ?? r.contact.phone ?? r.contact.email}
                                                        </Link>
                                                    ) : (
                                                        <span className="igr:text-muted-foreground">{t('quotes.requests.anonymous')}</span>
                                                    )}
                                                    {r.lead_id ? (
                                                        <Link
                                                            to={`/w/${workspace.id}/leads?lead=${r.lead_id}`}
                                                            className="igr:ml-2 igr:rounded-full igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                                        >
                                                            <Badge variant="brand">{t('quotes.requests.lead')}</Badge>
                                                        </Link>
                                                    ) : null}
                                                </TD>
                                                <TD>{r.calculator}</TD>
                                                <TD className="igr:text-right igr:tabular-nums">
                                                    {r.estimate_min && r.estimate_max ? formatRange(r.estimate_min, r.estimate_max, r.currency, i18n.language) : '—'}
                                                </TD>
                                            </TR>
                                        ))}
                                    </TBody>
                                </Table>
                                {requests.data.meta.last_page > 1 ? (
                                    <div className="igr:mt-3 igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-[13px]">
                                        <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                                            {t('quotes.requests.prev')}
                                        </Button>
                                        <span className="igr:tabular-nums">
                                            {page} / {requests.data.meta.last_page}
                                        </span>
                                        <Button size="sm" variant="outline" disabled={page >= requests.data.meta.last_page} onClick={() => setPage(page + 1)}>
                                            {t('quotes.requests.next')}
                                        </Button>
                                    </div>
                                ) : null}
                            </>
                        )}
                    </CardContent>
                </Card>
            )}
        </>
    );
}

/** Lo que trajeron las calculadoras en 30 días: cotizaciones, leads y el valor medio (ponderado por cotizaciones). */
function Totals({ calculators, currency }: { calculators: Calculator[]; currency: string }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const quotes = calculators.reduce((n, c) => n + (c.stats?.quotes_30d ?? 0), 0);
    const leads = calculators.reduce((n, c) => n + (c.stats?.leads_30d ?? 0), 0);
    const weighted = calculators.reduce((n, c) => n + Number(c.stats?.avg_mid ?? 0) * (c.stats?.quotes_30d ?? 0), 0);
    const avg = quotes > 0 ? String(Math.round(weighted / quotes)) : null;
    // Sin cotizaciones en 30 días (0.61.0): una línea que lo explica, en lugar de tres tarjetas en cero.
    if (quotes === 0 && leads === 0) {
        return (
            <p className="igr:mb-4 igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                <FileText className="igr:size-4 igr:shrink-0" aria-hidden />
                {t('quotes.totals.none')}
            </p>
        );
    }
    return (
        <StatGrid className="igr:mb-6 igr:lg:grid-cols-3">
            <StatCard label={t('quotes.totals.quotes')} value={formatNumber(quotes, workspace.locale)} hint={t('quotes.list.last30')} icon={FileText} tone="sky" />
            <StatCard
                label={t('quotes.totals.leads')}
                value={formatNumber(leads, workspace.locale)}
                help={t('quotes.totals.leadsHelp')}
                hint={t('quotes.list.last30')}
                icon={Target}
                tone="rose"
            />
            <StatCard
                label={t('quotes.totals.avg')}
                value={avg ? formatRange(avg, avg, currency, i18n.language) : '—'}
                help={t('quotes.totals.avgHelp')}
                icon={Wallet}
                tone="emerald"
            />
        </StatGrid>
    );
}

/**
 * Sin calculadoras (0.61.0): a un lado qué hace y cómo se arma; al otro, una calculadora de ejemplo como la ve la
 * persona en la web (pregunta, opciones, el rango y los datos de contacto), marcada «Ejemplo».
 */
function QuotesEmpty({ wizard, currency }: { wizard: string | null; currency: string }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const accent = workspace.brand_kit?.color && /^#[0-9a-f]{6}$/i.test(workspace.brand_kit.color) ? workspace.brand_kit.color : '#2563eb';
    const range = sampleEstimate(currency);
    const k = 'quotes.example';
    const options = [t(`${k}.option1`), t(`${k}.option2`), t(`${k}.option3`)];
    return (
        <Card className="igr:grid igr:overflow-hidden igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <div className="igr:flex igr:flex-col igr:gap-5 igr:p-6 igr:lg:p-8">
                <span className="igr:grid igr:size-10 igr:place-items-center igr:rounded-lg igr:bg-primary/10 igr:text-primary">
                    <CalculatorIcon className="igr:size-5" aria-hidden />
                </span>
                <div className="igr:space-y-2">
                    <h2 className="igr:text-section igr:font-semibold">{t('quotes.empty')}</h2>
                    <p className="igr:text-body igr:text-muted-foreground">{t('quotes.emptyHelp')}</p>
                </div>
                <ol className="igr:space-y-3">
                    {[1, 2, 3].map((n) => (
                        <li key={n} className="igr:flex igr:gap-3 igr:text-support">
                            <span className="igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-semibold">{n}</span>
                            <span className="igr:text-muted-foreground">{t(`quotes.emptyStep${n}`)}</span>
                        </li>
                    ))}
                </ol>
                {wizard ? (
                    <div className="igr:mt-auto">
                        <Button asChild>
                            <Link to={wizard}>
                                <Plus aria-hidden />
                                {t('quotes.emptyAction')}
                            </Link>
                        </Button>
                    </div>
                ) : null}
            </div>
            <div className="igr:relative igr:grid igr:place-items-center igr:border-t igr:bg-muted/50 igr:px-6 igr:pt-14 igr:pb-6 igr:lg:border-t-0 igr:lg:border-l igr:lg:px-8 igr:lg:pb-8">
                <Badge variant="outline" className="igr:absolute igr:top-4 igr:left-4">
                    {t(`${k}.badge`)}
                </Badge>
                <figure aria-label={t(`${k}.label`)} className="igr:w-full igr:max-w-sm igr:rounded-xl igr:border igr:bg-white igr:p-5 igr:text-slate-900 igr:shadow-sm">
                    <p className="igr:text-[17px] igr:font-semibold">{t(`${k}.title`)}</p>
                    <p className="igr:mt-3 igr:text-[13px] igr:font-semibold">{t(`${k}.question`)}</p>
                    <div className="igr:mt-2 igr:grid igr:grid-cols-3 igr:gap-2">
                        {options.map((o, i) => (
                            <span
                                key={o}
                                className="igr:rounded-lg igr:border igr:px-2 igr:py-2 igr:text-center igr:text-[12px]"
                                style={i === 1 ? { borderColor: accent, boxShadow: `inset 0 0 0 1px ${accent}`, fontWeight: 600 } : undefined}
                            >
                                {o}
                            </span>
                        ))}
                    </div>
                    <div className="igr:mt-4 igr:rounded-lg igr:bg-slate-50 igr:px-3 igr:py-2.5">
                        <p className="igr:text-[12px] igr:text-slate-600">{t(`${k}.estimate`)}</p>
                        <p className="igr:text-[20px] igr:font-semibold igr:tabular-nums">{formatRange(range.min, range.max, currency, i18n.language)}</p>
                    </div>
                    <div className="igr:mt-3 igr:grid igr:grid-cols-2 igr:gap-2 igr:text-[12px] igr:text-slate-500">
                        <span className="igr:rounded-lg igr:border igr:border-slate-300 igr:px-2.5 igr:py-2">{t('quotes.contactField.first_name')}</span>
                        <span className="igr:rounded-lg igr:border igr:border-slate-300 igr:px-2.5 igr:py-2">{t('quotes.contactField.phone')}</span>
                    </div>
                    <span className="igr:mt-3 igr:block igr:rounded-lg igr:py-2.5 igr:text-center igr:text-[13px] igr:font-semibold" style={{ background: accent, color: readableOn(accent) }}>
                        {t(`${k}.cta`)}
                    </span>
                </figure>
            </div>
        </Card>
    );
}

