import { Check, Info, Megaphone, ShieldCheck, Users } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { FxNote } from '@/components/ui/fx-note';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { businessKind } from '@/features/flows/business';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type CampaignPatch, useAudienceReach, useCampaign, useCampaignActions, useCampaignOptions, useSendWindow } from './api';
import { CouponIssues } from './CampaignCoupon';
import { ContentStep } from './ContentStep';
import { couponSummary } from './coupon';
import { CHANNEL_ICON, StatusBadge } from './labels';
import { messageSummaryName, variantFromParam, variantsOf, wizardParams } from './message';
import { MessageStep } from './MessageStep';
import { MissingState } from './MissingState';
import { waitsOnlyForMeta } from './waContent';
import { DeadlineField, deadlineProblem, MetaLimitNotice } from './SendLimits';
import { describeWindow, type WindowSentence } from './sendWindow';
import { MessageIssues, TemplateIssues } from './TemplateIssues';
import { isoToWall, wallToIso } from './time';
import { messageTemplateId, missingForReview, STEPS, stepDone, stepFromParam, type WizardStep } from './wizard';
import { StepCard, StepFooter, type StepProps } from './WizardParts';
import type { Audience, AudienceReach, AudienceRule, CampaignChannel, CampaignDetail, CampaignOptions, SendMode, VariantKey } from './types';

/*
 * El asistente de campañas: cinco pasos (0.62.0) — a quién → con qué empiezas (nombre, canal y la galería) → tu mensaje
 * (el editor) → cuándo → revisar. La dirección dice el paso y la versión: `?paso=message&variante=B`.
 */

const SEND_MODES: SendMode[] = ['now', 'scheduled', 'contact_timezone', 'best_time'];
const CHANNELS: CampaignChannel[] = ['whatsapp', 'email', 'sms'];

/** Reglas de la audiencia a partir de los controles del paso «¿A quién?». */
export interface AudienceForm {
    all: boolean;
    include: string[];
    exclude: string[];
    excludeBuyersDays: number | null;
    excludeMessagedDays: number | null;
    onlyConsent: boolean;
    onlyNeverPurchased: boolean;
}

export function audienceToForm(a: Audience | null | undefined): AudienceForm {
    const rule = (list: AudienceRule[] | undefined, type: AudienceRule['type']) => (list ?? []).find((r) => r.type === type);
    return {
        all: a?.all_contacts ?? false,
        include: a?.segments_include ?? [],
        exclude: a?.segments_exclude ?? [],
        excludeBuyersDays: rule(a?.rules_exclude, 'purchased_within_days')?.days ?? null,
        excludeMessagedDays: rule(a?.rules_exclude, 'messaged_within_days')?.days ?? null,
        onlyConsent: rule(a?.rules_include, 'has_consent') !== undefined,
        onlyNeverPurchased: rule(a?.rules_include, 'never_purchased') !== undefined,
    };
}

export function formToAudience(f: AudienceForm, channel: CampaignChannel): Audience {
    const rulesExclude: AudienceRule[] = [];
    if (f.excludeBuyersDays !== null) rulesExclude.push({ type: 'purchased_within_days', days: f.excludeBuyersDays });
    if (f.excludeMessagedDays !== null) rulesExclude.push({ type: 'messaged_within_days', days: f.excludeMessagedDays });
    const rulesInclude: AudienceRule[] = [];
    if (f.onlyConsent) rulesInclude.push({ type: 'has_consent', channel });
    if (f.onlyNeverPurchased) rulesInclude.push({ type: 'never_purchased' });
    return { all_contacts: f.all, segments_include: f.all ? [] : f.include, segments_exclude: f.exclude, rules_include: rulesInclude, rules_exclude: rulesExclude };
}

export function CampaignWizardPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { campaignId = '' } = useParams();
    const campaign = useCampaign(workspace.id, campaignId);
    const options = useCampaignOptions(workspace.id);
    const back = <AutoBreadcrumbs />;

    if (campaign.isError && isApiError(campaign.error, 'not_found')) {
        return (
            <>
                {back}
                <MissingState
                    icon={Megaphone}
                    title={t('campaigns.notFound.title')}
                    description={t('campaigns.notFound.description')}
                    backTo={`/w/${workspace.id}/campanas`}
                    backLabel={t('campaigns.notFound.back')}
                    extra={
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/campanas/nueva`}>{t('campaigns.new')}</Link>
                        </Button>
                    }
                />
            </>
        );
    }
    if (campaign.isError || options.isError) {
        return (
            <>
                {back}
                <ErrorState error={campaign.error ?? options.error} onRetry={() => void (campaign.isError ? campaign.refetch() : options.refetch())} />
            </>
        );
    }
    if (campaign.isPending || options.isPending) {
        return (
            <>
                {back}
                <Skeleton className="igr:mb-4 igr:h-10 igr:w-72" />
                <Skeleton className="igr:mb-5 igr:h-16 igr:rounded-xl" />
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_300px]">
                    <Skeleton className="igr:h-96 igr:rounded-xl" />
                    <Skeleton className="igr:hidden igr:h-72 igr:rounded-xl igr:lg:block" />
                </div>
            </>
        );
    }
    return (
        <>
            {back}
            <Wizard campaign={campaign.data} options={options.data} />
        </>
    );
}

function Wizard({ campaign, options }: { campaign: CampaignDetail; options: CampaignOptions }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const [params, setParams] = useSearchParams();
    const step = stepFromParam(params.get('paso'));
    const variant = variantFromParam(params.get('variante'), variantsOf(campaign));
    const go = (s: WizardStep, v?: VariantKey | null) => setParams(wizardParams(s, v), { replace: true });
    const actions = useCampaignActions(workspace.id, campaign.id);

    if (!campaign.editable) {
        return (
            <EmptyState
                icon={Info}
                title={t('campaigns.wizard.notEditable')}
                description={t('campaigns.wizard.notEditableHelp')}
                action={
                    <Button asChild>
                        <Link to={`/w/${workspace.id}/campanas/${campaign.id}`}>{t('campaigns.wizard.seeReport')}</Link>
                    </Button>
                }
            />
        );
    }

    const save = (patch: CampaignPatch, next?: WizardStep) =>
        actions.update.mutate(patch, {
            onSuccess: () => {
                if (next) go(next);
            },
        });

    return (
        <>
            <PageHeader title={campaign.name} description={t('campaigns.wizard.subtitle')} meta={<StatusBadge status={campaign.status} />} breadcrumb={false} />
            <WizardSteps campaign={campaign} step={step} onGo={go} />
            <MetaWaitNotice campaign={campaign} canManage={canManage} saving={actions.update.isPending} onStopWaiting={() => actions.update.mutate({})} onFix={() => go('message')} />
            <FieldError message={actions.update.isError ? errorMessage(actions.update.error, t) : undefined} />
            {step === 'audience' && <AudienceStep campaign={campaign} options={options} saving={actions.update.isPending} canManage={canManage} onSave={(p) => save(p, 'content')} />}
            {step === 'content' && (
                <ContentStep key={variant} campaign={campaign} options={options} canManage={canManage} variant={variant} onBack={() => go('audience')} onNext={(v) => go('message', v)} />
            )}
            {step === 'message' && <MessageStep key={campaign.channel} campaign={campaign} options={options} canManage={canManage} variant={variant} onGo={go} />}
            {step === 'schedule' && <ScheduleStep campaign={campaign} options={options} saving={actions.update.isPending} canManage={canManage} onSave={(p) => save(p, 'review')} onBack={() => go('message')} onEdit={go} />}
            {step === 'review' && <ReviewStep campaign={campaign} options={options} canManage={canManage} onEdit={go} />}
        </>
    );
}

/**
 * La barra de pasos (0.61.0): cada paso con su número (o la marca si ya está listo), su nombre y, debajo, lo que se
 * eligió («Clientes VIP», «Oferta de diciembre», «Al aprobar») o lo que falta, unidos por una línea de progreso.
 */
function WizardSteps({ campaign, step, onGo }: { campaign: CampaignDetail; step: WizardStep; onGo: (s: WizardStep) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useCampaignOptions(workspace.id);
    const segments = new Map((options.data?.segments ?? []).map((s) => [s.id, s.name]));
    const messageName = messageSummaryName(campaign);
    const summary: Record<WizardStep, string> = {
        audience: campaign.audience.all_contacts
            ? t('campaigns.audience.all')
            : campaign.audience.segments_include.length > 0
              ? campaign.audience.segments_include.map((id) => segments.get(id) ?? '…').join(', ')
              : t('campaigns.wizard.missing'),
        content: stepDone(campaign, 'content') ? t(`campaigns.channel.${campaign.channel}`) : t('campaigns.wizard.missing'),
        message: messageName !== null && stepDone(campaign, 'message') ? `${messageName}${campaign.is_ab ? ` · ${t('campaigns.list.ab')}` : ''}` : t('campaigns.wizard.missing'),
        schedule: campaign.send_mode === 'scheduled' && campaign.send_at ? formatDateTime(campaign.send_at, workspace.locale, workspace.timezone) : t(`campaigns.schedule.mode.${campaign.send_mode}`),
        review: stepDone(campaign, 'review') ? t('campaigns.wizard.readyToApprove') : t('campaigns.wizard.reviewPending'),
    };
    return (
        <nav aria-label={t('campaigns.wizard.steps')} className="igr:mb-5">
            <ol className="igr:grid igr:grid-cols-5 igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card">
                {STEPS.map((s, i) => {
                    const done = stepDone(campaign, s);
                    const current = s === step;
                    return (
                        <li key={s} className={cn('igr:relative igr:min-w-0', i > 0 && 'igr:border-l')}>
                            <button
                                type="button"
                                onClick={() => onGo(s)}
                                aria-current={current ? 'step' : undefined}
                                className={cn(
                                    'igr:flex igr:h-full igr:w-full igr:min-w-0 igr:flex-col igr:items-center igr:gap-1 igr:px-1.5 igr:py-2.5 igr:text-center igr:transition-colors igr:sm:flex-row igr:sm:items-start igr:sm:gap-2.5 igr:sm:px-3 igr:sm:py-3 igr:sm:text-left igr:focus-visible:relative igr:focus-visible:z-10 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:sm:px-4',
                                    current ? 'igr:bg-brand-soft/50' : 'igr:hover:bg-accent/60',
                                )}
                            >
                                <span
                                    aria-hidden
                                    className={cn(
                                        'igr:mt-0.5 igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:border igr:text-caption igr:font-semibold igr:tabular-nums',
                                        done && !current ? 'igr:border-success igr:bg-success igr:text-white' : current ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:text-muted-foreground',
                                    )}
                                >
                                    {done && !current ? <Check className="igr:size-3.5" /> : i + 1}
                                </span>
                                {/* En el celular, el número arriba y el nombre corto debajo, para que se lea entero. */}
                                <span className="igr:w-full igr:min-w-0 igr:sm:w-auto igr:sm:flex-1">
                                    <span className={cn('igr:block igr:truncate igr:text-caption igr:font-semibold igr:sm:text-support', current ? 'igr:text-foreground' : 'igr:text-muted-foreground')}>
                                        <span className="igr:sm:hidden">{t(`campaigns.wizard.stepShort.${s}`)}</span>
                                        <span className="igr:hidden igr:sm:inline">{t(`campaigns.wizard.step.${s}`)}</span>
                                    </span>
                                    <span className={cn('igr:hidden igr:truncate igr:text-caption igr:md:block', done ? 'igr:text-muted-foreground' : 'igr:text-muted-foreground/80 igr:italic')}>{summary[s]}</span>
                                </span>
                            </button>
                            {current ? <span className="igr:absolute igr:inset-x-0 igr:bottom-0 igr:h-0.5 igr:bg-primary" aria-hidden /> : null}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}

/**
 * M5: la campaña espera a que Meta apruebe su WhatsApp (se programa sola) o volvió a borrador
 * porque Meta lo rechazó, con el motivo y qué cambiar.
 */
function MetaWaitNotice({ campaign, canManage, saving, onStopWaiting, onFix }: { campaign: CampaignDetail; canManage: boolean; saving: boolean; onStopWaiting: () => void; onFix: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const wait = campaign.meta_wait;
    if (campaign.status === 'awaiting_meta') {
        return (
            <Callout
                tone="info"
                className="igr:mb-4"
                title={t('campaigns.waCompose.awaitingTitle')}
                action={
                    canManage ? (
                        <Button type="button" size="sm" variant="outline" loading={saving} onClick={onStopWaiting}>
                            {t('campaigns.waCompose.stopWaiting')}
                        </Button>
                    ) : undefined
                }
            >
                {wait?.since ? t('campaigns.waCompose.awaitingSince', { when: formatDateTime(wait.since, workspace.locale, workspace.timezone) }) : t('campaigns.waCompose.awaitingHelp')}
            </Callout>
        );
    }
    if (!wait?.rejected_at) return null;
    return (
        <Callout
            tone="danger"
            className="igr:mb-4"
            title={t('campaigns.waCompose.rejectedTitle', { name: wait.template ?? '' })}
            action={
                canManage ? (
                    <Button type="button" size="sm" variant="outline" onClick={onFix}>
                        {t('campaigns.waCompose.fix')}
                    </Button>
                ) : undefined
            }
        >
            {wait.message}
            {wait.advice ? <span className="igr:mt-1 igr:block">{wait.advice}</span> : null}
        </Callout>
    );
}

function SegmentChecklist({ options, selected, onToggle, disabled, idPrefix }: { options: CampaignOptions; selected: string[]; onToggle: (id: string) => void; disabled?: boolean; idPrefix: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [q, setQ] = useState('');
    const list = options.segments.filter((s) => q === '' || s.name.toLocaleLowerCase('es').includes(q.toLocaleLowerCase('es')));
    return (
        <div>
            <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('campaigns.audience.searchSegments')} aria-label={t('campaigns.audience.searchSegments')} className="igr:mb-2" />
            <ul className="igr:max-h-60 igr:divide-y igr:overflow-y-auto igr:rounded-lg igr:border">
                {list.length === 0 ? <li className="igr:p-3 igr:text-caption igr:text-muted-foreground">{t('campaigns.audience.noSegments')}</li> : null}
                {list.map((s) => (
                    <li key={s.id}>
                        <label htmlFor={`${idPrefix}-${s.id}`} className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:px-3 igr:py-2 igr:text-support igr:hover:bg-muted/40">
                            <input id={`${idPrefix}-${s.id}`} type="checkbox" checked={selected.includes(s.id)} onChange={() => onToggle(s.id)} disabled={disabled} />
                            <span className="igr:min-w-0 igr:flex-1 igr:truncate">{s.name}</span>
                            {s.is_system ? <Badge variant="outline">{t('campaigns.audience.system')}</Badge> : null}
                            <span className="igr:text-caption igr:tabular-nums igr:text-muted-foreground">{formatNumber(s.member_count, workspace.locale)}</span>
                        </label>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** A quién llega por canal: los que aceptaron cada uno y el costo aproximado de WhatsApp. */
export function ReachPanel({ reach, loading, defined, selected }: { reach: AudienceReach | undefined; loading: boolean; defined: boolean; selected?: CampaignChannel }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const total = reach?.count ?? 0;
    return (
        <Card className="igr:p-4" aria-live="polite">
            <div className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium igr:text-muted-foreground">
                <Users className="igr:size-4" aria-hidden />
                {t('campaigns.audience.count')}
            </div>
            <p className="igr:mt-1 igr:text-figure igr:font-semibold igr:tabular-nums">{!defined ? '—' : loading && !reach ? '…' : formatNumber(total, workspace.locale)}</p>
            <p className="igr:mt-3 igr:text-caption igr:font-medium igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('campaigns.audience.reachTitle')}</p>
            <ul className="igr:mt-2 igr:space-y-2.5">
                {CHANNELS.map((c) => {
                    const Icon = CHANNEL_ICON[c];
                    const row = reach?.by_channel?.[c];
                    const ratio = total > 0 && row ? row.consented / total : 0;
                    return (
                        <li key={c} className={cn('igr:rounded-md igr:px-1.5 igr:py-1', selected === c && 'igr:bg-brand-soft/50')}>
                            <div className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <Icon className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:flex-1">{t(`campaigns.channel.${c}`)}</span>
                                <span className="igr:tabular-nums">{defined && row ? formatNumber(row.consented, workspace.locale) : '—'}</span>
                            </div>
                            <div className="igr:mt-1 igr:h-1.5 igr:rounded-full igr:bg-muted">
                                <div className="igr:h-1.5 igr:rounded-full igr:bg-primary/70" style={{ width: `${Math.round(ratio * 100)}%` }} />
                            </div>
                            {row && !row.connected ? <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('campaigns.audience.notConnected')}</p> : null}
                        </li>
                    );
                })}
            </ul>
            <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('campaigns.audience.reachHelp')}</p>
            {reach?.whatsapp_cost ? (
                <p className="igr:mt-2 igr:rounded-md igr:bg-muted/50 igr:p-2 igr:text-caption igr:text-muted-foreground">
                    {t('campaigns.audience.waCost', {
                        amount:
                            reach.whatsapp_cost.local !== null && reach.whatsapp_cost.currency !== 'USD'
                                ? formatMoney(reach.whatsapp_cost.local, reach.whatsapp_cost.currency, workspace.locale)
                                : formatMoney(reach.whatsapp_cost.usd, 'USD', workspace.locale),
                    })}
                    {reach.whatsapp_cost.local !== null && reach.whatsapp_cost.currency !== 'USD' ? (
                        <FxNote meta={reach.whatsapp_cost.fx} locale={workspace.locale} as="span" className="igr:mt-1 igr:block" />
                    ) : null}
                </p>
            ) : null}
        </Card>
    );
}

function AudienceStep({ campaign, options, saving, canManage, onSave }: StepProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const store = businessKind(workspace) !== 'services';
    const [form, setForm] = useState<AudienceForm>(() => audienceToForm(campaign.audience));
    const audience = useMemo(() => formToAudience(form, campaign.channel), [form, campaign.channel]);
    const counter = useCampaignActions(workspace.id, campaign.id).count;
    const serialized = JSON.stringify(audience);
    const defined = form.all || form.include.length > 0;

    useEffect(() => {
        if (!defined) return;
        const id = window.setTimeout(() => counter.mutate(JSON.parse(serialized) as Audience), 400);
        return () => window.clearTimeout(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- solo cuando cambia la audiencia
    }, [serialized, defined]);

    const toggle = (key: 'include' | 'exclude') => (id: string) => setForm((f) => ({ ...f, [key]: f[key].includes(id) ? f[key].filter((x) => x !== id) : [...f[key], id] }));
    const daysInput = (value: number | null, set: (v: number | null) => void, label: string, id: string) => (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support">
            <input id={id} type="checkbox" checked={value !== null} onChange={(e) => set(e.target.checked ? 7 : null)} disabled={!canManage} />
            <label htmlFor={id}>{label}</label>
            {/* El número siempre a la vista (apagado sin marcar): la frase no queda cortada en «en los últimos». */}
            <Input
                type="number"
                min={1}
                max={730}
                value={value ?? 7}
                onChange={(e) => set(Math.max(1, Number(e.target.value) || 1))}
                className="igr:h-8 igr:w-16"
                aria-label={t('campaigns.audience.days')}
                disabled={!canManage || value === null}
            />
            <span className="igr:text-muted-foreground">{t('campaigns.audience.days')}</span>
        </div>
    );

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onSave({ audience });
            }}
        >
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_300px] igr:lg:items-start">
                <StepCard title={t('campaigns.audience.title')} description={t('campaigns.audience.help')} footer={<StepFooter saving={saving} canManage={canManage} disabled={!defined} />}>
                    <label className="igr:flex igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-support igr:font-medium">
                        <input type="checkbox" checked={form.all} onChange={(e) => setForm((f) => ({ ...f, all: e.target.checked }))} disabled={!canManage} />
                        {t('campaigns.audience.all')}
                    </label>
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                        {!form.all ? (
                            <div>
                                <h3 className="igr:mb-1.5 igr:text-support igr:font-medium">{t('campaigns.audience.include')}</h3>
                                <SegmentChecklist options={options} selected={form.include} onToggle={toggle('include')} disabled={!canManage} idPrefix="inc" />
                            </div>
                        ) : null}
                        <div>
                            <h3 className="igr:mb-1.5 igr:text-support igr:font-medium">{t('campaigns.audience.exclude')}</h3>
                            <SegmentChecklist options={options} selected={form.exclude} onToggle={toggle('exclude')} disabled={!canManage} idPrefix="exc" />
                        </div>
                    </div>
                    <fieldset className="igr:space-y-2.5">
                        <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('campaigns.audience.rules')}</legend>
                        {store ? daysInput(form.excludeBuyersDays, (v) => setForm((f) => ({ ...f, excludeBuyersDays: v })), t('campaigns.audience.excludeBuyers'), 'r-buyers') : null}
                        {daysInput(form.excludeMessagedDays, (v) => setForm((f) => ({ ...f, excludeMessagedDays: v })), t('campaigns.audience.excludeMessaged'), 'r-messaged')}
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <input type="checkbox" checked={form.onlyConsent} onChange={(e) => setForm((f) => ({ ...f, onlyConsent: e.target.checked }))} disabled={!canManage} />
                            {t('campaigns.audience.onlyConsent', { channel: t(`campaigns.channel.${campaign.channel}`) })}
                        </label>
                        {store ? (
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <input type="checkbox" checked={form.onlyNeverPurchased} onChange={(e) => setForm((f) => ({ ...f, onlyNeverPurchased: e.target.checked }))} disabled={!canManage} />
                                {t('campaigns.audience.onlyNeverPurchased')}
                            </label>
                        ) : null}
                    </fieldset>
                </StepCard>
                <div className="igr:lg:sticky igr:lg:top-4">
                    <ReachPanel reach={counter.data} loading={counter.isPending} defined={defined} selected={campaign.channel} />
                </div>
            </div>
        </form>
    );
}

/** La explicación de la ventana legal en palabras, a partir de `describeWindow`. */
export function WindowExplanation({ sentence }: { sentence: WindowSentence }) {
    const { t } = useTranslation();
    return (
        <Callout tone={sentence.moved ? 'warning' : 'success'} icon={ShieldCheck} title={t(sentence.titleKey, sentence.titleVars)}>
            {sentence.because.length > 0 ? <p>{t('campaigns.window.because', { reasons: sentence.because.join(' ') })}</p> : null}
            {sentence.perContact ? <p className="igr:mt-1">{t('campaigns.window.perContact')}</p> : null}
        </Callout>
    );
}

function ScheduleStep({ campaign, options, saving, canManage, onSave, onBack, onEdit }: StepProps & { onEdit: (s: WizardStep) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [mode, setMode] = useState<SendMode>(campaign.send_mode);
    const [wall, setWall] = useState(isoToWall(campaign.send_at, workspace.timezone));
    const sendAt = mode === 'now' ? null : wallToIso(wall, workspace.timezone);
    const [limited, setLimited] = useState(Boolean(campaign.send_until));
    const [untilWall, setUntilWall] = useState(isoToWall(campaign.send_until, workspace.timezone));
    const sendUntil = limited ? wallToIso(untilWall, workspace.timezone) : null;
    const badUntil = limited && deadlineProblem(sendUntil, sendAt, untilWall !== '') !== null;
    const invalidAt = mode !== 'now' && sendAt === null;
    const invalid = invalidAt || badUntil;
    const [debounced, setDebounced] = useState<string | null>(sendAt);
    useEffect(() => {
        const id = window.setTimeout(() => setDebounced(sendAt), 300);
        return () => window.clearTimeout(id);
    }, [sendAt]);
    const window_ = useSendWindow(workspace.id, mode, mode === 'now' ? null : debounced, !invalidAt);
    const sentence = window_.data ? describeWindow(t, window_.data, workspace.locale, mode) : null;

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onSave({ send_mode: mode, send_at: sendAt, send_until: sendUntil });
            }}
        >
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px] igr:lg:items-start">
                <StepCard title={t('campaigns.schedule.title')} description={t('campaigns.schedule.help')} footer={<StepFooter saving={saving} canManage={canManage} disabled={invalid} onBack={onBack} />}>
                    <div role="radiogroup" aria-label={t('campaigns.schedule.title')} className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                        {SEND_MODES.map((m) => (
                            <label key={m} className={cn('igr:flex igr:cursor-pointer igr:gap-3 igr:rounded-lg igr:border igr:p-3 igr:transition-colors', mode === m ? 'igr:border-primary/60 igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50')}>
                                <input type="radio" name="mode" className="igr:mt-0.5" checked={mode === m} onChange={() => setMode(m)} disabled={!canManage} />
                                <span>
                                    <span className="igr:block igr:text-support igr:font-medium">{t(`campaigns.schedule.mode.${m}`)}</span>
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`campaigns.schedule.modeHelp.${m}`)}</span>
                                </span>
                            </label>
                        ))}
                    </div>
                    {mode !== 'now' ? (
                        <div className="igr:max-w-xs">
                            <Label htmlFor="send-at">{mode === 'best_time' ? t('campaigns.schedule.day') : t('campaigns.schedule.at')}</Label>
                            <Input id="send-at" type="datetime-local" className="igr:mt-1" value={wall} onChange={(e) => setWall(e.target.value)} disabled={!canManage} aria-invalid={invalidAt} />
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('campaigns.schedule.timezone', { tz: workspace.timezone })}</p>
                        </div>
                    ) : null}
                    <div className="igr:min-h-16">{sentence ? <WindowExplanation sentence={sentence} /> : !invalidAt ? <Skeleton className="igr:h-16 igr:rounded-xl" /> : null}</div>
                    <DeadlineField
                        enabled={limited}
                        onToggle={setLimited}
                        wall={untilWall}
                        onChange={setUntilWall}
                        problem={limited ? deadlineProblem(sendUntil, sendAt, untilWall !== '') : null}
                        disabled={!canManage}
                    />
                    <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <Info className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('campaigns.schedule.legal')}
                    </p>
                </StepCard>
                <ScheduleAside campaign={campaign} options={options} when={sentence ? t(sentence.titleKey, sentence.titleVars) : t(`campaigns.schedule.mode.${mode}`)} onEdit={onEdit} />
            </div>
        </form>
    );
}

/**
 * La columna del paso «¿Cuándo?» (0.61.0): lo elegido en los pasos anteriores, cuándo saldría (cambia con lo que se
 * elige al lado) y cómo le llega el mensaje, para decidir la hora viendo la campaña entera.
 */
function ScheduleAside({ campaign, options, when, onEdit }: { campaign: CampaignDetail; options: CampaignOptions; when: string; onEdit: (s: WizardStep) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const reach = useAudienceReach(workspace.id, campaign.id);
    const consented = reach.data?.by_channel?.[campaign.channel]?.consented;
    const previewId = messageTemplateId(campaign);
    const segmentNames = campaign.audience.all_contacts ? [t('campaigns.audience.all')] : campaign.audience.segments_include.map((id) => options.segments.find((s) => s.id === id)?.name ?? id);
    const Icon = CHANNEL_ICON[campaign.channel];

    return (
        <aside className="igr:space-y-4 igr:lg:sticky igr:lg:top-4" aria-label={t('campaigns.review.summary')}>
            <Card className="igr:p-4">
                <p className="igr:text-support igr:font-semibold">{t('campaigns.review.summary')}</p>
                <dl className="igr:mt-3 igr:divide-y igr:text-support">
                    <AsideRow label={t('campaigns.wizard.step.audience')} onEdit={() => onEdit('audience')}>
                        {segmentNames.join(', ') || '—'}
                        {consented !== undefined ? (
                            <span className="igr:block igr:text-caption igr:tabular-nums igr:text-muted-foreground">{t('campaigns.content.reach', { count: consented, n: formatNumber(consented, workspace.locale) })}</span>
                        ) : null}
                    </AsideRow>
                    <AsideRow label={t('campaigns.wizard.step.message')} onEdit={() => onEdit('message')}>
                        <span className="igr:inline-flex igr:items-start igr:gap-1.5">
                            <Icon className="igr:mt-[0.2em] igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span>
                                {t(`campaigns.channel.${campaign.channel}`)} · {messageSummaryName(campaign) ?? '—'}
                                {campaign.is_ab ? ` · ${t('campaigns.list.ab')}` : ''}
                            </span>
                        </span>
                    </AsideRow>
                    <AsideRow label={t('campaigns.wizard.step.schedule')}>
                        <span aria-live="polite">{when}</span>
                    </AsideRow>
                </dl>
            </Card>
            <div className="igr:space-y-2">
                <p className="igr:text-support igr:font-medium">{t('campaigns.content.previewTitle')}</p>
                {previewId ? (
                    <TemplatePreview templateId={previewId} channel={campaign.channel} />
                ) : (
                    <div className="igr:grid igr:min-h-48 igr:place-items-center igr:rounded-xl igr:border igr:border-dashed igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('campaigns.content.previewEmpty')}</div>
                )}
            </div>
        </aside>
    );
}

function AsideRow({ label, onEdit, children }: { label: string; onEdit?: () => void; children: React.ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:py-2.5 igr:first:pt-0 igr:last:pb-0">
            <dt className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:font-medium igr:text-muted-foreground">
                {label}
                {onEdit ? (
                    <button type="button" onClick={onEdit} className="igr:rounded-sm igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                        {t('campaigns.review.change')}
                    </button>
                ) : null}
            </dt>
            <dd className="igr:mt-0.5 igr:min-w-0 igr:text-foreground">{children}</dd>
        </div>
    );
}

function ReviewStep({ campaign, options, canManage, onEdit }: { campaign: CampaignDetail; options: CampaignOptions; canManage: boolean; onEdit: (s: WizardStep, v?: VariantKey) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const compliance = campaign.compliance_check;
    const cost = campaign.cost_estimate;
    const ran = compliance !== null && cost !== null;
    /** M5: lo único que falta es la aprobación de Meta: la campaña puede quedar esperando. */
    const couponIssues = compliance?.coupon_issues ?? [];
    const messageIssues = compliance?.message_issues ?? [];
    const onlyMeta = compliance !== null && couponIssues.length === 0 && messageIssues.length === 0 && waitsOnlyForMeta(campaign.channel, compliance.template_issues ?? []);
    const window_ = useSendWindow(workspace.id, campaign.send_mode, campaign.send_mode === 'now' ? null : campaign.send_at);
    const sentence = window_.data ? describeWindow(t, window_.data, workspace.locale, campaign.send_mode) : null;
    const segmentNames = campaign.audience.all_contacts ? [t('campaigns.audience.all')] : campaign.audience.segments_include.map((id) => options.segments.find((s) => s.id === id)?.name ?? id);
    const previewId = messageTemplateId(campaign);

    useEffect(() => {
        if (!ran && canManage && !actions.review.isPending && !actions.review.isError) actions.review.mutate();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- revisa una vez al entrar si no hay revisión
    }, [ran, canManage]);

    if (!canManage && !ran) {
        return <EmptyState icon={ShieldCheck} title={t('campaigns.review.notReviewed')} />;
    }
    const Icon = CHANNEL_ICON[campaign.channel];

    return (
        <div className="igr:space-y-4">
            <FieldError message={actions.review.isError && ran ? errorMessage(actions.review.error, t) : undefined} />
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px] igr:lg:items-start">
                <div className="igr:space-y-4">
                    <Card>
                        <CardHeader>
                            <CardTitle className="igr:text-section">{t('campaigns.review.summary')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="igr:divide-y igr:text-support">
                                <SummaryRow label={t('campaigns.wizard.step.audience')} onEdit={() => onEdit('audience')}>
                                    {segmentNames.join(', ') || '—'}
                                </SummaryRow>
                                <SummaryRow label={t('campaigns.wizard.step.message')} onEdit={() => onEdit('message')}>
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        <Icon className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                                        {t(`campaigns.channel.${campaign.channel}`)} · {messageSummaryName(campaign) ?? '—'}
                                        {campaign.is_ab ? ` · ${t('campaigns.list.ab')}` : ''}
                                    </span>
                                </SummaryRow>
                                {campaign.channel === 'whatsapp' && (campaign.channel_account_id || (options.whatsapp_numbers ?? []).length > 1) ? (
                                    <SummaryRow label={t('campaigns.number.label')} onEdit={() => onEdit('content')}>
                                        {!campaign.channel_account_id
                                            ? t('campaigns.number.auto')
                                            : (options.whatsapp_numbers?.find((n) => n.id === campaign.channel_account_id)?.name ?? t('campaigns.number.gone'))}
                                    </SummaryRow>
                                ) : null}
                                {campaign.coupon ? (
                                    <SummaryRow label={t('campaigns.coupon.reviewLabel')} onEdit={() => onEdit('message')}>
                                        {couponSummary(t, campaign.coupon, options.workspace.currency, workspace.locale)}
                                    </SummaryRow>
                                ) : null}
                                <SummaryRow label={t('campaigns.wizard.step.schedule')} onEdit={() => onEdit('schedule')}>
                                    {sentence ? t(sentence.titleKey, sentence.titleVars) : t(`campaigns.schedule.mode.${campaign.send_mode}`)}
                                    {campaign.send_until ? (
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('campaigns.limits.untilSummary', { at: formatDateTime(campaign.send_until, workspace.locale, workspace.timezone) })}</span>
                                    ) : null}
                                </SummaryRow>
                            </dl>
                        </CardContent>
                    </Card>
                    {!ran && actions.review.isError ? (
                        <ReviewBlocked campaign={campaign} error={actions.review.error} retrying={actions.review.isPending} onRetry={() => actions.review.mutate()} onEdit={onEdit} />
                    ) : compliance === null || cost === null || actions.review.isPending ? (
                        <div className="igr:space-y-3" aria-busy="true">
                            <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.review.running')}</p>
                            <Skeleton className="igr:h-28 igr:rounded-xl" />
                            <Skeleton className="igr:h-40 igr:rounded-xl" />
                        </div>
                    ) : (
                        <>
                            {!compliance.channel_available ? (
                                <Callout
                                    tone="danger"
                                    action={
                                        <Button asChild size="sm" variant="outline">
                                            <Link to={`/w/${workspace.id}/conexiones`}>{t('campaigns.wizard.goChannels')}</Link>
                                        </Button>
                                    }
                                >
                                    {t('campaigns.review.noChannel')}
                                </Callout>
                            ) : null}
                            <TemplateIssues
                                issues={compliance.template_issues ?? []}
                                workspaceId={workspace.id}
                                onFix={canManage ? (v) => onEdit('message', variantFromParam(v, variantsOf(campaign))) : undefined}
                                onChangeNumber={canManage ? () => onEdit('content') : undefined}
                            />
                            <MessageIssues issues={messageIssues} onFix={canManage ? (v) => onEdit('message', variantFromParam(v, variantsOf(campaign))) : undefined} />
                            <CouponIssues issues={couponIssues} workspaceId={workspace.id} onFix={canManage ? (v) => onEdit('message', variantFromParam(v, variantsOf(campaign))) : undefined} />
                            {onlyMeta ? (
                                <Callout tone="info" title={t('campaigns.waCompose.waitTitle')}>
                                    {t('campaigns.waCompose.waitHelp')}
                                </Callout>
                            ) : null}
                            <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-4">
                                <Tile label={t('campaigns.review.audience')} value={formatNumber(compliance.audience, workspace.locale)} />
                                <Tile label={t('campaigns.review.willSend')} value={formatNumber(compliance.will_send, workspace.locale)} strong />
                                <Tile label={t('campaigns.review.excluded')} value={formatNumber(compliance.excluded_total, workspace.locale)} />
                                <Tile label={t('campaigns.review.holdout')} value={formatNumber(compliance.holdout, workspace.locale)} />
                            </div>
                            {compliance.estimated ? <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.review.estimated', { n: formatNumber(compliance.checked, workspace.locale) })}</p> : null}
                            {compliance.meta_limit ? (
                                <MetaLimitNotice
                                    limit={compliance.meta_limit}
                                    locale={workspace.locale}
                                    saving={actions.update.isPending}
                                    onChange={canManage ? (cap) => actions.update.mutate({ daily_cap: cap }) : undefined}
                                />
                            ) : null}
                            {compliance.warmup ? (
                                <Callout tone="info" title={t('campaigns.review.warmupTitle', { count: compliance.warmup.days })}>
                                    {t('campaigns.review.warmupHelp', {
                                        first: formatNumber(compliance.warmup.first_day, workspace.locale),
                                        date: formatDate(compliance.warmup.finish_on, workspace.locale),
                                    })}
                                </Callout>
                            ) : null}
                            <Card>
                                <CardHeader>
                                    <CardTitle className="igr:flex igr:items-center igr:gap-2">
                                        <ShieldCheck className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                                        {t('campaigns.review.compliance')}
                                    </CardTitle>
                                    <CardDescription>{t('campaigns.review.complianceHelp')}</CardDescription>
                                </CardHeader>
                                <CardContent className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                                    <ReasonList title={t('campaigns.review.excludedWhy')} items={compliance.excluded} empty={t('campaigns.review.noneExcluded')} />
                                    <ReasonList title={t('campaigns.review.deferredWhy')} items={compliance.deferred} empty={t('campaigns.review.noneDeferred')} />
                                    {compliance.first_send_at ? (
                                        <p className="igr:text-caption igr:text-muted-foreground igr:sm:col-span-2">
                                            {compliance.last_send_at && compliance.last_send_at !== compliance.first_send_at
                                                ? t('campaigns.review.window', {
                                                      from: formatDateTime(compliance.first_send_at, workspace.locale, workspace.timezone),
                                                      to: formatDateTime(compliance.last_send_at, workspace.locale, workspace.timezone),
                                                  })
                                                : t('campaigns.review.windowSingle', { at: formatDateTime(compliance.first_send_at, workspace.locale, workspace.timezone) })}
                                        </p>
                                    ) : null}
                                </CardContent>
                            </Card>
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('campaigns.review.cost')}</CardTitle>
                                    <CardDescription>{cost.note}</CardDescription>
                                </CardHeader>
                                <CardContent className="igr:space-y-3">
                                    {cost.unpriced ? (
                                        <p className="igr:text-support igr:font-medium">{t('campaigns.review.unpriced')}</p>
                                    ) : (
                                        <p className="igr:text-figure igr:font-semibold igr:tabular-nums">
                                            {cost.total_local !== null && cost.currency !== 'USD' ? formatMoney(cost.total_local, cost.currency, workspace.locale) : formatMoney(cost.total_usd, 'USD', workspace.locale)}
                                            {cost.total_local !== null && cost.currency !== 'USD' ? (
                                                <span className="igr:ml-2 igr:text-support igr:font-normal igr:text-muted-foreground">≈ {formatMoney(cost.total_usd, 'USD', workspace.locale)}</span>
                                            ) : null}
                                        </p>
                                    )}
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
                                                        <TD className="igr:text-right igr:tabular-nums">{formatNumber(r.recipients, workspace.locale)}</TD>
                                                        <TD className="igr:text-right igr:tabular-nums">
                                                            {r.rate_usd !== null ? `US$ ${r.rate_usd.toLocaleString(workspace.locale, { minimumFractionDigits: 4, maximumFractionDigits: 4 })}` : '—'}
                                                        </TD>
                                                        <TD className="igr:text-right igr:tabular-nums">{formatMoney(r.total_usd, 'USD', workspace.locale)}</TD>
                                                    </TR>
                                                ))}
                                            </TBody>
                                        </Table>
                                    ) : null}
                                    {!cost.unpriced && cost.total_local !== null && cost.currency !== 'USD' ? <FxNote meta={cost.fx} locale={workspace.locale} className="igr:text-caption igr:text-muted-foreground" /> : null}
                                    {cost.channel === 'whatsapp' ? (
                                        <p className={cn('igr:text-caption', cost.rates_stale ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                                            {cost.rates_stale
                                                ? t('campaigns.review.ratesStale', { date: formatDate(cost.rates_effective_from, workspace.locale, 'UTC') })
                                                : t('campaigns.review.ratesFrom', { date: formatDate(cost.rates_effective_from, workspace.locale, 'UTC') })}
                                        </p>
                                    ) : null}
                                </CardContent>
                            </Card>
                        </>
                    )}
                </div>
                <div className="igr:space-y-2 igr:lg:sticky igr:lg:top-4">
                    <p className="igr:text-support igr:font-medium">{t('campaigns.content.previewTitle')}</p>
                    {previewId ? (
                        <TemplatePreview templateId={previewId} channel={campaign.channel} />
                    ) : (
                        <div className="igr:grid igr:min-h-48 igr:place-items-center igr:rounded-xl igr:border igr:border-dashed igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('campaigns.content.previewEmpty')}</div>
                    )}
                </div>
            </div>
            {compliance !== null && cost !== null && !actions.review.isPending ? (
                <div className="igr:sticky igr:bottom-0 igr:z-10 igr:-mx-4 igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-background/95 igr:px-4 igr:py-3 igr:backdrop-blur igr:sm:static igr:sm:mx-0 igr:sm:border-0 igr:sm:bg-transparent igr:sm:p-0">
                    <span className="igr:mr-auto igr:text-caption igr:text-muted-foreground">{t('campaigns.review.checkedAt', { when: formatDateTime(compliance.checked_at, workspace.locale, workspace.timezone) })}</span>
                    {canManage ? (
                        <>
                            <Button variant="outline" loading={actions.review.isPending} onClick={() => actions.review.mutate()}>
                                {t('campaigns.review.rerun')}
                            </Button>
                            {onlyMeta ? (
                                <Button
                                    loading={actions.waitForMeta.isPending}
                                    disabled={!compliance.channel_available || compliance.will_send + compliance.deferred.reduce((s, d) => s + d.count, 0) === 0}
                                    onClick={() =>
                                        actions.waitForMeta.mutate(undefined, {
                                            onSuccess: (c) => {
                                                toast.success(c.status === 'awaiting_meta' ? t('campaigns.waCompose.waitingToast') : c.send_mode === 'now' ? t('campaigns.review.sentToast') : t('campaigns.review.scheduledToast'));
                                                void navigate(`/w/${workspace.id}/campanas/${campaign.id}`);
                                            },
                                        })
                                    }
                                >
                                    {t('campaigns.waCompose.waitButton')}
                                </Button>
                            ) : (
                                <Button
                                    loading={actions.schedule.isPending}
                                    disabled={!compliance.channel_available || (compliance.template_issues ?? []).length > 0 || couponIssues.length > 0 || messageIssues.length > 0 || compliance.will_send + compliance.deferred.reduce((s, d) => s + d.count, 0) === 0}
                                    onClick={() =>
                                        actions.schedule.mutate(undefined, {
                                            onSuccess: () => {
                                                toast.success(campaign.send_mode === 'now' ? t('campaigns.review.sentToast') : t('campaigns.review.scheduledToast'));
                                                void navigate(`/w/${workspace.id}/campanas/${campaign.id}`);
                                            },
                                        })
                                    }
                                >
                                    {campaign.send_mode === 'now' ? t('campaigns.review.approveNow') : t('campaigns.review.approve')}
                                </Button>
                            )}
                        </>
                    ) : null}
                </div>
            ) : null}
            <FieldError message={actions.schedule.isError ? errorMessage(actions.schedule.error, t) : actions.waitForMeta.isError ? errorMessage(actions.waitForMeta.error, t) : undefined} />
        </div>
    );
}

/**
 * La revisión no se pudo hacer (0.61.0): qué falta (a quién o el mensaje) con el botón para ir a ese paso, o el error
 * con «Revisar de nuevo». Antes los esqueletos se quedaban cargando para siempre.
 */
function ReviewBlocked({ campaign, error, retrying, onRetry, onEdit }: { campaign: CampaignDetail; error: unknown; retrying: boolean; onRetry: () => void; onEdit: (s: WizardStep, v?: VariantKey) => void }) {
    const { t } = useTranslation();
    const missing = missingForReview(campaign);
    // Con prueba A/B, «Tu mensaje» abre la versión que todavía no tiene el suyo.
    const empty = variantsOf(campaign).find((v) => !v.template_id)?.key;
    return (
        <Callout
            tone="warning"
            title={missing ? t(`campaigns.review.blocked.${missing}`) : t('campaigns.review.blocked.title')}
            action={
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {missing ? (
                        <Button size="sm" onClick={() => onEdit(missing, missing === 'message' ? empty : undefined)}>
                            {t(`campaigns.review.blocked.go.${missing}`)}
                        </Button>
                    ) : null}
                    <Button size="sm" variant="outline" loading={retrying} onClick={onRetry}>
                        {t('campaigns.review.blocked.retry')}
                    </Button>
                </div>
            }
        >
            {missing ? t(`campaigns.review.blocked.${missing}Help`) : errorMessage(error, t)}
        </Callout>
    );
}

function SummaryRow({ label, onEdit, children }: { label: string; onEdit: () => void; children: React.ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:items-start igr:gap-3 igr:py-2.5 igr:first:pt-0 igr:last:pb-0">
            <dt className="igr:w-24 igr:shrink-0 igr:font-medium igr:text-muted-foreground igr:sm:w-36">{label}</dt>
            <dd className="igr:min-w-0 igr:flex-1 igr:text-foreground">{children}</dd>
            <button type="button" onClick={onEdit} className="igr:shrink-0 igr:rounded-sm igr:text-caption igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                {t('campaigns.review.change')}
            </button>
        </div>
    );
}

function Tile({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
    return (
        <Card className="igr:p-3">
            <p className="igr:text-caption igr:text-muted-foreground">{label}</p>
            <p className={cn('igr:mt-1 igr:text-xl igr:tabular-nums', strong ? 'igr:font-semibold' : 'igr:font-medium')}>{value}</p>
        </Card>
    );
}

function ReasonList({ title, items, empty }: { title: string; items: { reason: string; label: string; count: number }[]; empty: string }) {
    const { workspace } = useWorkspace();
    return (
        <div>
            <h4 className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</h4>
            {items.length === 0 ? (
                <p className="igr:text-support">{empty}</p>
            ) : (
                <ul className="igr:space-y-1">
                    {items.map((i) => (
                        <li key={i.reason} className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-support">
                            <span>{i.label}</span>
                            <span className="igr:tabular-nums">{formatNumber(i.count, workspace.locale)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
