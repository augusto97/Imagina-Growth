import { Check, Loader2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { approvalStep } from '@/features/approvals/status';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { useCampaignOptions } from './api';
import { messageSummaryName } from './message';
import { paceShort } from './pace/pace';
import { STEPS, stepDone, type WizardStep } from './wizard';
import type { CampaignDetail } from './types';

/**
 * La barra de pasos (0.61.0): cada paso con su número (o la marca si ya está listo), su nombre y, debajo, lo que se
 * eligió («Clientes VIP», «Oferta de diciembre», «Al aprobar») o lo que falta. Tocar uno guarda lo del paso abierto antes de
 * moverse (0.84.0).
 */
export function WizardSteps({ campaign, step, moving, onGo }: { campaign: CampaignDetail; step: WizardStep; moving: WizardStep | null; onGo: (s: WizardStep) => void }) {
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
        schedule: campaign.pace ? paceShort(t, campaign.pace, workspace.locale) : campaign.send_mode === 'scheduled' && campaign.send_at ? formatDateTime(campaign.send_at, workspace.locale, workspace.timezone) : t(`campaigns.schedule.mode.${campaign.send_mode}`),
        // Con la aprobación de alguien más de por medio (0.94.0), en qué va; si no, si ya está revisada.
        review: approvalStep(t, campaign) ?? (stepDone(campaign, 'review') ? t('campaigns.wizard.readyToApprove') : t('campaigns.wizard.reviewPending')),
    };
    return (
        <nav aria-label={t('campaigns.wizard.steps')} className="igr:mb-5">
            <ol className="igr:grid igr:grid-cols-5 igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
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
                                    {moving === s ? <Loader2 className="igr:size-3.5 igr:animate-spin" /> : done && !current ? <Check className="igr:size-3.5" /> : i + 1}
                                </span>
                                {/* En el celular, el número arriba y el nombre corto debajo, para que se lea entero. */}
                                <span className="igr:w-full igr:min-w-0 igr:sm:w-auto igr:sm:flex-1">
                                    <span className={cn('igr:block igr:truncate igr:text-caption igr:font-semibold igr:sm:text-support', current ? 'igr:text-foreground' : 'igr:text-muted-foreground')}>
                                        <span className="igr:sm:hidden">{t(`campaigns.wizard.stepShort.${s}`)}</span>
                                        <span className="igr:hidden igr:sm:inline">{t(`campaigns.wizard.step.${s}`)}</span>
                                    </span>
                                    <span className="igr:hidden igr:truncate igr:text-caption igr:text-muted-foreground igr:md:block">{summary[s]}</span>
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

