import { Copy, Megaphone, Pause, Pencil, Play, XCircle } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { ApprovalNotice } from '@/features/approvals/ApprovalNotice';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useCampaignActions, useCampaignReport } from './api';
import { CouponPauseNotice } from './CampaignCoupon';
import { CampaignHoldNotice } from './CampaignHold';
import { NeedReportCard } from './coupon-need/NeedReportCard';
import { NeedWaiting } from './coupon-need/NeedWaiting';
import { ChannelLabel, isWaiting, StatusBadge } from './labels';
import { MissingState } from './MissingState';
import { PaceCard } from './pace/PaceCard';
import { FunnelCard, MoneyCard, PeopleCard, UpliftCard, VariantsCard } from './ReportCards';
import { ReportSide } from './ReportSide';
import { whenLabel } from './sendWindow';
import type { CampaignDetail, CampaignProgress, CampaignReport } from './types';
import { willReceive } from './wizard';

/** Dos columnas desde `xl`: a la izquierda lo que cambia; a la derecha, el mensaje y con qué se armó. */
const COLUMNS = 'igr:grid igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px] igr:xl:items-start igr:xl:gap-6';

export function CampaignDetailPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { campaignId = '' } = useParams();
    const data = useCampaignReport(workspace.id, campaignId);
    const back = <AutoBreadcrumbs />;
    if (blockedByError(data)) {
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
                <div className={COLUMNS}>
                    <div className="igr:space-y-4">
                        <Skeleton className="igr:h-44 igr:rounded-xl" />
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
            <StaleLine query={data} />
            {back}
            <Header campaign={campaign} progress={report.progress ?? null} />
            <div className={COLUMNS}>
                <div className="igr:min-w-0 igr:space-y-4">
                    {campaign.pace && campaign.status !== 'draft' ? <PaceCard campaign={campaign} progress={report.progress ?? null} /> : report.progress ? <SendingProgress progress={report.progress} paused={campaign.status === 'paused'} auto={campaign.hold?.auto === true} /> : null}
                    <Overview campaign={campaign} report={report} />
                </div>
                <ReportSide campaign={campaign} />
            </div>
        </>
    );
}

/** Por qué esperan los que faltan: el tope de la cuenta, el de promociones de cada persona (0.84.0) u otra cosa. Los del mensaje sin cupón esperan a Meta, sin hora (0.94.0). */
function nextKey(reason: string | null): 'next' | 'nextCap' | 'nextFrequency' {
    if (reason === 'account_cap' || reason === 'provider_cap') return 'nextCap';
    return reason?.startsWith('frequency_') === true ? 'nextFrequency' : 'next';
}

/**
 * «Van 200 de 5.000»: con un dominio de correo nuevo o un tope del número, el resto sale otro día (0.75.0). Si todavía no salió
 * ninguno porque es de noche, domingo o festivo, dice cuándo empieza (0.84.0).
 */
export function SendingProgress({ progress: p, paused, auto = false }: { progress: CampaignProgress; paused: boolean; /** Sigue sola cuando se arregle lo que la detiene (0.77.0). */ auto?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (p.total === 0) return null;
    const n = (value: number) => formatNumber(value, workspace.locale);
    const when = p.next_at ? whenLabel(t, p.next_at, workspace.locale, workspace.timezone) : null;
    if (!paused && p.sent === 0 && when !== null) {
        return (
            <Card>
                <CardHeading className="igr:grid-cols-1" title={t('campaigns.progress.starts', { when })} description={t('campaigns.progress.startsHelp', { count: p.total, n: n(p.total) })} />
            </Card>
        );
    }
    const label = t('campaigns.progress.label', { sent: n(p.sent), total: n(p.total) });
    const why = paused ? t(auto ? 'campaigns.progress.held' : 'campaigns.progress.paused') : when !== null ? t(`campaigns.progress.${nextKey(p.reason)}`, { when }) : p.reason === 'plain' ? t('campaigns.progress.nextPlain') : null;
    return (
        <Card className="igr:space-y-2 igr:p-4 igr:sm:p-5">
            <p className="igr:font-medium igr:tabular-nums">{label}</p>
            <Progress value={p.sent / p.total} label={label} tone={paused ? 'warning' : 'brand'} />
            {why ? <p className="igr:text-support igr:text-muted-foreground">{why}</p> : null}
        </Card>
    );
}

function Header({ campaign, progress }: { campaign: CampaignDetail; progress: CampaignProgress | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const navigate = useNavigate();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const [confirmCancel, setConfirmCancel] = useState(false);
    const base = `/w/${workspace.id}/campanas`;
    const when = campaign.started_at ?? campaign.send_at;
    const error = [actions.pause, actions.resume, actions.cancel, actions.duplicate].find((m) => m.isError)?.error;
    const preparing = campaign.status === 'preparing';
    const canPause = ['scheduled', 'preparing', 'sending'].includes(campaign.status);
    const canCancel = ['scheduled', 'preparing', 'sending', 'paused'].includes(campaign.status);
    const duplicate = () => actions.duplicate.mutate(undefined, { onSuccess: (c) => void navigate(`${base}/${c.id}/editar`) });

    // La acción principal según el estado; lo demás va en «Más acciones».
    const edits = campaign.editable && !preparing; // mientras se prepara, lo primero es poder pararla
    const primary = !canManage ? null : edits ? (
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
    const primaryIsDuplicate = canManage && !edits && !canPause && campaign.status !== 'paused';

    return (
        <>
            <PageHeader
                breadcrumb={false}
                title={campaign.name}
                meta={<StatusBadge status={campaign.status} progress={progress} />}
                description={
                    <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-x-2">
                        <ChannelLabel channel={campaign.channel} />
                        {when && !isWaiting(campaign.status, progress) ? <span>· {formatDateTime(when, workspace.locale, workspace.timezone)}</span> : null}
                    </span>
                }
                actions={
                    canManage ? (
                        <>
                            <MoreMenu label={t('campaigns.more')}>
                                {preparing ? (
                                    <DropdownMenuItem asChild>
                                        <Link to={`${base}/${campaign.id}/editar`}>
                                            <Pencil className="igr:size-4" />
                                            {t('campaigns.actions.edit')}
                                        </Link>
                                    </DropdownMenuItem>
                                ) : edits && canPause ? (
                                    <DropdownMenuItem onSelect={() => actions.pause.mutate()}>
                                        <Pause className="igr:size-4" />
                                        {t('campaigns.actions.pause')}
                                    </DropdownMenuItem>
                                ) : null}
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
                <ApprovalNotice campaign={campaign} canManage={canManage} />
                <NeedWaiting campaign={campaign} />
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

function Overview({ campaign, report }: { campaign: CampaignDetail; report: CampaignReport }) {
    const noList = report.recipients.total === 0;
    if (campaign.status === 'draft' || campaign.status === 'awaiting_meta' || campaign.status === 'preparing' || (campaign.status === 'scheduled' && noList)) {
        return <NotStarted campaign={campaign} />;
    }
    // Aprobada pero todavía no es su hora: aún no hay nada que contar, salvo quiénes quedaron por fuera.
    if (isWaiting(campaign.status, report.progress)) return Object.keys(report.recipients.by_status).length > 1 ? <PeopleCard report={report} /> : null;
    return (
        <>
            <MoneyCard campaign={campaign} report={report} />
            <FunnelCard campaign={campaign} report={report} />
            {report.uplift ? <UpliftCard uplift={report.uplift} currency={report.currency} /> : null}
            {report.coupon_need ? <NeedReportCard need={report.coupon_need} currency={report.currency} /> : null}
            {campaign.is_ab ? <VariantsCard report={report} /> : null}
            <PeopleCard report={report} />
        </>
    );
}

/** Todavía no sale (borrador, esperando a Meta, preparándose o programada): qué falta, cuándo sale, a cuántas y cuánto cuesta. */
function NotStarted({ campaign }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const people = campaign.compliance_check ? willReceive(campaign.compliance_check) : campaign.recipients_estimate;
    const cost = campaign.cost_estimate_usd;
    const text = {
        draft: { title: t('campaigns.detail.draft'), help: t('campaigns.detail.draftHelp') },
        awaiting_meta: { title: t('campaigns.detail.notStarted'), help: t('campaigns.waCompose.awaitingHelp') },
        preparing: { title: t('campaigns.detail.preparing'), help: t('campaigns.detail.preparingHelp') },
    }[campaign.status as string] ?? {
        title: t('campaigns.detail.notStarted'),
        help: campaign.send_at ? t('campaigns.detail.scheduledHelp', { when: whenLabel(t, campaign.send_at, locale, workspace.timezone) }) : t('campaigns.detail.approvedHelp'),
    };
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={text.title} description={text.help} />
            {people !== null ? (
                <FigureStrip bleed label={t('campaigns.detail.expected')}>
                    <FigureItem label={t('campaigns.detail.willReach')} value={formatNumber(people, locale)} help={t('campaigns.detail.willReachHelp')} />
                    <FigureItem label={t('campaigns.detail.costEstimate')} value={cost !== null ? formatMoney(cost, 'USD', locale) : '—'} />
                </FigureStrip>
            ) : null}
        </Card>
    );
}
