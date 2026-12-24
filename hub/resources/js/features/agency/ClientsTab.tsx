import { Building2, LogIn, Plus, Search } from 'lucide-react';
import { Fragment, type ReactNode, type SyntheticEvent, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { OutdatedNotice } from '@/features/agency-rollout/OutdatedNotice';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type AgencyClient, type AgencyOverview, useAgencyOverview, useEnterClient } from './api';
import { ClientFileSheet } from './ClientFileSheet';
import { LeftCell, LeftLine } from './earnings/LeftCell';
import { type ClientMoney, useClientEarnings } from './earnings/useClientEarnings';
import { NewClientDialog } from './NewClientDialog';
import { CLIENT_FILTERS, CLIENT_SORTS, type ClientFilter, type ClientSort, type HealthChip, filterClients, filterCounts, formatDelta, healthChips, isOverLimit, moneyLines, sortClients } from './model';
import { rememberSupportOrigin } from './support';
import { anyVisits, VisitsCell, VisitsFigure } from './VisitsCell';

/**
 * Panel de clientes (M22). Arriba, el mes de la agencia en cuatro cifras que llevan a su lista; abajo, los clientes por urgencia
 * con lo que cada uno tiene por revisar en palabras: sus conversaciones primero (0.31.0, A4).
 *
 * Desde la 0.84.0 las cifras de cada cliente llegan ya calculadas (P17): la de uno que todavía no se calcula lo dice y nunca sale
 * en cero. El filtro queda en la dirección (`?ver=`), así «Atrás» y un enlace guardado vuelven a la misma lista.
 */
export function ClientsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = useAgencyOverview(workspace.id);
    const [params, setParams] = useSearchParams();
    const filter: ClientFilter = CLIENT_FILTERS.find((f) => f === params.get('ver')) ?? 'all';
    const [search, setSearch] = useState('');
    const [sort, setSort] = useState<ClientSort>('urgency');
    const [entering, setEntering] = useState<AgencyClient | null>(null);
    const [viewing, setViewing] = useState<AgencyClient | null>(null);
    const [creating, setCreating] = useState(false);
    const phone = useMedia(PHONE_QUERY);

    const rows = useMemo(() => sortClients(filterClients(overview.data?.clients ?? [], filter, search), sort), [overview.data, filter, search, sort]);
    const counts = useMemo(() => filterCounts(overview.data?.clients ?? []), [overview.data]);
    const money = useClientEarnings(overview.data, setViewing);

    if (blockedByError(overview)) {
        return <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />;
    }
    if (overview.isPending) {
        return <ClientsSkeleton />;
    }
    const data = overview.data;
    const setFilter = (next: ClientFilter) =>
        setParams(
            (now) => {
                now.delete('ver');
                if (next !== 'all') now.set('ver', next);
                return now;
            },
            { replace: true },
        );
    const newClient = (
        <Button onClick={() => setCreating(true)} className="igr:sm:order-last igr:sm:ml-auto">
            <Plus />
            {t('agency.newClient.button')}
        </Button>
    );
    const dialogs = (
        <>
            <ClientFileSheet
                client={viewing}
                money={money}
                onClose={() => {
                    money.stop();
                    setViewing(null);
                }}
                onEnter={() => {
                    money.stop();
                    setEntering(viewing);
                    setViewing(null);
                }}
            />
            <EnterDialog client={entering} onClose={() => setEntering(null)} />
            {creating && <NewClientDialog ws={workspace.id} accounts={data.accounts} onClose={() => setCreating(false)} />}
        </>
    );
    if (data.clients.length === 0) {
        return (
            <>
                <EmptyState icon={Building2} title={t('agency.empty')} description={t('agency.newClient.emptyHelp')} action={newClient} />
                {dialogs}
            </>
        );
    }
    return (
        <div className="igr:space-y-4">
            <StaleLine query={overview} className="igr:mb-0" />
            <MonthStrip data={data} attention={counts.attention} own={workspace.currency}>
                {money.line}
            </MonthStrip>
            <OutdatedNotice />

            {/* En el celular, buscar y «Nuevo cliente» van en un renglón, y mostrar y ordenar en el siguiente. */}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <div className="igr:relative igr:min-w-0 igr:flex-1 igr:basis-40 igr:sm:max-w-64">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('agency.filters.search')} aria-label={t('agency.filters.search')} className="igr:pl-9" />
                </div>
                {newClient}
                <Select
                    value={filter}
                    onChange={(e) => setFilter(e.target.value as ClientFilter)}
                    className="igr:max-sm:min-w-0 igr:max-sm:flex-1 igr:max-sm:basis-36 igr:sm:w-auto"
                    aria-label={t('agency.filters.label')}
                >
                    {CLIENT_FILTERS.map((f) => (
                        <option key={f} value={f}>
                            {t('agency.filters.count', { label: t(`agency.filters.${f}`), count: counts[f] })}
                        </option>
                    ))}
                </Select>
                <Select
                    value={sort}
                    onChange={(e) => setSort(e.target.value as ClientSort)}
                    className="igr:max-sm:min-w-0 igr:max-sm:flex-1 igr:max-sm:basis-36 igr:sm:w-auto"
                    aria-label={t('agency.sort.label')}
                >
                    {(Object.keys(CLIENT_SORTS) as ClientSort[]).map((k) => (
                        <option key={k} value={k}>
                            {t(`agency.sort.${k}`)}
                        </option>
                    ))}
                </Select>
            </div>

            {rows.length === 0 ? (
                <EmptyState
                    icon={Building2}
                    title={t('agency.no_results')}
                    action={
                        <Button
                            variant="outline"
                            onClick={() => {
                                setSearch('');
                                setFilter('all');
                            }}
                        >
                            {t('agency.filters.clear')}
                        </Button>
                    }
                />
            ) : (
                <Card className="igr:overflow-hidden">
                    {phone ? (
                        <ul className={cn(CARD_ROWS, 'igr:border-t-0')} aria-label={t('agency.tabs.clients')}>
                            {rows.map((c) => (
                                <ClientItem key={c.id} client={c} showAccount={data.accounts.length > 1} money={money} onView={() => setViewing(c)} onEnter={() => setEntering(c)} />
                            ))}
                        </ul>
                    ) : (
                        <ClientsTable rows={rows} showAccount={data.accounts.length > 1} showVisits={anyVisits(data.clients)} money={money} onView={setViewing} onEnter={setEntering} />
                    )}
                </Card>
            )}
            {dialogs}
        </div>
    );
}

/** El mes de la agencia: cuánto generaron sus clientes y quién la necesita. Cada cifra lleva a esos clientes. Debajo, lo que gana ella (`children`). */
function MonthStrip({ data, attention, own, children }: { data: AgencyOverview; attention: number; own: string; children: ReactNode }) {
    const { t, i18n } = useTranslation();
    const locale = i18n.language;
    const { totals } = data;
    const [main, ...others] = moneyLines(totals.money_by_currency, own);
    const money = main ? formatMoney(main.total, main.currency, locale) : '—';
    const missing = totals.pending > 0 ? t('agency.pending.missing', { count: totals.pending }) : null;
    const hint = [...others.map((o) => formatMoney(o.total, o.currency, locale)), missing].filter(Boolean).join(' · ');
    return (
        <Card className="igr:overflow-hidden">
            <FigureStrip bleed className="igr:border-t-0" label={t('agency.tiles.label')}>
                <FigureItem size="lg" label={t('agency.tiles.generated')} value={totals.pending === totals.clients ? '—' : money} hint={hint === '' ? undefined : hint} help={t('agency.tiles.generated_hint')} />
                <FigureItem
                    size="lg"
                    label={t('agency.tiles.needs_attention')}
                    value={formatNumber(attention, locale)}
                    hint={t('agency.tiles.of_clients', { count: totals.clients })}
                    help={t('agency.tiles.needs_attention_hint')}
                    tone={attention > 0 ? 'warning' : undefined}
                    to={attention > 0 ? '?ver=attention' : undefined}
                />
                <FigureItem size="lg" label={t('agency.tiles.waiting')} value={formatNumber(totals.waiting, locale)} help={t('agency.tiles.waiting_hint')} to={totals.waiting > 0 ? '?ver=waiting' : undefined} />
                <FigureItem size="lg" label={t('agency.tiles.critical')} value={formatNumber(totals.critical_insights, locale)} to={totals.critical_insights > 0 ? '?ver=critical' : undefined} />
            </FigureStrip>
            {children}
        </Card>
    );
}

function ClientsSkeleton() {
    return (
        <div aria-busy className="igr:space-y-4">
            <Card className="igr:overflow-hidden">
                <FigureStrip bleed className="igr:border-t-0">
                    {[0, 1, 2, 3].map((i) => (
                        <FigureItem key={i} size="lg" label={<Skeleton className="igr:h-3 igr:w-24" />} value={<Skeleton className="igr:mt-1 igr:h-6 igr:w-16" />} />
                    ))}
                </FigureStrip>
            </Card>
            <Skeleton className="igr:h-9 igr:w-full igr:max-w-md" />
            <Card className="igr:space-y-4 igr:p-5">
                {[0, 1, 2, 3].map((i) => (
                    <Skeleton key={i} className="igr:h-9 igr:w-full" />
                ))}
            </Card>
        </div>
    );
}

function ClientsTable({ rows, showAccount, showVisits, money, onView, onEnter }: { rows: AgencyClient[]; showAccount: boolean; showVisits: boolean; money: ClientMoney; onView: (client: AgencyClient) => void; onEnter: (client: AgencyClient) => void }) {
    const { t, i18n } = useTranslation();
    const locale = i18n.language;
    return (
        <Table aria-label={t('agency.tabs.clients')}>
            <THead>
                <TR>
                    <TH>{t('agency.columns.client')}</TH>
                    <TH>{t('agency.columns.state')}</TH>
                    <TH className="igr:text-right" title={t('agency.columns.chat_sales_hint')}>
                        {t('agency.columns.chat_sales')}
                    </TH>
                    {showVisits ? <TH className="igr:text-right">{t('agencyVisits.column')}</TH> : null}
                    <TH className="igr:text-right">{t('agency.columns.generated')}</TH>
                    <TH className="igr:text-right" title={t('agency.columns.change')}>
                        {t('agency.columns.change_short')}
                    </TH>
                    <TH>{t('agency.columns.usage')}</TH>
                    {money.shown ? <TH className="igr:text-right">{t('agencyEarnings.left')}</TH> : null}
                    <TH>
                        <span className="igr:sr-only">{t('agency.enter')}</span>
                    </TH>
                </TR>
            </THead>
            <TBody>
                {rows.map((c) => (
                    <TR key={c.id}>
                        <TD className="igr:max-w-56">
                            <button
                                type="button"
                                onClick={() => onView(c)}
                                className="igr:rounded-sm igr:text-left igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                            >
                                {c.name}
                            </button>
                            {showAccount && c.account ? <div className="igr:text-caption igr:text-muted-foreground">{c.account.name}</div> : null}
                        </TD>
                        <TD className="igr:min-w-56">
                            <StateCell client={c} />
                        </TD>
                        {c.money === null || c.conversations.sales === null ? (
                            <TD colSpan={showVisits ? 5 : 4} className="igr:text-muted-foreground">
                                {t(c.failed ? 'agency.pending.failed' : 'agency.pending.now')}
                            </TD>
                        ) : (
                            <>
                                <Amount value={formatMoney(c.conversations.sales.total, c.conversations.sales.currency, locale)} none={c.conversations.sales.orders === 0}>
                                    {t('agency.chat_sales_orders', { count: c.conversations.sales.orders })}
                                </Amount>
                                {showVisits ? <VisitsCell visits={c.visits} /> : null}
                                <Amount value={formatMoney(c.money.total, c.money.currency, locale)} none={Number(c.money.total) === 0}>
                                    {t('agency.of_store', { pct: formatPercent(c.money.share_pct / 100, locale, 1) })}
                                    {c.money.top_module ? ` · ${t(`agency.modules.${c.money.top_module}`)}` : null}
                                </Amount>
                                <TD className={cn('igr:text-right igr:whitespace-nowrap igr:tabular-nums', c.money.delta_pct === null && 'igr:text-muted-foreground')}>{formatDelta(c.money.delta_pct, locale)}</TD>
                                <TD>
                                    <UsageCell client={c} />
                                </TD>
                            </>
                        )}
                        {money.shown ? <LeftCell id={c.id} money={money} /> : null}
                        <TD className="igr:text-right">
                            <Button size="sm" variant="soft" onClick={() => onEnter(c)} aria-label={t('agency.enter_title', { client: c.name })}>
                                {t('agency.enter')}
                            </Button>
                        </TD>
                    </TR>
                ))}
            </TBody>
        </Table>
    );
}

/** Una cifra de la fila con su línea de apoyo; en cero va tenue y sola: «$0 · 0 ventas» en cada fila era ruido. */
function Amount({ value, none, children }: { value: string; none: boolean; children: ReactNode }) {
    return (
        <TD className="igr:text-right igr:tabular-nums">
            <div className={cn('igr:whitespace-nowrap', none ? 'igr:text-muted-foreground' : 'igr:font-medium igr:text-foreground')}>{value}</div>
            {none ? null : <div className="igr:text-caption igr:text-muted-foreground igr:xl:whitespace-nowrap">{children}</div>}
        </TD>
    );
}

/** Un cliente en el celular (0.84.0): el nombre y «Entrar» arriba, lo que tiene por revisar y las dos cifras del mes. */
function ClientItem({ client: c, showAccount, money: earned, onView, onEnter }: { client: AgencyClient; showAccount: boolean; money: ClientMoney; onView: () => void; onEnter: () => void }) {
    const { t, i18n } = useTranslation();
    const locale = i18n.language;
    const { money } = c;
    const { sales } = c.conversations;
    return (
        <li className="igr:space-y-3 igr:p-4">
            <div className="igr:flex igr:items-center igr:gap-3">
                <div className="igr:min-w-0 igr:flex-1">
                    <button
                        type="button"
                        onClick={onView}
                        className="igr:rounded-sm igr:text-left igr:text-body igr:font-semibold igr:break-words igr:underline-offset-4 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:min-h-10"
                    >
                        {c.name}
                    </button>
                    {showAccount && c.account ? <p className="igr:text-caption igr:text-muted-foreground">{c.account.name}</p> : null}
                </div>
                <Button variant="soft" onClick={onEnter} aria-label={t('agency.enter_title', { client: c.name })}>
                    <LogIn aria-hidden />
                    {t('agency.enter')}
                </Button>
            </div>
            <StateCell client={c} />
            {money === null || sales === null ? (
                <p className="igr:text-support igr:text-muted-foreground">{t(c.failed ? 'agency.pending.failed' : 'agency.pending.now')}</p>
            ) : (
                <dl className="igr:grid igr:grid-cols-2 igr:gap-3 igr:text-caption igr:text-muted-foreground">
                    <div className="igr:min-w-0">
                        <dt>{t('agency.columns.chat_sales')}</dt>
                        <dd className="igr:mt-0.5 igr:text-body igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(sales.total, sales.currency, locale)}</dd>
                        {sales.orders > 0 ? <dd>{t('agency.chat_sales_orders', { count: sales.orders })}</dd> : null}
                    </div>
                    <div className="igr:min-w-0">
                        <dt>{t('agency.columns.generated')}</dt>
                        <dd className="igr:mt-0.5 igr:text-body igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(money.total, money.currency, locale)}</dd>
                        {money.delta_pct !== null ? <dd>{t('agency.delta_short', { delta: formatDelta(money.delta_pct, locale) })}</dd> : null}
                    </div>
                    <VisitsFigure visits={c.visits} />
                </dl>
            )}
            <LeftLine id={c.id} money={earned} />
        </li>
    );
}

/** El texto de una señal, con «hace 3 horas» traducido aparte. */
function useChipText(): (chip: HealthChip) => string {
    const { t } = useTranslation();
    return (chip) => chip.text ?? t(chip.key, { ...chip.params, since: chip.since ? t(chip.since.key, { count: chip.since.count }) : '' });
}

/** Lo que el cliente tiene por revisar: lo más urgente con su punto de color y, debajo, lo demás en una línea de apoyo. */
function StateCell({ client }: { client: AgencyClient }) {
    const text = useChipText();
    const [first, ...rest] = healthChips(client);
    if (!first) {
        return null;
    }
    return (
        <div className="igr:flex igr:max-w-96 igr:min-w-0 igr:gap-2.5">
            <span className="igr:mt-1.5 igr:flex igr:h-2 igr:items-center">
                <StatusDot tone={first.tone} />
            </span>
            <div className="igr:min-w-0">
                <p className={cn('igr:text-support', first.signal === 'ok' ? 'igr:text-muted-foreground' : 'igr:font-medium igr:text-foreground')} data-signal={first.signal}>
                    {text(first)}
                </p>
                {rest.length > 0 ? (
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {rest.map((chip, i) => (
                            <Fragment key={`${chip.signal}-${i}`}>
                                {i > 0 ? ' · ' : null}
                                <span data-signal={chip.signal}>{text(chip)}</span>
                            </Fragment>
                        ))}
                    </p>
                ) : null}
            </div>
        </div>
    );
}

/** Lo que va del plan. La barra sale cuando ya va por la mitad: antes no dice nada que la cifra no diga. */
function UsageCell({ client }: { client: AgencyClient }) {
    const { t, i18n } = useTranslation();
    const locale = i18n.language;
    const { used, limit, pct, metric } = client.usage;
    const over = isOverLimit(client);
    const tone = over ? 'igr:bg-destructive-icon' : (pct ?? 0) >= 80 ? 'igr:bg-warning-icon' : 'igr:bg-primary';
    const text = used === null ? '—' : limit === null ? t(`agency.usage.${metric}`, { count: used, used: formatNumber(used, locale) }) : t(`agency.usage.${metric}_of`, { used: formatNumber(used, locale), limit: formatNumber(limit, locale) });
    return (
        <div className="igr:min-w-28">
            <div className={cn('igr:whitespace-nowrap igr:tabular-nums', !over && 'igr:text-muted-foreground')}>{text}</div>
            {client.billing.status === 'trial' ? <div className="igr:text-caption igr:text-muted-foreground">{t('agency.billing_status.trial')}</div> : null}
            {pct !== null && pct >= 50 ? (
                <div aria-hidden className="igr:mt-1 igr:h-1 igr:w-full igr:rounded-full igr:bg-muted">
                    <div className={cn('igr:h-1 igr:rounded-full', tone)} style={{ width: `${Math.min(100, pct)}%` }} />
                </div>
            ) : null}
        </div>
    );
}

/** Entrar a un cliente con el motivo a la vista: queda en el registro de actividad de ese negocio. */
function EnterDialog({ client, onClose }: { client: AgencyClient | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const enter = useEnterClient(workspace.id);
    const [reason, setReason] = useState('');
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (!client) return;
        enter.mutate(
            { client: client.id, reason },
            {
                onSuccess: (res) => {
                    onClose();
                    setReason('');
                    // La franja de soporte vuelve a este mismo panel (0.34.0, A14).
                    rememberSupportOrigin(workspace.id);
                    void navigate(`/w/${res.workspace_id}`);
                },
                onError: (error) => toast.error(t('errors.title'), isApiError(error) ? error.message : undefined),
            },
        );
    };
    return (
        <Dialog open={client !== null} onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent>
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('agency.enter_title', { client: client?.name ?? '' })}</DialogTitle>
                        <DialogDescription>{t('agency.enter_hint')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('agency.enter_reason')} optional>
                        {(field) => <Input {...field} value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t('agency.enter_example')} maxLength={255} />}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={enter.isPending}>
                            {t('agency.enter')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
