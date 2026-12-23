import { Building2, CircleDollarSign, FilePlus2, Layers, Plus, Search } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input, Select } from '@/components/ui/input';
import { EmptyState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { MeterStatus } from '@/features/billing/UsageMeter';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { PlatformAccount, PlatformOverview } from './api';
import { BillingStateDialog, BillingStateNote } from './BillingState';
import { ChangePlanDialog, PlanPaymentNote, usePlanText } from './ChangePlan';
import { NewClientDialog } from './ClientForms';
import { CLIENT_FILTERS, type ClientFilter, clientFilterCounts, filterClients, worstUsage } from './clients';
import { ClientSheet } from './ClientSheet';
import { NewInvoiceDialog } from './NewInvoiceDialog';

type Action = 'plan' | 'billing' | 'invoice';

interface RowProps {
    account: PlatformAccount;
    data: PlatformOverview;
    onOpen: () => void;
    onAct: (action: Action) => void;
}

/**
 * Plataforma → Clientes: cada cliente con su plan, cómo va su cobro y lo que debe. El nombre abre su ficha; facturar, cambiar el plan o
 * el cobro van en «Más» y se confirman (0.84.0). El filtro queda en la dirección (`?ver=`).
 */
export function ClientsTab({ data }: { data: PlatformOverview }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const [params, setParams] = useSearchParams();
    const filter: ClientFilter = CLIENT_FILTERS.find((f) => f === params.get('ver')) ?? 'all';
    const [search, setSearch] = useState('');
    const [creating, setCreating] = useState(false);
    const [sheet, setSheet] = useState<{ id: string; invite: string | null } | null>(null);
    const [acting, setActing] = useState<{ account: PlatformAccount; action: Action } | null>(null);
    const rows = useMemo(() => filterClients(data.accounts, filter, search), [data.accounts, filter, search]);
    const counts = useMemo(() => clientFilterCounts(data.accounts), [data.accounts]);
    const setFilter = (next: ClientFilter) =>
        setParams(
            (now) => {
                now.delete('ver');
                if (next !== 'all') now.set('ver', next);
                return now;
            },
            { replace: true },
        );
    const stop = () => setActing(null);
    const newButton = (
        <Button onClick={() => setCreating(true)} className="igr:sm:ml-auto">
            <Plus aria-hidden />
            {t('platform.clients.new')}
        </Button>
    );
    const props = (account: PlatformAccount): RowProps => ({
        account,
        data,
        onOpen: () => setSheet({ id: account.id, invite: null }),
        onAct: (action) => setActing({ account, action }),
    });

    return (
        <div className="igr:space-y-4">
            {data.accounts.length === 0 ? (
                <EmptyState icon={Building2} title={t('platform.accounts.empty')} description={t('platform.clients.emptyHelp')} action={newButton} />
            ) : (
                <>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <div className="igr:relative igr:min-w-0 igr:flex-1 igr:basis-full igr:sm:max-w-72 igr:sm:basis-40">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('platform.clients.search')} aria-label={t('platform.clients.search')} className="igr:pl-9" />
                        </div>
                        <Select value={filter} onChange={(e) => setFilter(e.target.value as ClientFilter)} aria-label={t('platform.clients.show')} className="igr:max-sm:min-w-0 igr:max-sm:flex-1 igr:sm:w-auto">
                            {CLIENT_FILTERS.map((f) => (
                                <option key={f} value={f}>
                                    {t('platform.clients.filterCount', { label: t(`platform.clients.filters.${f}`), count: counts[f] })}
                                </option>
                            ))}
                        </Select>
                        {newButton}
                    </div>
                    {rows.length === 0 ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-2 igr:py-8 igr:text-support igr:text-muted-foreground">
                            {t('platform.clients.noMatches')}
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => {
                                    setSearch('');
                                    setFilter('all');
                                }}
                            >
                                {t('platform.invoices.clearFilters')}
                            </Button>
                        </div>
                    ) : (
                        <Card className="igr:overflow-hidden">
                            {phone ? (
                                <ul aria-label={t('platform.tabs.accounts')} className="igr:divide-y">
                                    {rows.map((a) => (
                                        <ClientItem key={a.id} {...props(a)} />
                                    ))}
                                </ul>
                            ) : (
                                <Table aria-label={t('platform.tabs.accounts')}>
                                    <THead>
                                        <TR>
                                            <TH>{t('platform.accounts.account')}</TH>
                                            <TH>{t('platform.accounts.plan')}</TH>
                                            <TH>{t('platform.accounts.status')}</TH>
                                            <TH>{t('platform.accounts.usage')}</TH>
                                            <TH>{t('platform.accounts.invoices')}</TH>
                                            <TH>
                                                <span className="igr:sr-only">{t('platform.accounts.actions')}</span>
                                            </TH>
                                        </TR>
                                    </THead>
                                    <TBody>
                                        {rows.map((a) => (
                                            <ClientRow key={a.id} {...props(a)} />
                                        ))}
                                    </TBody>
                                </Table>
                            )}
                        </Card>
                    )}
                </>
            )}
            {creating ? (
                <NewClientDialog
                    plans={data.plans}
                    onClose={() => setCreating(false)}
                    onCreated={(id, invite) => {
                        setCreating(false);
                        setSheet({ id, invite });
                    }}
                />
            ) : null}
            {sheet ? <ClientSheet id={sheet.id} inviteUrl={sheet.invite} onClose={() => setSheet(null)} /> : null}
            {acting?.action === 'plan' ? <ChangePlanDialog account={acting.account} plans={data.plans} onClose={stop} /> : null}
            {acting?.action === 'billing' ? <BillingStateDialog account={acting.account} onClose={stop} /> : null}
            {acting?.action === 'invoice' ? <NewInvoiceDialog account={acting.account} onClose={stop} /> : null}
        </div>
    );
}

function ClientName({ account: a, onOpen }: Pick<RowProps, 'account' | 'onOpen'>) {
    const { t } = useTranslation();
    return (
        <>
            <button
                type="button"
                onClick={onOpen}
                className="igr:rounded-sm igr:text-left igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                {a.name}
            </button>
            <div className="igr:text-caption igr:text-muted-foreground">
                {[a.type === 'agency' ? t('platform.clients.types.agency') : null, t('platform.accounts.workspaces', { count: a.workspaces.length })].filter(Boolean).join(' · ')}
            </div>
        </>
    );
}

/** Dentro del plan es lo normal: solo se marca a quien se acerca o se pasó. */
function UsageText({ account }: { account: PlatformAccount }) {
    const { t } = useTranslation();
    const state = worstUsage(account);
    return state === 'ok' ? <span className="igr:text-muted-foreground">{t('billing.meter.ok')}</span> : <MeterStatus state={state} />;
}

function DueText({ account: a }: { account: PlatformAccount }): ReactNode {
    const { t } = useTranslation();
    if (a.open_invoices === 0) return <span className="igr:text-muted-foreground">—</span>;
    return (
        <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-1.5">
            {t('platform.accounts.openInvoices', { count: a.open_invoices })}
            {a.overdue_invoices > 0 ? <Badge variant="destructive">{t('platform.accounts.overdue', { count: a.overdue_invoices })}</Badge> : null}
        </span>
    );
}

function ClientMenu({ account, onAct }: Pick<RowProps, 'account' | 'onAct'>) {
    const { t } = useTranslation();
    return (
        <MoreMenu size="sm" label={t('platform.clients.moreFor', { name: account.name })}>
            <DropdownMenuItem onSelect={() => onAct('invoice')}>
                <FilePlus2 />
                {t('platform.invoices.create')}
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onAct('plan')}>
                <Layers />
                {t('platform.accounts.changePlan')}
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onAct('billing')}>
                <CircleDollarSign />
                {t('platform.billing.changeAction')}
            </DropdownMenuItem>
        </MoreMenu>
    );
}

function ClientRow({ account: a, data, onOpen, onAct }: RowProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const plan = usePlanText(data.plans);
    return (
        <TR>
            <TD className="igr:min-w-44">
                <ClientName account={a} onOpen={onOpen} />
            </TD>
            <TD className="igr:min-w-40">
                <div className={a.plan_id === null ? 'igr:text-muted-foreground' : undefined}>{plan.name(a.plan_id)}</div>
                <div className="igr:max-w-60 igr:text-caption igr:text-muted-foreground">
                    {a.plan_id !== null && !a.subscription ? <p>{t(`platform.accounts.cycle_${a.billing_cycle}`)}</p> : null}
                    <PlanPaymentNote account={a} />
                </div>
            </TD>
            <TD>
                <BillingStateNote account={a} locale={workspace.locale} />
            </TD>
            <TD>
                <UsageText account={a} />
            </TD>
            <TD>
                <DueText account={a} />
            </TD>
            <TD>
                <div className="igr:flex igr:justify-end igr:gap-1.5">
                    <Button size="sm" variant="soft" onClick={onOpen} aria-label={t('platform.clients.openFor', { name: a.name })}>
                        {t('platform.clients.open')}
                    </Button>
                    <ClientMenu account={a} onAct={onAct} />
                </div>
            </TD>
        </TR>
    );
}

/** Un cliente en el celular: el nombre y «Más» arriba, el plan debajo y, solo si hay algo por mirar, el cobro, el uso y lo que debe. */
function ClientItem({ account: a, data, onOpen, onAct }: RowProps) {
    const { workspace } = useWorkspace();
    const plan = usePlanText(data.plans);
    const calm = a.billing_status === 'active' && !a.by_hand && !a.workspaces.some((ws) => ws.usage_status);
    return (
        <li className="igr:space-y-2 igr:p-4 igr:text-support">
            <div className="igr:flex igr:items-start igr:gap-3">
                <div className="igr:min-w-0 igr:flex-1">
                    <ClientName account={a} onOpen={onOpen} />
                </div>
                <ClientMenu account={a} onAct={onAct} />
            </div>
            <div>
                <p>{plan.full(a)}</p>
                <PlanPaymentNote account={a} />
            </div>
            {calm ? null : <BillingStateNote account={a} locale={workspace.locale} />}
            {worstUsage(a) === 'ok' ? null : (
                <div>
                    <UsageText account={a} />
                </div>
            )}
            {a.open_invoices > 0 ? <DueText account={a} /> : null}
        </li>
    );
}
