import { ArrowLeft, FileImage, HandCoins, KeyRound, Link2, Pencil, Plus, Receipt, ShoppingBag, Ticket, UserX, Wallet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatRelative } from '@/lib/format';
import { useFormatters } from '@/features/analytics/format';
import { Breadcrumbs, useAutoCrumbs } from '@/components/ui/page-header';
import { blockedByError } from '@/lib/staleQuery';
import { AffiliateDialog } from './AffiliateDialog';
import { CodeChip } from './AffiliatesTab';
import { useAffiliate } from './api';
import { ConversionsTable } from './ConversionsTable';
import { RestoreAffiliate } from './ArchivedAffiliates';
import { PortalLinkDialog } from './PortalLinkDialog';
import { StoreCouponDialog } from './StoreCouponDialog';
import type { AffiliateDetail } from './types';

/** Detalle de un afiliado: sus cifras, enlaces, cupones, material y pedidos. */
export function AffiliateDetailPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { affiliateId } = useParams();
    const canManage = useCan('manageMarketing');
    const fmt = useFormatters();
    const detail = useAffiliate(workspace.id, affiliateId);
    const [editing, setEditing] = useState(false);
    const [portal, setPortal] = useState(false);
    const [coupon, setCoupon] = useState(false);
    const listUrl = `/w/${workspace.id}/referidos?tab=afiliados`;

    const crumbs = useAutoCrumbs();
    // La última miga lleva a la pestaña de afiliados (no al resumen).
    const crumbItems = crumbs.map((c, i) => (i === crumbs.length - 1 ? { ...c, to: listUrl } : c));
    const back = <Breadcrumbs className="igr:mb-3" items={crumbItems} />;
    if (detail.isPending) {
        return (
            <>
                {back}
                <div className="igr:mb-5 igr:flex igr:items-center igr:gap-3">
                    <Skeleton className="igr:size-12 igr:rounded-full" />
                    <div className="igr:space-y-2">
                        <Skeleton className="igr:h-6 igr:w-56" />
                        <Skeleton className="igr:h-3.5 igr:w-72" />
                    </div>
                </div>
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
                <Skeleton className="igr:mt-4 igr:h-64 igr:rounded-xl" />
            </>
        );
    }
    if (blockedByError(detail)) {
        return (
            <>
                {back}
                {isApiError(detail.error, 'not_found') ? (
                    // Un enlace viejo o un afiliado de otro negocio: no es un error del sistema, solo no existe aquí.
                    <EmptyState
                        icon={UserX}
                        title={t('referrals.affiliates.notFound')}
                        description={t('referrals.affiliates.notFoundHelp')}
                        action={
                            <Button variant="outline" asChild>
                                <Link to={listUrl}>
                                    <ArrowLeft />
                                    {t('referrals.affiliates.backToList')}
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <ErrorState error={detail.error} onRetry={() => void detail.refetch()} />
                )}
            </>
        );
    }
    const a = detail.data;
    const paid = Math.max(0, Number(a.stats.commission) - Number(a.stats.pending) - Number(a.stats.approved));

    return (
        <>
            <StaleLine query={detail} />
            {/* El encabezado ya trae la miga: antes salía dos veces. */}
            <PageHeader
                breadcrumb={crumbItems}
                title={
                    <span className="igr:flex igr:items-center igr:gap-3">
                        <Avatar name={a.name} seed={a.id} size="lg" />
                        <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            {a.name}
                            <Badge variant="outline">{t(`referrals.affiliates.kinds.${a.kind}`)}</Badge>
                            {a.status !== 'active' ? <Badge variant="warning">{t(`referrals.affiliates.statuses.${a.status}`)}</Badge> : null}
                        </span>
                    </span>
                }
                description={a.commission_label}
                actions={
                    canManage && a.status === 'archived' ? (
                        <RestoreAffiliate affiliate={a} />
                    ) : canManage ? (
                        <div className="igr:flex igr:gap-2">
                            <Button variant="outline" onClick={() => setEditing(true)}>
                                <Pencil />
                                {t('referrals.affiliates.edit')}
                            </Button>
                            <Button onClick={() => setPortal(true)}>
                                <KeyRound />
                                {t('referrals.affiliates.portalLink')}
                            </Button>
                        </div>
                    ) : undefined
                }
            />
            <div className="igr:space-y-4">
                <StatGrid>
                    <StatCard label={t('referrals.affiliates.revenue')} value={fmt.money(Number(a.stats.revenue))} icon={ShoppingBag} hint={t('referrals.affiliates.kpi.orders', { count: a.stats.orders, n: fmt.number(a.stats.orders) })} />
                    <StatCard label={t('referrals.report.commission')} value={fmt.money(Number(a.stats.commission))} icon={HandCoins} hint={t('referrals.affiliates.kpi.paid', { amount: fmt.money(paid) })} />
                    <StatCard label={t('referrals.affiliates.toApprove')} value={fmt.money(Number(a.stats.pending))} icon={Receipt} help={t('referrals.affiliates.kpi.toApproveHelp')} />
                    <StatCard label={t('referrals.affiliates.toPay')} value={fmt.money(Number(a.stats.approved))} icon={Wallet} help={t('referrals.affiliates.kpi.toPayHelp')} />
                </StatGrid>
                <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem]">
                    <Card className="igr:overflow-hidden">
                        <CardHeader>
                            <CardTitle>{t('referrals.affiliates.ordersTitle')}</CardTitle>
                            <CardDescription>{t('referrals.affiliates.ordersHelp')}</CardDescription>
                        </CardHeader>
                        {a.conversions.length === 0 ? (
                            <CardContent>
                                <EmptyState size="compact" icon={Receipt} title={t('referrals.conversions.emptyTitle')} description={t('referrals.conversions.emptyDescription')} />
                            </CardContent>
                        ) : (
                            <ConversionsTable rows={a.conversions} showAffiliate={false} />
                        )}
                    </Card>
                    <div className="igr:space-y-4">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('referrals.affiliates.linksTitle')}</CardTitle>
                                <CardDescription>{t('referrals.affiliates.linksHelp')}</CardDescription>
                            </CardHeader>
                            <CardContent className="igr:space-y-3">
                                {a.links.map((l) => (
                                    <CopyField key={l.url} label={l.site} value={l.url} mono />
                                ))}
                                <div>
                                    <p className="igr:text-support igr:font-medium">{t('referrals.affiliates.coupons')}</p>
                                    <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1">
                                        <CodeChip icon={Link2}>?ref={a.link_code}</CodeChip>
                                        {a.coupon_codes.map((c) => (
                                            <CodeChip key={c} icon={Ticket}>
                                                {c}
                                            </CodeChip>
                                        ))}
                                    </div>
                                    {canManage && a.status !== 'archived' && a.links.length > 0 ? (
                                        <Button variant="outline" size="sm" className="igr:mt-2" aria-haspopup="dialog" onClick={() => setCoupon(true)}>
                                            <Plus />
                                            {t('referrals.storeCoupon.open')}
                                        </Button>
                                    ) : null}
                                </div>
                                <UniqueCodesLine affiliate={a} />
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {a.portal_sent_at ? t('referrals.affiliates.portalSent', { when: formatRelative(a.portal_sent_at, workspace.locale) }) : t('referrals.affiliates.portalNever')}
                                </p>
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('referrals.affiliates.material')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {a.material.length === 0 ? (
                                    <p className="igr:text-support igr:text-muted-foreground">{t('referrals.affiliates.noMaterial')}</p>
                                ) : (
                                    <ul className="igr:space-y-1.5 igr:text-support">
                                        {a.material.map((m) => (
                                            <li key={m.url} className="igr:flex igr:items-center igr:gap-2">
                                                <FileImage className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                                <a href={m.url} target="_blank" rel="noopener noreferrer" className="igr:truncate igr:text-primary igr:hover:underline">
                                                    {m.label}
                                                </a>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>
            {editing ? <AffiliateDialog affiliate={a} onClose={() => setEditing(false)} /> : null}
            {coupon ? <StoreCouponDialog affiliate={a} onClose={() => setCoupon(false)} /> : null}
            {portal ? <PortalLinkDialog affiliate={a} onClose={() => setPortal(false)} /> : null}
        </>
    );
}

/**
 * «Un código distinto por cada visita» (0.56.0): el descuento y los días, y cuántos códigos se entregaron y usaron.
 * Solo los conteos: los códigos de otras personas nunca se muestran.
 */
function UniqueCodesLine({ affiliate }: { affiliate: AffiliateDetail }) {
    const { t } = useTranslation();
    const fmt = useFormatters();
    const settings = affiliate.unique_codes;
    const stats = affiliate.unique_stats ?? { issued: 0, used: 0 };
    if (!settings?.enabled && stats.issued === 0) return null;
    return (
        <p className="igr:text-caption igr:text-muted-foreground" data-testid="unique-codes-line">
            <span className="igr:font-medium igr:text-foreground">{t('referrals.affiliates.unique.title')}</span>
            {': '}
            {settings?.enabled ? t('referrals.affiliates.unique.summary', { label: affiliate.unique_codes_label ?? '', count: settings.expires_in_days }) : t('referrals.affiliates.unique.off')}
            {' · '}
            {t('referrals.affiliates.unique.stats', { issued: fmt.number(stats.issued), used: fmt.number(stats.used) })}
        </p>
    );
}
