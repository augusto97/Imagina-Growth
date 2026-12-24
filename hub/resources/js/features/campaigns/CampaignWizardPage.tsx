import { Info, Megaphone } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { ApprovalNotice } from '@/features/approvals/ApprovalNotice';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { dropUnsaved } from '@/lib/unsaved';
import { useCampaign, useCampaignActions, useCampaignOptions } from './api';
import { AudienceStep } from './AudienceStep';
import { ContentStep } from './ContentStep';
import { StatusBadge } from './labels';
import { variantFromParam, variantsOf, wizardParams } from './message';
import { MessageStep } from './MessageStep';
import { MissingState } from './MissingState';
import { ReviewStep } from './ReviewStep';
import { ScheduleStep } from './ScheduleStep';
import type { StepGuard } from './stepGuard';
import { stepFromParam, type WizardStep } from './wizard';
import { WizardSteps } from './WizardSteps';
import type { CampaignDetail, CampaignOptions, VariantKey } from './types';

/*
 * El asistente de campañas: cinco pasos (0.62.0) — a quién → con qué empiezas (el canal y la galería) → tu mensaje (el
 * editor) → cuándo → revisar. La dirección dice el paso y la versión: `?paso=message&variante=B`. Cambiar de paso guarda
 * lo que tenga el paso abierto (0.84.0, `StepGuard`); al salir del asistente sin guardar, pregunta.
 */

export function CampaignWizardPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { campaignId = '' } = useParams();
    const campaign = useCampaign(workspace.id, campaignId);
    const options = useCampaignOptions(workspace.id);
    const back = <AutoBreadcrumbs />;

    if (blockedByError(campaign) && isApiError(campaign.error, 'not_found')) {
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
    if (blockedByError(campaign) || blockedByError(options)) {
        return (
            <>
                {back}
                <ErrorState error={campaign.error ?? options.error} onRetry={() => void (blockedByError(campaign) ? campaign.refetch() : options.refetch())} />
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
            <StaleLine query={options} />
            <StaleLine query={campaign} />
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
    const actions = useCampaignActions(workspace.id, campaign.id);

    // Al pasar de paso, el foco va al título del que se abre (0.84.0): «Continuar» desaparecía y el lector de pantalla no decía nada.
    const stepBox = useStepFocus(step);
    const guard = useRef<StepGuard | null>(null);
    const [moving, setMoving] = useState<WizardStep | null>(null);

    /** Cambia de paso sin mirar si falta guardar algo (ya se guardó). */
    const go = (s: WizardStep, v?: VariantKey | null) => {
        if (s !== step) dropUnsaved();
        setParams(wizardParams(s, v), { replace: true });
    };

    /** Guarda lo que tenga el paso abierto y cambia; si no se pudo guardar, se queda (el paso dice por qué). */
    const leave = async (s: WizardStep, v?: VariantKey | null) => {
        if (moving !== null || (s === step && v === undefined)) return;
        setMoving(s);
        const saved = guard.current?.dirty ? await guard.current.save() : true;
        setMoving(null);
        if (saved) go(s, v);
    };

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

    const shared = { campaign, options, canManage, moving, onLeave: (s: WizardStep, v?: VariantKey | null) => void leave(s, v) };

    return (
        <>
            <PageHeader title={campaign.name} description={t('campaigns.wizard.subtitle')} meta={<StatusBadge status={campaign.status} />} breadcrumb={false} />
            <WizardSteps campaign={campaign} step={step} moving={moving} onGo={shared.onLeave} />
            <MetaWaitNotice campaign={campaign} canManage={canManage} saving={actions.update.isPending} onStopWaiting={() => actions.update.mutate({})} onFix={() => shared.onLeave('message')} />
            <ApprovalNotice campaign={campaign} canManage={canManage} step={step} className="igr:mb-4" />
            <div ref={stepBox}>
                {step === 'audience' && <AudienceStep {...shared} guard={guard} />}
                {step === 'content' && <ContentStep key={variant} {...shared} guard={guard} variant={variant} onGo={go} />}
                {step === 'message' && <MessageStep key={campaign.channel} {...shared} guard={guard} variant={variant} onGo={go} />}
                {step === 'schedule' && <ScheduleStep {...shared} guard={guard} />}
                {step === 'review' && <ReviewStep campaign={campaign} options={options} canManage={canManage} onEdit={go} />}
            </div>
        </>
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
