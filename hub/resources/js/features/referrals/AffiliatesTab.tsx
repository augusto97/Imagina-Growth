import { Archive, HandCoins, KeyRound, Link2, Megaphone, Pencil, Plus, ShoppingBag, Ticket, Users, Wallet } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { IconTile } from '@/components/ui/icon-tile';
import { ErrorState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { AffiliateDialog } from './AffiliateDialog';
import { useAffiliateActions, useAffiliates } from './api';
import { ArchivedAffiliates } from './ArchivedAffiliates';
import { PortalLinkDialog } from './PortalLinkDialog';
import { commissionTotals, shares } from './preview';
import type { Affiliate } from './types';

/** Afiliados, influencers y aliados: cupón y enlace propios, comisión, cuánto venden y cuánto se les debe. */
export function AffiliatesTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const affiliates = useAffiliates(workspace.id);
    const { archive } = useAffiliateActions(workspace.id);
    const [editing, setEditing] = useState<Affiliate | 'new' | null>(null);
    const [portal, setPortal] = useState<Affiliate | null>(null);
    const [archiving, setArchiving] = useState<Affiliate | null>(null);
    const money = (v: string | number | undefined) => formatMoney(v ?? 0, workspace.currency, workspace.locale);

    if (affiliates.isPending) {
        return (
            <div className="igr:space-y-4">
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
                <Skeleton className="igr:h-72 igr:rounded-xl" />
            </div>
        );
    }
    if (blockedByError(affiliates)) {
        return <ErrorState error={affiliates.error} onRetry={() => void affiliates.refetch()} />;
    }
    const list = [...affiliates.data].sort((a, b) => Number(b.stats?.revenue ?? 0) - Number(a.stats?.revenue ?? 0));
    const totals = commissionTotals(list);
    const bars = shares(list.map((a) => Number(a.stats?.revenue ?? 0)));

    const dialogs = (
        <>
            {editing !== null ? <AffiliateDialog affiliate={editing === 'new' ? null : editing} onClose={() => setEditing(null)} /> : null}
            {portal !== null ? <PortalLinkDialog affiliate={portal} onClose={() => setPortal(null)} /> : null}
            <ConfirmDialog
                open={archiving !== null}
                onOpenChange={(open) => (!open ? setArchiving(null) : undefined)}
                title={t('referrals.affiliates.archiveTitle', { name: archiving?.name ?? '' })}
                description={t('referrals.affiliates.archiveDescription')}
                confirmLabel={t('referrals.affiliates.archive')}
                cancelLabel={t('referrals.cancel')}
                tone="danger"
                loading={archive.isPending}
                onConfirm={() =>
                    archiving &&
                    archive.mutate(archiving.id, {
                        onSuccess: () => {
                            toast.success(t('referrals.affiliates.archived'));
                            setArchiving(null);
                        },
                    })
                }
            />
        </>
    );

    if (list.length === 0) {
        return (
            <>
                <StartAffiliates canManage={canManage} onAdd={() => setEditing('new')} />
                <div className="igr:mt-4">
                    <ArchivedAffiliates />
                </div>
                {dialogs}
            </>
        );
    }

    return (
        <div className="igr:space-y-4">
            <StaleLine query={affiliates} />
            <StatGrid>
                <StatCard label={t('referrals.affiliates.kpi.active')} value={formatNumber(totals.active, workspace.locale)} icon={Users} hint={t('referrals.affiliates.kpi.total', { count: list.length })} />
                <StatCard label={t('referrals.affiliates.revenue')} value={money(totals.revenue)} icon={ShoppingBag} hint={t('referrals.affiliates.kpi.orders', { count: totals.orders, n: formatNumber(totals.orders, workspace.locale) })} />
                <StatCard label={t('referrals.affiliates.toApprove')} value={money(totals.pending)} icon={HandCoins} help={t('referrals.affiliates.kpi.toApproveHelp')} hint={t('referrals.affiliates.kpi.toApproveHint')} />
                <StatCard label={t('referrals.affiliates.toPay')} value={money(totals.approved)} icon={Wallet} help={t('referrals.affiliates.kpi.toPayHelp')} hint={t('referrals.affiliates.kpi.paid', { amount: money(totals.paid) })} />
            </StatGrid>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-support igr:text-muted-foreground">{t('referrals.affiliates.listHelp')}</p>
                {canManage ? (
                    <Button onClick={() => setEditing('new')}>
                        <Plus />
                        {t('referrals.affiliates.add')}
                    </Button>
                ) : null}
            </div>
            <Card className="igr:overflow-hidden">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('referrals.affiliates.name')}</TH>
                            <TH>{t('referrals.affiliates.codes')}</TH>
                            <TH>{t('referrals.affiliates.commission')}</TH>
                            <TH className="igr:text-right">{t('referrals.affiliates.orders')}</TH>
                            <TH className="igr:w-48">{t('referrals.affiliates.revenue')}</TH>
                            <TH className="igr:text-right">{t('referrals.affiliates.toApprove')}</TH>
                            <TH className="igr:text-right">{t('referrals.affiliates.toPay')}</TH>
                            {canManage ? <TH className="igr:w-10" aria-label={t('referrals.affiliates.actions')} /> : null}
                        </TR>
                    </THead>
                    <TBody>
                        {list.map((a, i) => (
                            <TR key={a.id}>
                                <TD>
                                    <span className="igr:flex igr:items-center igr:gap-2.5">
                                        <Avatar name={a.name} seed={a.id} />
                                        <span className="igr:min-w-0">
                                            <Link to={`afiliados/${a.id}`} className="igr:block igr:truncate igr:font-medium igr:hover:underline igr:focus-visible:underline">
                                                {a.name}
                                            </Link>
                                            <span className="igr:mt-0.5 igr:flex igr:gap-1">
                                                <Badge variant="outline">{t(`referrals.affiliates.kinds.${a.kind}`)}</Badge>
                                                {a.status === 'paused' ? <Badge variant="warning">{t('referrals.affiliates.statuses.paused')}</Badge> : null}
                                            </span>
                                        </span>
                                    </span>
                                </TD>
                                <TD>
                                    <span className="igr:flex igr:flex-wrap igr:gap-1">
                                        <CodeChip icon={Link2}>?ref={a.link_code}</CodeChip>
                                        {a.coupon_codes.map((c) => (
                                            <CodeChip key={c} icon={Ticket}>
                                                {c}
                                            </CodeChip>
                                        ))}
                                    </span>
                                </TD>
                                <TD className="igr:max-w-56 igr:text-caption igr:text-muted-foreground">{a.commission_label}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(a.stats?.orders ?? 0, workspace.locale)}</TD>
                                <TD>
                                    <span className="igr:block igr:text-right igr:font-medium igr:tabular-nums">{money(a.stats?.revenue)}</span>
                                    <span className="igr:mt-1 igr:block igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                                        <span className="igr:block igr:h-full igr:rounded-full igr:bg-violet-500" style={{ width: `${Math.round((bars[i] ?? 0) * 100)}%` }} />
                                    </span>
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">{money(a.stats?.pending)}</TD>
                                <TD className="igr:text-right igr:font-medium igr:tabular-nums">{money(a.stats?.approved)}</TD>
                                {canManage ? (
                                    <TD className="igr:text-right">
                                        <MoreMenu label={t('referrals.affiliates.more', { name: a.name })} size="sm">
                                            <DropdownMenuItem onSelect={() => setPortal(a)}>
                                                <KeyRound />
                                                {t('referrals.affiliates.portalLink')}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem onSelect={() => setEditing(a)}>
                                                <Pencil />
                                                {t('referrals.affiliates.edit')}
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem onSelect={() => setArchiving(a)} className="igr:text-destructive">
                                                <Archive />
                                                {t('referrals.affiliates.archive')}
                                            </DropdownMenuItem>
                                        </MoreMenu>
                                    </TD>
                                ) : null}
                            </TR>
                        ))}
                    </TBody>
                </Table>
            </Card>
            <ArchivedAffiliates />
            {dialogs}
        </div>
    );
}

/** Un código del afiliado (enlace o cupón) en letra de máquina, con su ícono. */
export function CodeChip({ icon: Icon, children }: { icon: typeof Ticket; children: ReactNode }) {
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:bg-muted/50 igr:px-1.5 igr:py-0.5 igr:font-mono igr:text-caption">
            <Icon className="igr:size-3 igr:text-muted-foreground" aria-hidden />
            {children}
        </span>
    );
}

/** Sin afiliados: para qué sirven, cómo funcionan y un creador de ejemplo con sus cifras. */
function StartAffiliates({ canManage, onAdd }: { canManage: boolean; onAdd: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: number) => formatMoney(v, workspace.currency, workspace.locale);
    const sample = workspace.currency === 'COP' ? 2_400_000 : workspace.currency === 'MXN' ? 18_000 : 950;
    const points = [t('referrals.affiliates.start.point1'), t('referrals.affiliates.start.point2'), t('referrals.affiliates.start.point3')];
    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <Card className="igr:p-5 igr:sm:p-6">
                <IconTile icon={Megaphone} tone="violet" />
                <h2 className="igr:mt-3 igr:text-section igr:font-semibold igr:tracking-tight">{t('referrals.affiliates.emptyTitle')}</h2>
                <p className="igr:mt-1 igr:max-w-xl igr:text-support igr:text-muted-foreground">{t('referrals.affiliates.emptyDescription')}</p>
                <ul className="igr:mt-5 igr:space-y-2.5">
                    {points.map((p) => (
                        <li key={p} className="igr:flex igr:gap-2.5 igr:text-support">
                            <span className="igr:mt-1.5 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" aria-hidden />
                            {p}
                        </li>
                    ))}
                </ul>
                {canManage ? (
                    <Button className="igr:mt-6" onClick={onAdd}>
                        <Plus />
                        {t('referrals.affiliates.add')}
                    </Button>
                ) : null}
            </Card>
            <aside className="igr:space-y-3" aria-label={t('referrals.affiliates.start.exampleTitle')}>
                <h2 className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-semibold">
                    {t('referrals.affiliates.start.exampleTitle')}
                    <Badge variant="outline">{t('referrals.preview.example')}</Badge>
                </h2>
                <Card className="igr:p-4">
                    <div className="igr:flex igr:items-center igr:gap-3">
                        <Avatar name={t('referrals.affiliates.start.exampleName')} seed="ejemplo" size="lg" />
                        <div className="igr:min-w-0">
                            <p className="igr:truncate igr:font-semibold">{t('referrals.affiliates.start.exampleName')}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('referrals.affiliates.start.exampleKind')}</p>
                        </div>
                    </div>
                    <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1">
                        <CodeChip icon={Link2}>?ref=laura</CodeChip>
                        <CodeChip icon={Ticket}>LAURA10</CodeChip>
                    </div>
                    <dl className="igr:mt-4 igr:grid igr:grid-cols-3 igr:gap-2 igr:border-t igr:pt-3">
                        <div>
                            <dt className="igr:text-caption igr:text-muted-foreground">{t('referrals.affiliates.orders')}</dt>
                            <dd className="igr:font-semibold igr:tabular-nums">18</dd>
                        </div>
                        <div>
                            <dt className="igr:text-caption igr:text-muted-foreground">{t('referrals.affiliates.revenue')}</dt>
                            <dd className="igr:font-semibold igr:tabular-nums">{money(sample)}</dd>
                        </div>
                        <div>
                            <dt className="igr:text-caption igr:text-muted-foreground">{t('referrals.report.commission')}</dt>
                            <dd className="igr:font-semibold igr:tabular-nums">{money(sample / 10)}</dd>
                        </div>
                    </dl>
                </Card>
                <p className="igr:text-caption igr:text-muted-foreground">{t('referrals.affiliates.start.exampleHelp')}</p>
            </aside>
        </div>
    );
}
