import { ArrowDownUp, Building2, CircleCheck, LogIn, MessageCircle, OctagonAlert, Plus, TriangleAlert } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type AgencyClient, useAgencyOverview, useEnterClient } from './api';
import { NewClientDialog } from './NewClientDialog';
import {
    CLIENT_FILTERS,
    type ClientFilter,
    type ClientSort,
    type HealthChip,
    billingNeedsAttention,
    filterClients,
    filterCounts,
    formatDelta,
    healthChips,
    isOverLimit,
    maxMoneyByCurrency,
    shareWidth,
    sortClients,
} from './model';
import { rememberSupportOrigin } from './support';

/*
 * Panel de clientes (M22). Cifras en tinta; la barra de «generado» es una sola
 * serie (un tono), relativa al cliente que más generó en su moneda; los estados llevan ícono
 * y texto, nunca solo color. Desde la 0.31.0 (A4) la lista abre por urgencia con
 * el estado de cada cliente en palabras: sus conversaciones primero.
 */
export function ClientsTab() {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = useAgencyOverview(workspace.id);
    const [filter, setFilter] = useState<ClientFilter>('all');
    const [search, setSearch] = useState('');
    const [sort, setSort] = useState<ClientSort>('urgency');
    const [dir, setDir] = useState<'asc' | 'desc'>('asc');
    const [entering, setEntering] = useState<AgencyClient | null>(null);
    const [creating, setCreating] = useState(false);

    const rows = useMemo(() => sortClients(filterClients(overview.data?.clients ?? [], filter, search), sort, dir), [overview.data, filter, search, sort, dir]);
    const counts = useMemo(() => filterCounts(overview.data?.clients ?? []), [overview.data]);
    const maxMoney = useMemo(() => maxMoneyByCurrency(rows), [rows]);

    if (overview.isError) {
        return <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />;
    }
    if (overview.isPending) {
        return <Skeleton className="igr:h-64 igr:w-full" />;
    }
    const data = overview.data;
    const locale = i18n.language;
    const toggleSort = (key: ClientSort) => {
        if (sort === key) {
            setDir(dir === 'asc' ? 'desc' : 'asc');
        } else {
            setSort(key);
            setDir(key === 'name' || key === 'urgency' ? 'asc' : 'desc');
        }
    };
    return (
        <div className="igr:space-y-4">
            <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:lg:grid-cols-5">
                <Tile label={t('agency.tiles.generated')} hint={t('agency.tiles.generated_hint')}>
                    {Object.keys(data.totals.money_by_currency).length === 0
                        ? formatMoney(0, workspace.currency, locale)
                        : Object.entries(data.totals.money_by_currency).map(([cur, v]) => (
                              <div key={cur}>{formatMoney(v, cur, locale)}</div>
                          ))}
                </Tile>
                <Tile label={t('agency.tiles.clients')}>{formatNumber(data.totals.clients, locale)}</Tile>
                <Tile
                    label={t('agency.tiles.needs_attention')}
                    hint={t('agency.tiles.needs_attention_hint')}
                    icon={data.totals.needs_attention > 0 ? <TriangleAlert className="igr:size-4 igr:text-warning" aria-hidden /> : null}
                    onClick={data.totals.needs_attention > 0 ? () => setFilter('attention') : undefined}
                >
                    {formatNumber(data.totals.needs_attention, locale)}
                </Tile>
                <Tile
                    label={t('agency.tiles.waiting')}
                    hint={t('agency.tiles.waiting_hint')}
                    icon={data.totals.waiting > 0 ? <MessageCircle className="igr:size-4 igr:text-warning" aria-hidden /> : null}
                    onClick={data.totals.waiting > 0 ? () => setFilter('waiting') : undefined}
                >
                    {formatNumber(data.totals.waiting, locale)}
                </Tile>
                <Tile label={t('agency.tiles.critical')} icon={data.totals.critical_insights > 0 ? <OctagonAlert className="igr:size-4 igr:text-destructive" aria-hidden /> : null}>
                    {formatNumber(data.totals.critical_insights, locale)}
                </Tile>
            </div>

            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button onClick={() => setCreating(true)} className="igr:order-last igr:ml-auto">
                    <Plus />
                    {t('agency.newClient.button')}
                </Button>
                <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('agency.filters.search')} className="igr:w-60" aria-label={t('agency.filters.search')} />
                <Select value={filter} onChange={(e) => setFilter(e.target.value as ClientFilter)} className="igr:w-64" aria-label={t('agency.filters.label')}>
                    {CLIENT_FILTERS.map((f) => (
                        <option key={f} value={f}>
                            {t('agency.filters.count', { label: t(`agency.filters.${f}`), count: counts[f] })}
                        </option>
                    ))}
                </Select>
            </div>

            {data.clients.length === 0 ? (
                <EmptyState
                    icon={Building2}
                    title={t('agency.empty')}
                    description={t('agency.newClient.emptyHelp')}
                    action={
                        <Button onClick={() => setCreating(true)}>
                            <Plus />
                            {t('agency.newClient.button')}
                        </Button>
                    }
                />
            ) : rows.length === 0 ? (
                <EmptyState icon={Building2} title={t('agency.no_results')} />
            ) : (
                <div className="igr:overflow-x-auto igr:rounded-lg igr:border">
                    <Table>
                        <THead>
                            <TR>
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="name" label={t('agency.columns.client')} />
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="urgency" label={t('agency.columns.state')} className="igr:min-w-64" />
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="conversations" label={t('agency.columns.chat_sales')} />
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="money" label={t('agency.columns.generated')} className="igr:min-w-56" />
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="delta" label={t('agency.columns.change')} />
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="critical" label={t('agency.columns.critical')} />
                                <SortHead sort={sort} dir={dir} onToggle={toggleSort} k="usage" label={t('agency.columns.usage')} />
                                <TH>{t('agency.columns.billing')}</TH>
                                <TH />
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((c) => (
                                <TR key={c.id}>
                                    <TD>
                                        <div className="igr:font-medium">{c.name}</div>
                                        {data.accounts.length > 1 && c.account ? <div className="igr:text-xs igr:text-muted-foreground">{c.account.name}</div> : null}
                                    </TD>
                                    <TD>
                                        <StateCell client={c} />
                                    </TD>
                                    <TD title={t('agency.columns.chat_sales_hint')}>
                                        <div className="igr:font-medium igr:tabular-nums">{formatMoney(c.conversations.sales.total, c.conversations.sales.currency, locale)}</div>
                                        <div className="igr:text-xs igr:text-muted-foreground">{t('agency.chat_sales_orders', { count: c.conversations.sales.orders })}</div>
                                    </TD>
                                    <TD>
                                        <div className="igr:flex igr:items-center igr:gap-2">
                                            <span className="igr:w-28 igr:shrink-0 igr:text-right igr:font-medium igr:tabular-nums">{formatMoney(c.money.total, c.money.currency, locale)}</span>
                                            <div className="igr:h-2 igr:flex-1 igr:min-w-16" title={t('agency.of_store', { pct: formatPercent(c.money.share_pct / 100, locale, 1) })}>
                                                <div className="igr:h-2 igr:rounded-r igr:bg-primary" style={{ width: `${shareWidth(Number(c.money.total), maxMoney[c.money.currency] ?? 0)}%` }} />
                                            </div>
                                        </div>
                                        <div className="igr:text-xs igr:text-muted-foreground">
                                            {t('agency.of_store', { pct: formatPercent(c.money.share_pct / 100, locale, 1) })}
                                            {c.money.top_module ? ` · ${t(`agency.modules.${c.money.top_module}`)}` : null}
                                        </div>
                                    </TD>
                                    <TD className="igr:tabular-nums">{formatDelta(c.money.delta_pct, locale)}</TD>
                                    <TD>
                                        {c.critical_insights > 0 ? (
                                            <Badge variant="destructive">
                                                <OctagonAlert className="igr:size-3" aria-hidden />
                                                {formatNumber(c.critical_insights, locale)}
                                            </Badge>
                                        ) : (
                                            <span className="igr:text-muted-foreground">0</span>
                                        )}
                                    </TD>
                                    <TD>
                                        <UsageCell client={c} locale={locale} />
                                    </TD>
                                    <TD>
                                        <Badge variant={billingNeedsAttention(c) ? 'warning' : 'outline'}>{t(`agency.billing_status.${c.billing.status ?? 'none'}`)}</Badge>
                                    </TD>
                                    <TD className="igr:text-right">
                                        <Button size="sm" variant="outline" onClick={() => setEntering(c)}>
                                            <LogIn aria-hidden />
                                            {t('agency.enter')}
                                        </Button>
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </div>
            )}
            <EnterDialog client={entering} onClose={() => setEntering(null)} />
            {creating && <NewClientDialog ws={workspace.id} accounts={data.accounts} onClose={() => setCreating(false)} />}
        </div>
    );
}

function SortHead({ k, label, className, sort, dir, onToggle }: { k: ClientSort; label: string; className?: string; sort: ClientSort; dir: 'asc' | 'desc'; onToggle: (k: ClientSort) => void }) {
    const { t } = useTranslation();
    return (
        <TH className={className} aria-sort={sort === k ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
            <button type="button" onClick={() => onToggle(k)} className="igr:inline-flex igr:items-center igr:gap-1 igr:hover:text-foreground" title={t('agency.sort_by', { column: label })}>
                {label}
                <ArrowDownUp className={cn('igr:size-3', sort === k ? 'igr:opacity-100' : 'igr:opacity-40')} aria-hidden />
            </button>
        </TH>
    );
}

function Tile({ label, hint, icon, onClick, children }: { label: string; hint?: string; icon?: ReactNode; onClick?: () => void; children: ReactNode }) {
    const body = (
        <>
            <div className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                {icon}
                {label}
            </div>
            <div className="igr:mt-1 igr:text-xl igr:font-semibold igr:tracking-tight igr:tabular-nums">{children}</div>
        </>
    );
    return onClick ? (
        <button type="button" onClick={onClick} title={hint} className="igr:rounded-lg igr:border igr:bg-card igr:px-4 igr:py-3 igr:text-left igr:hover:bg-accent">
            {body}
        </button>
    ) : (
        <div className="igr:rounded-lg igr:border igr:bg-card igr:px-4 igr:py-3" title={hint}>
            {body}
        </div>
    );
}

/** El texto de una señal, con «hace 3 horas» traducido aparte. */
function useChipText(): (chip: HealthChip) => string {
    const { t } = useTranslation();
    return (chip) => t(chip.key, { ...chip.params, since: chip.since ? t(chip.since.key, { count: chip.since.count }) : '' });
}

/** El estado del cliente en palabras: el motivo más urgente y, debajo, lo demás que tiene por revisar. */
function StateCell({ client }: { client: AgencyClient }) {
    const text = useChipText();
    const [first, ...rest] = healthChips(client);
    if (!first) {
        return null;
    }
    const Icon = first.tone === 'destructive' ? OctagonAlert : first.tone === 'warning' ? TriangleAlert : CircleCheck;
    return (
        <div className="igr:flex igr:max-w-80 igr:flex-col igr:items-start igr:gap-1">
            <Badge variant={first.tone} className="igr:whitespace-normal igr:text-left" data-signal={first.signal}>
                <Icon className="igr:size-3 igr:shrink-0" aria-hidden />
                {text(first)}
            </Badge>
            {rest.length > 0 ? (
                <div className="igr:flex igr:flex-wrap igr:gap-1">
                    {rest.map((chip) => (
                        <Badge key={chip.signal} variant="outline" className="igr:whitespace-normal igr:text-left" data-signal={chip.signal}>
                            {text(chip)}
                        </Badge>
                    ))}
                </div>
            ) : null}
        </div>
    );
}

function UsageCell({ client, locale }: { client: AgencyClient; locale: string }) {
    const { t } = useTranslation();
    const u = client.usage;
    const over = isOverLimit(client);
    const warn = !over && u.pct !== null && u.pct >= 80;
    return (
        <div className="igr:min-w-28">
            <div className="igr:flex igr:items-center igr:gap-1 igr:text-xs">
                {over ? <OctagonAlert className="igr:size-3 igr:text-destructive" aria-hidden /> : warn ? <TriangleAlert className="igr:size-3 igr:text-warning" aria-hidden /> : null}
                <span className="igr:tabular-nums">
                    {u.limit === null ? t('agency.usage_unlimited', { used: formatNumber(u.used, locale) }) : t('agency.usage_of', { used: formatNumber(u.used, locale), limit: formatNumber(u.limit, locale) })}
                </span>
            </div>
            {u.pct !== null ? (
                <div className="igr:mt-1 igr:h-1.5 igr:w-full igr:rounded-full igr:bg-muted" role="progressbar" aria-valuenow={Math.round(u.pct)} aria-valuemin={0} aria-valuemax={100}>
                    <div className={cn('igr:h-1.5 igr:rounded-full', over ? 'igr:bg-destructive' : warn ? 'igr:bg-warning' : 'igr:bg-primary')} style={{ width: `${Math.min(100, u.pct)}%` }} />
                </div>
            ) : null}
        </div>
    );
}

function EnterDialog({ client, onClose }: { client: AgencyClient | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const enter = useEnterClient(workspace.id);
    const [reason, setReason] = useState('');
    return (
        <Dialog open={client !== null} onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('agency.enter_title', { client: client?.name ?? '' })}</DialogTitle>
                    <DialogDescription>{t('agency.enter_hint')}</DialogDescription>
                </DialogHeader>
                <Input value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t('agency.enter_reason')} aria-label={t('agency.enter_reason')} maxLength={255} />
                <DialogFooter>
                    <Button
                        loading={enter.isPending}
                        onClick={() =>
                            client &&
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
                                    onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                                },
                            )
                        }
                    >
                        <LogIn aria-hidden />
                        {t('agency.enter_go')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
