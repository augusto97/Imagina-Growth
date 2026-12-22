import { ArrowRight, BookmarkPlus, CalendarClock, ChevronRight, CircleCheck, CircleMinus, Copy, Megaphone, MessageCircleReply, MousePointerClick, Pause, Pencil, Play, Send, Trophy, Users, Wallet, XCircle } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { HeroCard } from '@/components/ui/hero-card';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { CostNote, formatCost, formatCostPerSale, formatRoi } from '@/features/analytics/cost';
import { errorMessage } from '@/features/contacts/errors';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { useCampaignActions, useCampaignOptions, useCampaignReport } from './api';
import { ChannelLabel, StatusBadge } from './labels';
import { CouponPauseNotice, CouponResults } from './CampaignCoupon';
import { CampaignHoldNotice } from './CampaignHold';
import { MissingState } from './MissingState';
import { repliesLine } from './money';
import { SaveAsTemplateDialog } from './SaveAsTemplateDialog';
import type { CampaignDetail, CampaignProgress, CampaignReport } from './types';
import { AutoBreadcrumbs } from '@/components/ui/page-header';

/** Embudo de entrega: cada paso como proporción de los enviados. */
export function funnelSteps(report: CampaignReport, channel: CampaignDetail['channel']) {
    const d = report.delivery;
    const base = d.sent;
    const steps = [
        { key: 'sent', value: d.sent },
        { key: 'delivered', value: d.delivered },
        { key: channel === 'email' ? 'opened' : 'read', value: channel === 'email' ? d.opened : d.read },
        { key: 'clicked', value: d.clicked },
    ];
    return steps.map((s) => ({ ...s, ratio: base > 0 ? s.value / base : 0 }));
}

/** El paso a paso del embudo (0.61.0): qué parte del paso anterior llegó a este; null en el primero o sin base. */
export function stepConversion(steps: readonly { value: number }[], i: number): number | null {
    const prev = steps[i - 1];
    const cur = steps[i];
    if (!prev || !cur || prev.value <= 0) return null;
    return Math.min(1, cur.value / prev.value);
}

/** La plantilla que se ve en el reporte: la de la campaña o la de su primera variante. */
export function reportTemplate(campaign: Pick<CampaignDetail, 'template_id' | 'variants'>): string | null {
    return campaign.template_id ?? campaign.variants[0]?.template_id ?? null;
}

export function CampaignDetailPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { campaignId = '' } = useParams();
    const data = useCampaignReport(workspace.id, campaignId);
    const back = <AutoBreadcrumbs />;
    if (data.isError) {
        // Un ID que no existe (o de otro espacio de trabajo): decirlo y volver, no «Algo salió mal» (0.61.0).
        if (isApiError(data.error, 'not_found')) {
            return (
                <>
                    {back}
                    <MissingState
                        icon={Megaphone}
                        title={t('campaigns.notFound.title')}
                        description={t('campaigns.notFound.description')}
                        backTo={`/w/${workspace.id}/campanas`}
                        backLabel={t('campaigns.notFound.back')}
                    />
                </>
            );
        }
        return (
            <>
                {back}
                <ErrorState error={data.error} onRetry={() => void data.refetch()} />
            </>
        );
    }
    if (data.isPending) {
        return (
            <>
                {back}
                <Skeleton className="igr:mb-2 igr:h-9 igr:w-80" />
                <Skeleton className="igr:mb-6 igr:h-5 igr:w-96" />
                <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_360px]">
                    <div className="igr:space-y-4">
                        <Skeleton className="igr:h-36 igr:rounded-xl" />
                        <StatGrid className="igr:lg:grid-cols-2 igr:2xl:grid-cols-4">
                            {Array.from({ length: 4 }, (_, i) => (
                                <StatCardSkeleton key={i} />
                            ))}
                        </StatGrid>
                        <Skeleton className="igr:h-64 igr:rounded-xl" />
                    </div>
                    <Skeleton className="igr:hidden igr:h-[520px] igr:rounded-xl igr:xl:block" />
                </div>
            </>
        );
    }
    const { campaign, report } = data.data;

    return (
        <>
            {back}
            <Header campaign={campaign} />
            {report.progress ? <SendingProgress progress={report.progress} paused={campaign.status === 'paused'} auto={campaign.hold?.auto === true} /> : null}
            <Overview campaign={campaign} report={report} />
        </>
    );
}

/** «Van 200 de 5.000»: con un dominio de correo nuevo o un tope del número, el resto sale otro día (0.75.0). */
export function SendingProgress({ progress: p, paused, auto = false }: { progress: CampaignProgress; paused: boolean; /** Sigue sola cuando se arregle lo que la detiene (0.77.0). */ auto?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (p.total === 0) return null;
    const label = t('campaigns.progress.label', { sent: formatNumber(p.sent, workspace.locale), total: formatNumber(p.total, workspace.locale) });
    const why = paused
        ? t(auto ? 'campaigns.progress.held' : 'campaigns.progress.paused')
        : p.next_at
          ? t(p.reason === 'account_cap' ? 'campaigns.progress.nextCap' : 'campaigns.progress.next', { when: formatDateTime(p.next_at, workspace.locale, workspace.timezone) })
          : null;
    return (
        <div className="igr:mb-4 igr:space-y-2 igr:rounded-xl igr:border igr:bg-card igr:p-4">
            <p className="igr:font-medium igr:tabular-nums">{label}</p>
            <Progress value={p.sent / p.total} label={label} tone={paused ? 'warning' : 'brand'} />
            {why ? <p className="igr:text-caption igr:text-muted-foreground">{why}</p> : null}
        </div>
    );
}

function Header({ campaign }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const navigate = useNavigate();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const [confirmCancel, setConfirmCancel] = useState(false);
    const base = `/w/${workspace.id}/campanas`;
    const when = campaign.started_at ?? campaign.send_at;
    const error = [actions.pause, actions.resume, actions.cancel, actions.duplicate].find((m) => m.isError)?.error;
    const canPause = ['scheduled', 'sending'].includes(campaign.status);
    const canCancel = ['scheduled', 'sending', 'paused'].includes(campaign.status);
    const duplicate = () => actions.duplicate.mutate(undefined, { onSuccess: (c) => void navigate(`${base}/${c.id}/editar`) });

    // La acción principal según el estado; lo demás va en «Más acciones».
    const primary = !canManage ? null : campaign.editable ? (
        <Button asChild>
            <Link to={`${base}/${campaign.id}/editar`}>
                <Pencil />
                {campaign.status === 'draft' ? t('campaigns.actions.continue') : t('campaigns.actions.edit')}
            </Link>
        </Button>
    ) : canPause ? (
        <Button variant="outline" loading={actions.pause.isPending} onClick={() => actions.pause.mutate()}>
            <Pause />
            {t('campaigns.actions.pause')}
        </Button>
    ) : campaign.status === 'paused' ? (
        <Button loading={actions.resume.isPending} onClick={() => actions.resume.mutate()}>
            <Play />
            {t('campaigns.actions.resume')}
        </Button>
    ) : (
        <Button variant="outline" loading={actions.duplicate.isPending} onClick={duplicate}>
            <Copy />
            {t('campaigns.actions.duplicate')}
        </Button>
    );
    const primaryIsDuplicate = canManage && !campaign.editable && !canPause && campaign.status !== 'paused';

    return (
        <>
            <PageHeader
                breadcrumb={false}
                title={campaign.name}
                description={
                    <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-2">
                        <StatusBadge status={campaign.status} />
                        <ChannelLabel channel={campaign.channel} />
                        {when ? <span>· {formatDateTime(when, workspace.locale, workspace.timezone)}</span> : null}
                        {campaign.finished_at ? (
                            <span>· {t('campaigns.detail.finished', { when: formatDateTime(campaign.finished_at, workspace.locale, workspace.timezone) })}</span>
                        ) : null}
                    </span>
                }
                actions={
                    canManage ? (
                        <>
                            <MoreMenu label={t('campaigns.more')}>
                                {!primaryIsDuplicate ? (
                                    <DropdownMenuItem onSelect={duplicate}>
                                        <Copy className="igr:size-4" />
                                        {t('campaigns.actions.duplicate')}
                                    </DropdownMenuItem>
                                ) : null}
                                <DropdownMenuItem asChild>
                                    <Link to={base}>
                                        <Megaphone className="igr:size-4" />
                                        {t('campaigns.notFound.back')}
                                    </Link>
                                </DropdownMenuItem>
                                {canCancel ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem onSelect={() => setConfirmCancel(true)} className="igr:text-destructive">
                                            <XCircle className="igr:size-4" />
                                            {t('campaigns.actions.cancel')}
                                        </DropdownMenuItem>
                                    </>
                                ) : null}
                            </MoreMenu>
                            {primary}
                        </>
                    ) : null
                }
            />
            <FieldError message={error ? errorMessage(error, t) : undefined} />
            <div className="igr:mb-4 igr:space-y-2 igr:empty:hidden">
                <CampaignHoldNotice campaign={campaign} workspaceId={workspace.id} />
                <CouponPauseNotice campaign={campaign} workspaceId={workspace.id} locale={workspace.locale} timezone={workspace.timezone} />
            </div>
            <Dialog open={confirmCancel} onOpenChange={setConfirmCancel}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('campaigns.cancel.title')}</DialogTitle>
                        <DialogDescription>{t('campaigns.cancel.description')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirmCancel(false)}>
                            {t('common.back')}
                        </Button>
                        <Button
                            variant="destructive"
                            loading={actions.cancel.isPending}
                            onClick={() => actions.cancel.mutate(undefined, { onSuccess: () => setConfirmCancel(false) })}
                        >
                            {t('campaigns.cancel.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * La columna de la derecha del reporte (0.61.0): el mensaje como le llegó a la persona y los datos de la campaña (a
 * quién, por dónde, cuándo, grupo de control y prueba A/B). Desde la 0.62.0 el mensaje es de la campaña: se edita en el
 * asistente mientras se puede y, después, se guarda como plantilla para repetir lo que funcionó.
 */
function SideRail({ campaign }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const options = useCampaignOptions(workspace.id);
    const templateId = reportTemplate(campaign);
    const own = (campaign.messages ?? []).find((m) => m.id === templateId && m.owned) ?? null;
    const [saveAs, setSaveAs] = useState(false);
    const linkClass = 'igr:inline-flex igr:items-center igr:gap-0.5 igr:rounded-sm igr:text-caption igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring';
    const names = new Map((options.data?.segments ?? []).map((s) => [s.id, s.name]));
    const include = campaign.audience.segments_include.map((id) => names.get(id) ?? null).filter((n): n is string => n !== null);
    const exclude = campaign.audience.segments_exclude.map((id) => names.get(id) ?? null).filter((n): n is string => n !== null);
    const audience = campaign.audience.all_contacts ? t('campaigns.listV2.audienceAll') : include.length > 0 ? include.join(', ') : options.isPending ? '…' : t('campaigns.listV2.audienceNone');
    const rows: { label: string; value: string }[] = [
        { label: t('campaigns.report.side.audience'), value: audience },
        ...(exclude.length > 0 ? [{ label: t('campaigns.report.side.excluded'), value: exclude.join(', ') }] : []),
        { label: t('campaigns.report.side.channel'), value: t(`campaigns.channel.${campaign.channel}`) },
        {
            label: t('campaigns.report.side.when'),
            value: campaign.started_at
                ? formatDateTime(campaign.started_at, workspace.locale, workspace.timezone)
                : campaign.send_at
                  ? formatDateTime(campaign.send_at, workspace.locale, workspace.timezone)
                  : t('campaigns.list.whenNow'),
        },
        ...(campaign.send_until ? [{ label: t('campaigns.limits.untilShort'), value: formatDateTime(campaign.send_until, workspace.locale, workspace.timezone) }] : []),
        ...(campaign.daily_cap ? [{ label: t('campaigns.limits.perDay'), value: t('campaigns.limits.perDayValue', { n: formatNumber(campaign.daily_cap, workspace.locale) }) }] : []),
        { label: t('campaigns.report.side.holdout'), value: campaign.holdout_pct > 0 ? formatPercent(campaign.holdout_pct / 100, workspace.locale) : t('campaigns.report.side.none') },
        ...(campaign.is_ab ? [{ label: t('campaigns.report.side.ab'), value: t('campaigns.report.side.abValue', { count: campaign.variants.length }) }] : []),
    ];
    return (
        <aside className="igr:space-y-4 igr:xl:sticky igr:xl:top-4" aria-label={t('campaigns.report.side.label')}>
            <Card className="igr:overflow-hidden">
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-b igr:px-4 igr:py-3">
                    <h2 className="igr:text-support igr:font-semibold">{t('campaigns.report.side.message')}</h2>
                    {templateId && own === null ? (
                        <Link to={`/w/${workspace.id}/plantillas/${templateId}`} className={linkClass}>
                            {t('campaigns.report.side.openTemplate')}
                            <ChevronRight className="igr:size-3.5" aria-hidden />
                        </Link>
                    ) : own && campaign.editable && canManage ? (
                        <Link to={`/w/${workspace.id}/campanas/${campaign.id}/editar?paso=message`} className={linkClass}>
                            {t('campaigns.report.side.editMessage')}
                            <ChevronRight className="igr:size-3.5" aria-hidden />
                        </Link>
                    ) : own && canManage ? (
                        <button type="button" onClick={() => setSaveAs(true)} className={linkClass}>
                            <BookmarkPlus className="igr:mr-0.5 igr:size-3.5" aria-hidden />
                            {t('campaigns.message.saveAsTemplate')}
                        </button>
                    ) : null}
                </div>
                <div className="igr:bg-muted/30 igr:p-4">
                    {templateId ? <TemplatePreview templateId={templateId} channel={campaign.channel} /> : <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.listV2.noMessage')}</p>}
                </div>
            </Card>
            {own ? <SaveAsTemplateDialog open={saveAs} onOpenChange={setSaveAs} templateId={own.id} defaultName={campaign.name} /> : null}
            <Card className="igr:p-4">
                <h2 className="igr:mb-2 igr:text-support igr:font-semibold">{t('campaigns.report.side.details')}</h2>
                <dl className="igr:divide-y igr:text-support">
                    {rows.map((r) => (
                        <div key={r.label} className="igr:flex igr:justify-between igr:gap-4 igr:py-2">
                            <dt className="igr:shrink-0 igr:text-muted-foreground">{r.label}</dt>
                            <dd className="igr:min-w-0 igr:text-right igr:font-medium">{r.value}</dd>
                        </div>
                    ))}
                </dl>
            </Card>
        </aside>
    );
}

function Overview({ campaign, report }: { campaign: CampaignDetail; report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const d = report.delivery;
    const recipients = report.recipients.total - report.recipients.holdout;
    const notStarted = campaign.status === 'draft' || campaign.status === 'awaiting_meta' || (campaign.status === 'scheduled' && report.recipients.total === 0);

    if (notStarted) {
        return (
            <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_360px] igr:xl:items-start">
                <NotStarted campaign={campaign} />
                <SideRail campaign={campaign} />
            </div>
        );
    }

    const revenue = report.revenue.total;
    const base = d.delivered > 0 ? d.delivered : d.sent;
    const engaged = campaign.channel === 'email' ? d.opened : d.read;
    return (
        <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_360px] igr:xl:items-start">
            <div className="igr:min-w-0 igr:space-y-4">
                <HeroCard
                    icon={Wallet}
                    eyebrow={t('campaigns.report.heroEyebrow')}
                    value={formatMoney(report.revenue.total, report.currency, locale)}
                    description={
                        revenue > 0
                            ? t('campaigns.report.heroHelp', { count: report.revenue.orders, n: formatNumber(report.revenue.orders, locale) })
                            : campaign.status === 'sending'
                              ? t('campaigns.report.heroSending')
                              : t('campaigns.report.heroEmpty')
                    }
                >
                    {report.uplift && report.uplift.incremental_revenue > 0 ? (
                        <p className="igr:text-support igr:text-foreground">{t('campaigns.report.incremental', { amount: formatMoney(report.uplift.incremental_revenue, report.currency, locale) })}</p>
                    ) : null}
                    <RepliesNote report={report} />
                    <CouponResults report={report} locale={locale} />
                </HeroCard>
                <StatGrid className="igr:lg:grid-cols-2 igr:2xl:grid-cols-4">
                    <StatCard
                        icon={Users}
                        tone="slate"
                        label={t('campaigns.report.recipients')}
                        value={formatNumber(recipients, locale)}
                        hint={report.recipients.holdout > 0 ? t('campaigns.report.holdoutHint', { n: formatNumber(report.recipients.holdout, locale) }) : t('campaigns.report.sentHint', { n: formatNumber(d.sent, locale) })}
                        hintLines={2}
                    />
                    <StatCard
                        icon={Send}
                        tone="sky"
                        label={t(campaign.channel === 'email' ? 'campaigns.report.openRate' : campaign.channel === 'whatsapp' ? 'campaigns.report.readRate' : 'campaigns.report.deliveryRate')}
                        value={campaign.channel === 'sms' ? (d.sent > 0 ? formatPercent(d.delivered / d.sent, locale, 1) : '—') : base > 0 ? formatPercent(engaged / base, locale, 1) : '—'}
                        hint={t('campaigns.report.deliveredHint', { n: formatNumber(d.delivered, locale) })}
                    />
                    <StatCard
                        icon={MousePointerClick}
                        tone="violet"
                        label={t('campaigns.report.clicks')}
                        value={formatNumber(d.clicked, locale)}
                        hint={d.click_rate !== null ? t('campaigns.report.clickRate', { pct: formatPercent(d.click_rate, locale, 1) }) : undefined}
                    />
                    <StatCard
                        icon={Wallet}
                        tone="emerald"
                        label={t('analytics.cost.cost')}
                        value={formatCost(report.cost, report.cost.meta.currency, locale)}
                        hint={report.cost.roi !== null ? t('campaigns.report.roiHint', { roi: formatRoi(report.cost.roi, locale), perSale: formatCostPerSale(report.cost, report.cost.meta.currency, locale) }) : t('analytics.cost.estimated')}
                        hintLines={2}
                    />
                </StatGrid>
                <CostNote meta={report.cost.meta} locale={locale} />
                <Funnel campaign={campaign} report={report} />
                <Uplift report={report} />
                {campaign.is_ab ? <Variants report={report} /> : null}
                <RecipientsBreakdown report={report} />
            </div>
            <SideRail campaign={campaign} />
        </div>
    );
}

/** Todavía no sale (borrador, esperando a Meta o programada): qué falta, cuándo sale y el botón para seguir. */
function NotStarted({ campaign }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const locale = workspace.locale;
    const willSend = campaign.compliance_check?.will_send ?? campaign.recipients_estimate ?? null;
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:flex igr:flex-col igr:gap-4 igr:p-6 igr:sm:flex-row igr:sm:items-start">
                <span className="igr:grid igr:size-11 igr:shrink-0 igr:place-items-center igr:rounded-xl igr:bg-brand-soft igr:text-brand-soft-foreground">
                    <CalendarClock className="igr:size-5" aria-hidden />
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 className="igr:text-section igr:font-semibold">{t('campaigns.detail.notStarted')}</h2>
                    <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                        {campaign.status === 'awaiting_meta'
                            ? t('campaigns.waCompose.awaitingHelp')
                            : campaign.status === 'draft'
                              ? t('campaigns.detail.draftHelp')
                              : t('campaigns.detail.scheduledHelp', {
                                    count: campaign.compliance_check?.will_send ?? 0,
                                    when: formatDateTime(campaign.send_at, locale, workspace.timezone),
                                })}
                    </p>
                    {canManage && campaign.editable ? (
                        <Button asChild className="igr:mt-4">
                            <Link to={`/w/${workspace.id}/campanas/${campaign.id}/editar${campaign.status === 'draft' ? '' : '?paso=review'}`}>
                                {campaign.status === 'draft' ? t('campaigns.actions.continue') : t('campaigns.actions.edit')}
                                <ArrowRight />
                            </Link>
                        </Button>
                    ) : null}
                </div>
            </div>
            <div className="igr:grid igr:grid-cols-2 igr:divide-x igr:border-t igr:bg-muted/20 igr:sm:grid-cols-3">
                <div className="igr:p-4">
                    <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.detail.willReach')}</p>
                    <p className="igr:mt-1 igr:text-[20px]/[28px] igr:font-semibold igr:tabular-nums">{willSend !== null ? formatNumber(willSend, locale) : '—'}</p>
                </div>
                <div className="igr:p-4">
                    <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.detail.costEstimate')}</p>
                    <p className="igr:mt-1 igr:text-[20px]/[28px] igr:font-semibold igr:tabular-nums">{campaign.cost_estimate_usd !== null ? formatMoney(campaign.cost_estimate_usd, 'USD', locale) : '—'}</p>
                </div>
                <div className="igr:col-span-2 igr:border-t igr:p-4 igr:sm:col-span-1 igr:sm:border-t-0">
                    <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.detail.sendsAt')}</p>
                    <p className="igr:mt-1 igr:text-[20px]/[28px] igr:font-semibold">{campaign.send_at ? formatDateTime(campaign.send_at, locale, workspace.timezone) : t('campaigns.list.whenNow')}</p>
                </div>
            </div>
        </Card>
    );
}

/**
 * El embudo (0.61.0): una columna por paso con su barra (proporción de los enviados), la cifra y, entre pasos, qué
 * parte del anterior llegó a este. Una sola serie, sin paleta categórica; la cifra siempre en texto.
 */
function Funnel({ campaign, report }: { campaign: CampaignDetail; report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const steps = funnelSteps(report, campaign.channel);
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('campaigns.report.funnel')}</CardTitle>
                <CardDescription>
                    {campaign.channel === 'email'
                        ? report.delivery.opened_excludes_mpp
                            ? t('campaigns.report.opensNoMpp')
                            : t('campaigns.report.opensMaybeMpp')
                        : t('campaigns.report.funnelHelp')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <ol className="igr:grid igr:grid-cols-2 igr:gap-3 igr:md:grid-cols-4">
                    {steps.map((s, i) => {
                        const conv = stepConversion(steps, i);
                        return (
                            <li key={s.key} className="igr:relative igr:min-w-0">
                                <div className="igr:flex igr:h-32 igr:items-end igr:overflow-hidden igr:rounded-lg igr:bg-muted/50" aria-hidden>
                                    <div
                                        className={cn('igr:w-full igr:rounded-t-md igr:transition-[height]', i === 0 ? 'igr:bg-primary' : 'igr:bg-primary/70')}
                                        style={{ height: `${String(Math.max(s.value > 0 ? 3 : 0, Math.round(s.ratio * 100)))}%` }}
                                    />
                                </div>
                                <p className="igr:mt-2 igr:text-caption igr:font-medium igr:text-muted-foreground">{t(`campaigns.report.step.${s.key}`)}</p>
                                <p className="igr:text-[20px]/[28px] igr:font-semibold igr:tabular-nums">{formatNumber(s.value, workspace.locale)}</p>
                                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                    {i === 0 ? t('campaigns.report.funnelBase') : t('campaigns.report.ofSent', { pct: formatPercent(s.ratio, workspace.locale, 1) })}
                                </p>
                                {conv !== null ? (
                                    <span className="igr:absolute igr:top-2 igr:left-2 igr:rounded-full igr:bg-card igr:px-1.5 igr:py-0.5 igr:text-[11px] igr:font-medium igr:tabular-nums igr:text-muted-foreground igr:shadow-xs" title={t('campaigns.report.stepConversion')}>
                                        {t('campaigns.report.ofPrevious', { pct: formatPercent(conv, workspace.locale) })}
                                    </span>
                                ) : null}
                            </li>
                        );
                    })}
                </ol>
                <p className="igr:mt-4 igr:text-xs igr:text-muted-foreground">
                    {t('campaigns.report.unsubscribed', { n: formatNumber(report.delivery.unsubscribed, workspace.locale) })} ·{' '}
                    {t('campaigns.report.failed', { n: formatNumber(report.delivery.failed, workspace.locale) })}
                </p>
            </CardContent>
        </Card>
    );
}

function Uplift({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const u = report.uplift;
    const pp = (v: number) => `${v >= 0 ? '+' : ''}${(v * 100).toLocaleString(workspace.locale, { maximumFractionDigits: 1 })} pp`;
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('campaigns.report.uplift')}</CardTitle>
                <CardDescription>{u ? t('campaigns.report.upliftHelp', { days: u.window_days }) : t('campaigns.report.noHoldout')}</CardDescription>
            </CardHeader>
            {u ? (
                <CardContent className="igr:space-y-3">
                    <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                        <div>
                            <p className="igr:text-xs igr:text-muted-foreground">{t('campaigns.report.treatment')}</p>
                            <p className="igr:text-lg igr:font-semibold igr:tabular-nums">{formatPercent(u.treatment.rate, workspace.locale, 1)}</p>
                            <p className="igr:text-xs igr:text-muted-foreground">
                                {t('campaigns.report.converted', {
                                    n: formatNumber(u.treatment.converted, workspace.locale),
                                    of: formatNumber(u.treatment.recipients, workspace.locale),
                                })}
                            </p>
                        </div>
                        <div>
                            <p className="igr:text-xs igr:text-muted-foreground">{t('campaigns.report.control')}</p>
                            <p className="igr:text-lg igr:font-semibold igr:tabular-nums">{formatPercent(u.control.rate, workspace.locale, 1)}</p>
                            <p className="igr:text-xs igr:text-muted-foreground">
                                {t('campaigns.report.converted', {
                                    n: formatNumber(u.control.converted, workspace.locale),
                                    of: formatNumber(u.control.recipients, workspace.locale),
                                })}
                            </p>
                        </div>
                    </div>
                    <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-[13px]">
                        {u.significant ? (
                            <CircleCheck className="igr:size-4 igr:text-success" aria-hidden="true" />
                        ) : (
                            <CircleMinus className="igr:size-4 igr:text-muted-foreground" aria-hidden="true" />
                        )}
                        <span>
                            <strong>{pp(u.lift)}</strong> {t('campaigns.report.ci', { low: pp(u.ci_low), high: pp(u.ci_high) })} ·{' '}
                            {u.significant ? t('campaigns.report.significant') : t('campaigns.report.notSignificant')}
                        </span>
                    </p>
                    <p className="igr:text-[13px]">{t('campaigns.report.incremental', { amount: formatMoney(u.incremental_revenue, report.currency, workspace.locale) })}</p>
                    {!u.complete ? <p className="igr:text-xs igr:text-muted-foreground">{t('campaigns.report.windowOpen')}</p> : null}
                </CardContent>
            ) : null}
        </Card>
    );
}

function Variants({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = Object.entries(report.variants).sort(([a], [b]) => a.localeCompare(b));
    const maxRate = Math.max(0.0001, ...rows.map(([, v]) => v.click_rate));
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('campaigns.report.variants')}</CardTitle>
                <CardDescription>
                    {!report.winner_variant
                        ? t('campaigns.report.winnerPending')
                        : report.ab_outcome === 'tie'
                          ? t('campaigns.report.winnerTie', { variants: (report.ab_tied ?? []).join(' y '), variant: report.winner_variant })
                          : report.ab_outcome === 'no_data'
                            ? t('campaigns.report.winnerNoData', { variant: report.winner_variant })
                            : t('campaigns.report.winnerChosen', { variant: report.winner_variant })}
                </CardDescription>
            </CardHeader>
            <Table>
                <THead>
                    <TR>
                        <TH>{t('campaigns.report.variant')}</TH>
                        <TH className="igr:text-right">{t('campaigns.report.sent')}</TH>
                        <TH className="igr:text-right">{t('campaigns.report.clicks')}</TH>
                        <TH>{t('campaigns.report.clickRateCol')}</TH>
                        <TH className="igr:text-right">{t('campaigns.report.revenue')}</TH>
                        <TH className="igr:text-right">{t('campaigns.report.revenuePerSent')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {rows.map(([key, v]) => (
                        <TR key={key}>
                            <TD className="igr:font-medium">
                                {key}
                                {report.winner_variant === key && (report.ab_outcome ?? 'winner') === 'winner' ? (
                                    <Badge variant="success" className="igr:ml-2">
                                        <Trophy className="igr:size-3" aria-hidden="true" />
                                        {t('campaigns.report.winner')}
                                    </Badge>
                                ) : null}
                            </TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatNumber(v.sent, workspace.locale)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatNumber(v.clicks, workspace.locale)}</TD>
                            <TD>
                                <div className="igr:flex igr:items-center igr:gap-2">
                                    <div className="igr:h-1.5 igr:w-24 igr:rounded-full igr:bg-muted">
                                        <div className="igr:h-1.5 igr:rounded-full igr:bg-primary" style={{ width: `${Math.round((v.click_rate / maxRate) * 100)}%` }} />
                                    </div>
                                    <span className="igr:text-xs igr:tabular-nums">{formatPercent(v.click_rate, workspace.locale, 1)}</span>
                                </div>
                            </TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatMoney(v.revenue, report.currency, workspace.locale)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatMoney(v.revenue_per_sent, report.currency, workspace.locale)}</TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </Card>
    );
}

function RecipientsBreakdown({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const statuses = Object.entries(report.recipients.by_status).sort(([, a], [, b]) => b - a);
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('campaigns.report.recipientsTitle')}</CardTitle>
                <CardDescription>{t('campaigns.report.recipientsHelp')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                <ul className="igr:space-y-1">
                    {statuses.map(([status, n]) => (
                        <li key={status} className="igr:flex igr:justify-between igr:text-[13px]">
                            <span>{t(`campaigns.recipientStatus.${status}`, { defaultValue: status })}</span>
                            <span className="igr:tabular-nums">{formatNumber(n, workspace.locale)}</span>
                        </li>
                    ))}
                </ul>
                <ul className="igr:space-y-1">
                    {report.recipients.reasons.length === 0 ? <li className="igr:text-[13px] igr:text-muted-foreground">{t('campaigns.report.noReasons')}</li> : null}
                    {report.recipients.reasons.map((r) => (
                        <li key={`${r.status}-${r.reason}`} className="igr:flex igr:justify-between igr:gap-2 igr:text-[13px]">
                            <span>
                                {t(`campaigns.reasons.${r.reason}`, { defaultValue: r.reason })}{' '}
                                <span className="igr:text-xs igr:text-muted-foreground">({t(`campaigns.recipientStatus.${r.status}`, { defaultValue: r.status })})</span>
                            </span>
                            <span className="igr:tabular-nums">{formatNumber(r.count, workspace.locale)}</span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

/** «Te respondieron: respondieron 84 → 12 ventas en el chat» con lo vendido ahí (M6). Sin respuestas, nada. */
function RepliesNote({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const r = report.replies;
    const line = repliesLine(t, 'campaigns.money', r, workspace.locale);
    if (!r || line === null) {
        return null;
    }
    return (
        <p className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:text-foreground" title={t('campaigns.money.repliedHelp', { days: r.window_days })}>
            <MessageCircleReply className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
            <span className="igr:tabular-nums">{line}</span>
            {r.chat_sales.orders > 0 ? (
                <span className="igr:text-muted-foreground igr:tabular-nums">· {t('campaigns.money.chatAmount', { amount: formatMoney(r.chat_sales.revenue, report.currency, workspace.locale) })}</span>
            ) : null}
        </p>
    );
}
