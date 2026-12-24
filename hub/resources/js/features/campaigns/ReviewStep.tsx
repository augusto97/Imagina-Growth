import { ShieldCheck } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { FxNote } from '@/components/ui/fx-note';
import { EmptyState, FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { AskApprovalButton } from '@/features/approvals/AskApprovalButton';
import { reviewBar } from '@/features/approvals/status';
import { errorMessage } from '@/features/contacts/errors';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useCampaignActions, useSendWindow } from './api';
import { CouponIssues } from './CampaignCoupon';
import { couponSummary } from './coupon';
import { useNeedActions } from './coupon-need/api';
import { NeedCard } from './coupon-need/NeedCard';
import { CHANNEL_ICON } from './labels';
import { messageKeyFrom, messageOf, messageSummaryName, variantsOf } from './message';
import { usePace } from './pace/api';
import { paceSummary } from './pace/pace';
import { Outcome } from './pace/PaceField';
import { MetaLimitNotice } from './SendLimits';
import { approvedToast, describeWindow } from './sendWindow';
import { MessageIssues, TemplateIssues } from './TemplateIssues';
import { waitsOnlyForMeta } from './waContent';
import { messageTemplateId, missingForReview, willReceive, type WizardStep } from './wizard';
import { DisclosureRow, StepActions } from './WizardParts';
import type { CampaignDetail, CampaignOptions, ComplianceCheck, CostEstimate, MessageKey, PolicyBucket } from './types';

/* «Revisar y aprobar»: a cuántas personas les llega y por qué no a las demás, lo elegido con «Cambiar», el costo y aprobar. */

type OnEdit = (s: WizardStep, v?: MessageKey) => void;

export function ReviewStep({ campaign, options, canManage, onEdit }: { campaign: CampaignDetail; options: CampaignOptions; canManage: boolean; onEdit: OnEdit }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const compliance = campaign.compliance_check;
    const cost = campaign.cost_estimate;
    const ran = compliance !== null && cost !== null;
    const window_ = useSendWindow(workspace.id, campaign.send_mode, campaign.send_mode === 'now' ? null : campaign.send_at);
    const sentence = window_.data ? describeWindow(t, window_.data, workspace.locale, campaign.send_mode) : null;
    // El cupón, solo para quien lo necesita (0.94.0): el otro mensaje también se ve aquí antes de aprobar.
    const need = useNeedActions(workspace.id, campaign.id);
    const split = compliance?.coupon_split ?? null;
    const plainId = messageOf(campaign, 'plain')?.id ?? null;
    const [shown, setShown] = useState<'coupon' | 'plain'>('coupon');
    const previewId = shown === 'plain' && plainId !== null ? plainId : messageTemplateId(campaign);
    // Por tandas (0.93.0): cuándo termina, la misma cuenta de «¿Cuándo?» con las personas que contó la revisión.
    const pace = campaign.pace ?? null;
    const paceView = usePace(workspace.id, campaign.id, { enabled: pace !== null && ran });
    const forecast = paceView.data?.status?.forecast ?? null;

    useEffect(() => {
        if (!ran && canManage && !actions.review.isPending && !actions.review.isError) actions.review.mutate();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- revisa una vez al entrar si no hay revisión
    }, [ran, canManage]);

    if (!canManage && !ran) {
        return <EmptyState icon={ShieldCheck} title={t('campaigns.review.notReviewed')} />;
    }

    const ready = ran && !actions.review.isPending;
    const templateIssues = compliance?.template_issues ?? [];
    const couponIssues = compliance?.coupon_issues ?? [];
    const messageIssues = compliance?.message_issues ?? [];
    /** M5: lo único que falta es la aprobación de Meta: la campaña puede quedar esperando. */
    const onlyMeta = compliance !== null && couponIssues.length === 0 && messageIssues.length === 0 && waitsOnlyForMeta(campaign.channel, templateIssues);
    /** Y esa plantilla es la que va sin cupón: los que lo llevan pueden salir ya. */
    const plainOnly = onlyMeta && split !== null && split.coupon > 0 && templateIssues.every((issue) => issue.variant === 'plain');
    const nobody = compliance !== null && willReceive(compliance) === 0;
    const blocked = compliance === null || !compliance.channel_available || nobody || (!onlyMeta && templateIssues.length + couponIssues.length + messageIssues.length > 0);
    /** «Aprobar y enviar» solo si de verdad sale ya: de noche o un domingo queda programada para la próxima hora permitida. */
    const later = campaign.send_mode !== 'now' || sentence?.moved === true;
    const done = (c: CampaignDetail) => {
        toast.success(c.status === 'awaiting_meta' ? t('campaigns.waCompose.waitingToast') : approvedToast(t, campaign.send_mode, sentence));
        void navigate(`/w/${workspace.id}/campanas/${campaign.id}`);
    };
    const failed = actions.schedule.error ?? actions.waitForMeta.error ?? (ran ? actions.review.error : null);
    /** Si necesita la aprobación de alguien (0.94.0), se pide aquí en vez de programarla. */
    const approval = reviewBar(campaign);

    return (
        <>
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px] igr:lg:items-start igr:lg:gap-6">
                <div className="igr:min-w-0 igr:space-y-4">
                    {!ran && actions.review.isError ? (
                        <ReviewBlocked campaign={campaign} error={actions.review.error} retrying={actions.review.isPending} onRetry={() => actions.review.mutate()} onEdit={onEdit} />
                    ) : null}
                    {ready ? (
                        <>
                            {!compliance.channel_available ? (
                                <Callout
                                    tone="danger"
                                    title={t('campaigns.review.noChannel')}
                                    action={
                                        <Button asChild size="sm" variant="outline">
                                            <Link to={`/w/${workspace.id}/conexiones`}>{t('campaigns.wizard.goChannels')}</Link>
                                        </Button>
                                    }
                                >
                                    {t('campaigns.review.noChannelHelp')}
                                </Callout>
                            ) : nobody ? (
                                <Callout
                                    tone="warning"
                                    title={t('campaigns.review.nobody')}
                                    action={
                                        canManage ? (
                                            <Button type="button" size="sm" variant="outline" onClick={() => onEdit('audience')}>
                                                {t('campaigns.review.nobodyAction')}
                                            </Button>
                                        ) : undefined
                                    }
                                >
                                    {t('campaigns.review.nobodyHelp')}
                                </Callout>
                            ) : null}
                            {plainOnly ? (
                                <Callout tone="info" title={t('couponNeed.meta.title')}>
                                    {t('couponNeed.meta.help', { coupon: formatNumber(split.coupon, workspace.locale), plain: formatNumber(split.plain, workspace.locale) })}
                                </Callout>
                            ) : onlyMeta ? (
                                <Callout tone="info" title={t('campaigns.waCompose.waitTitle')}>
                                    {t('campaigns.waCompose.waitHelp')}
                                </Callout>
                            ) : (
                                <TemplateIssues
                                    issues={templateIssues}
                                    workspaceId={workspace.id}
                                    onFix={canManage ? (v) => onEdit('message', messageKeyFrom(v, campaign)) : undefined}
                                    onChangeNumber={canManage ? () => onEdit('content') : undefined}
                                />
                            )}
                            <MessageIssues issues={messageIssues} onFix={canManage ? (v) => onEdit('message', messageKeyFrom(v, campaign)) : undefined} />
                            <CouponIssues issues={couponIssues} workspaceId={workspace.id} onFix={canManage ? (v) => onEdit('message', messageKeyFrom(v, campaign)) : undefined} />
                            <Reach compliance={compliance} cost={cost} />
                            {split && !nobody ? <NeedCard campaign={campaign} split={split} canManage={canManage} actions={need} onSeeMessage={() => onEdit('message', 'plain')} /> : null}
                            {pace && !nobody ? (
                                <Outcome
                                    pace={pace}
                                    forecast={forecast}
                                    counting={paceView.isFetching}
                                    waiting={!blockedByError(paceView)}
                                    locale={workspace.locale}
                                    timezone={workspace.timezone}
                                    onSize={canManage ? (size) => actions.update.mutate({ pace: { ...pace, size } }) : undefined}
                                />
                            ) : null}
                            {compliance.meta_limit && !pace ? (
                                <MetaLimitNotice
                                    limit={compliance.meta_limit}
                                    locale={workspace.locale}
                                    saving={actions.update.isPending}
                                    onChange={canManage ? (cap) => actions.update.mutate({ daily_cap: cap }) : undefined}
                                />
                            ) : null}
                            {compliance.warmup && !pace ? (
                                <Callout tone="info" title={t('campaigns.review.warmupTitle', { count: compliance.warmup.days })}>
                                    {t('campaigns.review.warmupHelp', {
                                        first: formatNumber(compliance.warmup.first_day, workspace.locale),
                                        date: formatDate(compliance.warmup.finish_on, workspace.locale),
                                    })}
                                </Callout>
                            ) : null}
                        </>
                    ) : actions.review.isError ? null : (
                        <div aria-busy="true">
                            <p className="igr:mb-2 igr:text-support igr:text-muted-foreground">{t('campaigns.review.running')}</p>
                            <Skeleton className="igr:h-60 igr:rounded-xl" />
                        </div>
                    )}
                    <Card className="igr:overflow-hidden">
                        <CardHeading title={t('campaigns.review.summary')} />
                        <dl className={CARD_ROWS}>
                            <SummaryRow label={t('campaigns.wizard.step.audience')} onEdit={canManage ? () => onEdit('audience') : undefined}>
                                {campaign.audience.all_contacts ? t('campaigns.audience.all') : campaign.audience.segments_include.map((id) => options.segments.find((s) => s.id === id)?.name ?? id).join(', ') || '—'}
                            </SummaryRow>
                            <MessageRow campaign={campaign} onEdit={canManage ? () => onEdit('message') : undefined} />
                            {campaign.channel === 'whatsapp' && (campaign.channel_account_id || (options.whatsapp_numbers ?? []).length > 1) ? (
                                <SummaryRow label={t('campaigns.number.label')} onEdit={canManage ? () => onEdit('content') : undefined}>
                                    {!campaign.channel_account_id
                                        ? t('campaigns.number.auto')
                                        : (options.whatsapp_numbers?.find((n) => n.id === campaign.channel_account_id)?.name ?? t('campaigns.number.gone'))}
                                </SummaryRow>
                            ) : null}
                            {campaign.coupon ? (
                                <SummaryRow label={t('campaigns.coupon.reviewLabel')} onEdit={canManage ? () => onEdit('message') : undefined}>
                                    {couponSummary(t, campaign.coupon, options.workspace.currency, workspace.locale)}
                                    {campaign.coupon_need ? <Hint>{split ? t('couponNeed.on.onlyCount', { count: split.coupon, n: formatNumber(split.coupon, workspace.locale) }) : t('couponNeed.on.only')}</Hint> : null}
                                </SummaryRow>
                            ) : null}
                            <SummaryRow label={t('campaigns.wizard.step.schedule')} onEdit={canManage ? () => onEdit('schedule') : undefined}>
                                {pace ? (
                                    <>
                                        {paceSummary(t, pace, workspace.locale)}
                                        {pace.pause_at !== null ? (
                                            <Hint>{t('campaignPace.review.chats', { pause: formatNumber(pace.pause_at, workspace.locale), resume: formatNumber(pace.resume_at ?? 0, workspace.locale) })}</Hint>
                                        ) : null}
                                    </>
                                ) : (
                                    <>
                                        {sentence ? t(sentence.titleKey, sentence.titleVars) : t(`campaigns.schedule.mode.${campaign.send_mode}`)}
                                        {sentence && sentence.because.length > 0 ? <Hint>{t('campaigns.window.because', { reasons: sentence.because.join(' ') })}</Hint> : null}
                                    </>
                                )}
                                {campaign.send_until ? <Hint>{t('campaigns.limits.untilSummary', { at: formatDateTime(campaign.send_until, workspace.locale, workspace.timezone) })}</Hint> : null}
                            </SummaryRow>
                        </dl>
                    </Card>
                    <FieldError message={failed ? errorMessage(failed, t) : undefined} />
                </div>
                <div className="igr:space-y-2 igr:lg:sticky igr:lg:top-4">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <h2 className="igr:text-support igr:font-medium">{t('campaigns.content.previewTitle')}</h2>
                        {plainId !== null ? (
                            <SegmentedControl
                                size="sm"
                                label={t('couponNeed.version.label')}
                                value={shown}
                                onChange={setShown}
                                options={(['coupon', 'plain'] as const).map((value) => ({ value, label: t(`couponNeed.version.${value}`) }))}
                            />
                        ) : null}
                    </div>
                    {previewId ? (
                        <TemplatePreview templateId={previewId} channel={campaign.channel} />
                    ) : (
                        <p className="igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-10 igr:text-center igr:text-support igr:text-muted-foreground">{t('campaigns.content.previewEmpty')}</p>
                    )}
                </div>
            </div>
            {ready ? (
                <StepActions
                    note={
                        <>
                            {t('campaigns.review.checkedAt', { when: formatDateTime(compliance.checked_at, workspace.locale, workspace.timezone) })}
                            {approval.signs && canManage ? ` ${t('approvals.bar.signs')}` : null}
                        </>
                    }
                >
                    {canManage ? (
                        <>
                            <Button type="button" variant="ghost" onClick={() => actions.review.mutate()}>
                                {t('campaigns.review.rerun')}
                            </Button>
                            <AskApprovalButton campaign={campaign} disabled={blocked} />
                            {!approval.schedule ? null : (
                                <>
                                    {onlyMeta ? (
                                        <Button type="button" variant={plainOnly ? 'outline' : 'default'} loading={actions.waitForMeta.isPending} disabled={blocked} onClick={() => actions.waitForMeta.mutate(undefined, { onSuccess: done })}>
                                            {t(plainOnly ? 'couponNeed.meta.wait' : 'campaigns.waCompose.waitButton')}
                                        </Button>
                                    ) : null}
                                    {plainOnly ? (
                                        <Button type="button" loading={actions.schedule.isPending} disabled={blocked} onClick={() => actions.schedule.mutate({ plain_later: true }, { onSuccess: done })}>
                                            {t(later ? 'couponNeed.meta.later' : 'couponNeed.meta.now')}
                                        </Button>
                                    ) : onlyMeta ? null : (
                                        <Button type="button" loading={actions.schedule.isPending} disabled={blocked} onClick={() => actions.schedule.mutate(undefined, { onSuccess: done })}>
                                            {approval.approved ? t(`approvals.bar.${later ? 'schedule' : 'send'}`) : later ? t('campaigns.review.approve') : t('campaigns.review.approveNow')}
                                        </Button>
                                    )}
                                </>
                            )}
                        </>
                    ) : null}
                </StepActions>
            ) : null}
        </>
    );
}

/** A cuántas de las personas elegidas les llega, cuánto cuesta y por qué no a las demás. Las cifras suman a las elegidas (0.84.0). */
function Reach({ compliance: c, cost }: { compliance: ComplianceCheck; cost: CostEstimate }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (v: number) => formatNumber(v, workspace.locale);
    const later = c.deferred.reduce((sum, d) => sum + d.count, 0);
    const local = cost.total_local !== null && cost.currency !== 'USD';
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                className="igr:grid-cols-1"
                title={t('campaigns.review.reachTitle')}
                description={
                    <>
                        {t('campaigns.review.ofChosen', { count: c.audience, n: n(c.audience) })}
                        {c.estimated ? ` ${t('campaigns.review.estimated', { n: n(c.checked) })}` : null}
                    </>
                }
            />
            <FigureStrip bleed label={t('campaigns.review.reachTitle')}>
                <FigureItem label={t('campaigns.review.willSend')} value={n(willReceive(c))} hint={later > 0 ? t('campaigns.review.laterHint', { count: later, n: n(later) }) : undefined} />
                <FigureItem label={t('campaigns.review.excluded')} value={n(c.excluded_total)} />
                {c.holdout > 0 ? <FigureItem label={t('campaigns.review.holdout')} value={n(c.holdout)} help={t('campaigns.review.holdoutHelp')} /> : null}
                <FigureItem
                    label={t('campaigns.review.cost')}
                    value={cost.unpriced ? '—' : local ? formatMoney(cost.total_local ?? 0, cost.currency, workspace.locale) : formatMoney(cost.total_usd, 'USD', workspace.locale)}
                    hint={cost.unpriced ? undefined : local ? `≈ ${formatMoney(cost.total_usd, 'USD', workspace.locale)}` : undefined}
                />
            </FigureStrip>
            <div className={CARD_ROWS}>
                <Reasons title={t('campaigns.review.excludedWhy')} items={c.excluded} />
                <Reasons title={t('campaigns.review.deferredWhy')} items={c.deferred} />
                <CostRow cost={cost} />
            </div>
        </Card>
    );
}

function Reasons({ title, items }: { title: string; items: PolicyBucket[] }) {
    const { workspace } = useWorkspace();
    if (items.length === 0) return null;
    return (
        <div className="igr:px-4 igr:py-3 igr:sm:px-5">
            <h3 className="igr:text-support igr:font-medium">{title}</h3>
            <ul className="igr:mt-1.5 igr:space-y-1 igr:text-support igr:text-muted-foreground">
                {items.map((i) => (
                    <li key={i.reason} className="igr:flex igr:items-baseline igr:justify-between igr:gap-4">
                        <span className="igr:min-w-0">{i.label}</span>
                        <span className="igr:shrink-0 igr:text-foreground igr:tabular-nums">{formatNumber(i.count, workspace.locale)}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Quién lo cobra y, plegado, de dónde sale el costo: por país, la tarifa y la tasa de cambio. */
function CostRow({ cost }: { cost: CostEstimate }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const rates = cost.channel === 'whatsapp' ? t(cost.rates_stale ? 'campaigns.review.ratesStale' : 'campaigns.review.ratesFrom', { date: formatDate(cost.rates_effective_from, locale, 'UTC') }) : null;
    if (cost.unpriced || (cost.by_country.length === 0 && !cost.fx)) {
        return <p className="igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">{cost.note}</p>;
    }
    return (
        <DisclosureRow title={t('campaigns.review.costDetail')} summary={cost.note}>
            {cost.by_country.length > 0 ? (
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('campaigns.review.country')}</TH>
                            <TH className="igr:text-right">{t('campaigns.review.recipients')}</TH>
                            <TH className="igr:text-right">{t('campaigns.review.rate')}</TH>
                            <TH className="igr:text-right">{t('campaigns.review.subtotal')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {cost.by_country.map((r) => (
                            <TR key={r.country}>
                                <TD>{t(`campaigns.countries.${r.country}`, { defaultValue: r.country })}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(r.recipients, locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">
                                    {r.rate_usd !== null ? `US$ ${r.rate_usd.toLocaleString(locale, { minimumFractionDigits: 4, maximumFractionDigits: 4 })}` : '—'}
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatMoney(r.total_usd, 'USD', locale)}</TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            ) : null}
            <div className="igr:space-y-1 igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                {rates ? <p className={cn(cost.rates_stale && 'igr:text-warning')}>{rates}</p> : null}
                {cost.total_local !== null && cost.currency !== 'USD' ? <FxNote meta={cost.fx} locale={locale} className="igr:text-caption igr:text-muted-foreground" /> : null}
            </div>
        </DisclosureRow>
    );
}

/**
 * La revisión no se pudo hacer (0.61.0): qué falta (a quién o el mensaje) con el botón para ir a ese paso, o el error
 * con «Revisar de nuevo». Antes los esqueletos se quedaban cargando para siempre.
 */
function ReviewBlocked({ campaign, error, retrying, onRetry, onEdit }: { campaign: CampaignDetail; error: unknown; retrying: boolean; onRetry: () => void; onEdit: OnEdit }) {
    const { t } = useTranslation();
    const missing = missingForReview(campaign);
    // Con prueba A/B, «Tu mensaje» abre la versión que todavía no tiene el suyo.
    const empty = variantsOf(campaign).find((v) => !v.template_id)?.key;
    return (
        <Callout
            tone="warning"
            title={missing ? t(`campaigns.review.blocked.${missing}`) : t('campaigns.review.blocked.title')}
            action={
                <>
                    {missing ? (
                        <Button size="sm" onClick={() => onEdit(missing, missing === 'message' ? empty : undefined)}>
                            {t(`campaigns.review.blocked.go.${missing}`)}
                        </Button>
                    ) : null}
                    <Button size="sm" variant="outline" loading={retrying} onClick={onRetry}>
                        {t('campaigns.review.blocked.retry')}
                    </Button>
                </>
            }
        >
            {missing ? t(`campaigns.review.blocked.${missing}Help`) : errorMessage(error, t)}
        </Callout>
    );
}

function MessageRow({ campaign, onEdit }: { campaign: CampaignDetail; onEdit?: (() => void) | undefined }) {
    const { t } = useTranslation();
    const Icon = CHANNEL_ICON[campaign.channel];
    return (
        <SummaryRow label={t('campaigns.wizard.step.message')} onEdit={onEdit}>
            <Icon className="igr:mr-1.5 igr:mb-0.5 igr:inline igr:size-3.5 igr:text-muted-foreground" aria-hidden />
            {t(`campaigns.channel.${campaign.channel}`)} · {messageSummaryName(campaign) ?? '—'}
            {campaign.is_ab ? ` · ${t('campaigns.list.ab')}` : ''}
            {campaign.coupon_need ? ` · ${t('couponNeed.on.also')}` : ''}
        </SummaryRow>
    );
}

function SummaryRow({ label, onEdit, children }: { label: string; onEdit?: (() => void) | undefined; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className={cn(CARD_ROW, 'igr:items-start igr:text-support igr:max-sm:flex-wrap igr:max-sm:gap-x-3 igr:max-sm:gap-y-0.5')}>
            <dt className="igr:flex-1 igr:text-muted-foreground igr:sm:w-32 igr:sm:flex-none">{label}</dt>
            <dd className="igr:min-w-0 igr:flex-1 igr:text-foreground igr:max-sm:order-last igr:max-sm:basis-full">{children}</dd>
            {onEdit ? (
                <button
                    type="button"
                    onClick={onEdit}
                    className="igr:-my-1 igr:shrink-0 igr:rounded-sm igr:py-1 igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
                >
                    {t('campaigns.review.change')}
                    <span className="igr:sr-only">: {label}</span>
                </button>
            ) : null}
        </div>
    );
}

function Hint({ children }: { children: ReactNode }) {
    return <span className="igr:block igr:text-caption igr:text-muted-foreground">{children}</span>;
}
