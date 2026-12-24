import { useQueryClient } from '@tanstack/react-query';
import { Pause } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { keys } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Stepper } from '@/components/ui/checklist';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton, SkeletonText } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { leaveFor } from '@/lib/unsaved';
import { nextStep, useOnboarding, useUpdateOnboarding } from './api';
import { initialStep, previousStep, stepperStatuses } from './flow';
import { OnboardingShell } from './OnboardingShell';
import { AgentStep } from './steps/AgentStep';
import { BusinessStep } from './steps/BusinessStep';
import { ChannelsStep } from './steps/ChannelsStep';
import { ConnectStep } from './steps/ConnectStep';
import { DoneStep } from './steps/DoneStep';
import { StrategiesStep } from './steps/StrategiesStep';
import { TryStep } from './steps/TryStep';
import type { OnboardingStepKey, OnboardingUpdate } from './types';

/*
 * El asistente de configuración a pantalla completa (docs/diseno/rediseno-v2.md §4.2; enfoque-v3.md §5): 7 pasos con
 * su barra de progreso, en el orden que da el servidor según el negocio (una tienda conecta su web primero; un negocio
 * de servicios, su WhatsApp) y con el agente atendiendo al final («Tu agente aprende» y «Pruébalo y elige cómo
 * atiende»). El estado vive en el servidor (`GET/PUT onboarding`), así se pausa («Seguir después») y se retoma donde
 * quedó desde cualquier equipo. `?paso=connect` abre un paso directo (lo usan «Para hoy» y el Inicio). Para quien no
 * puede configurar el espacio de trabajo, el asistente dice a quién pedírselo.
 */

function WizardSkeleton() {
    return (
        <div className="igr:mx-auto igr:max-w-3xl igr:px-4 igr:py-10 igr:md:px-8" aria-busy>
            <Skeleton className="igr:h-4 igr:w-24" />
            <Skeleton className="igr:mt-3 igr:h-8 igr:w-80 igr:max-w-full" />
            <SkeletonText lines={2} className="igr:mt-3" />
            <div className="igr:mt-8 igr:grid igr:gap-3 igr:sm:grid-cols-3">
                {Array.from({ length: 3 }, (_, i) => (
                    <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                ))}
            </div>
        </div>
    );
}

function Wizard({ base }: { base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const [params] = useSearchParams();
    const onboarding = useOnboarding(workspace.id);
    const update = useUpdateOnboarding(workspace.id);
    const [viewing, setViewing] = useState<OnboardingStepKey | null>(null);
    const canSetup = workspace.abilities.includes('manageWorkspace');

    if (blockedByError(onboarding)) {
        return (
            <div className="igr:mx-auto igr:max-w-md igr:p-8">
                <ErrorState error={onboarding.error} onRetry={() => void onboarding.refetch()} />
            </div>
        );
    }
    const state = onboarding.data;
    if (!state) {
        return <WizardSkeleton />;
    }
    if (!canSetup) {
        return (
            <div className="igr:mx-auto igr:max-w-xl igr:px-4 igr:py-12">
                <EmptyState
                    illustration="locked"
                    title={t('onboarding.wizard.askTitle')}
                    description={t('onboarding.wizard.askBody')}
                    action={
                        <Button asChild>
                            <Link to={base}>{t('onboarding.shell.exit')}</Link>
                        </Button>
                    }
                />
            </div>
        );
    }

    const step = viewing ?? initialStep(state, params.get('paso'));
    const save = async (changes: OnboardingUpdate) => {
        const saved = await update.mutateAsync(changes);
        if (changes.business_type !== undefined || changes.vertical !== undefined) {
            // El tipo de negocio y la vertical cambian el menú y las palabras de toda la app.
            void qc.invalidateQueries({ queryKey: keys.me });
        }
        if (changes.after) setViewing(saved.current_step);
    };
    // Los pasos no cambian la dirección: si queda algo sin guardar, se pregunta antes (0.84.0).
    const go = (to: OnboardingStepKey) =>
        leaveFor(() => {
            setViewing(to);
            update.mutate({ current_step: to });
        });
    const back = () => {
        const prev = previousStep(state, step);
        if (prev) go(prev);
    };
    const forward = () => go(nextStep(state, step));
    const finish = async () => {
        await update.mutateAsync({ action: 'complete' });
        void qc.invalidateQueries({ queryKey: keys.me });
        await navigate(base);
    };
    const busy = update.isPending;

    return (
        <div className="igr:flex igr:min-h-full igr:flex-col">
            {/* En «Listo» el celular ya ve la lista completa: la barra de «Paso 2 de 6» sobraría. */}
            <div className={cn('igr:border-b igr:bg-card/60', step === 'done' && 'igr:max-md:hidden')}>
                <div className="igr:mx-auto igr:w-full igr:max-w-3xl igr:px-4 igr:py-3 igr:md:px-8 igr:md:py-4">
                    <StaleLine query={onboarding} />
                    <Stepper
                        steps={stepperStatuses(state, step).map(({ key, status, skipped }) => ({
                            key,
                            status,
                            title: skipped ? (
                                <>
                                    {t(`onboarding.wizard.steps.${key}`)}
                                    <span aria-hidden className="igr:block igr:font-normal igr:text-warning">
                                        {t('onboarding.wizard.pending')}
                                    </span>
                                </>
                            ) : (
                                t(`onboarding.wizard.steps.${key}`)
                            ),
                        }))}
                    />
                </div>
            </div>
            <div className="igr:flex igr:flex-1 igr:flex-col">
                {step === 'business' ? (
                    <BusinessStep state={state} base={base} save={save} busy={busy} />
                ) : step === 'connect' ? (
                    <ConnectStep state={state} base={base} onBack={back} onNext={forward} busy={busy} />
                ) : step === 'channels' ? (
                    <ChannelsStep state={state} base={base} onBack={back} onNext={forward} busy={busy} />
                ) : step === 'agent' ? (
                    <AgentStep state={state} base={base} onBack={back} onNext={forward} busy={busy} />
                ) : step === 'try' ? (
                    <TryStep state={state} base={base} onBack={back} onNext={forward} onGoTo={go} busy={busy} />
                ) : step === 'strategies' ? (
                    <StrategiesStep state={state} base={base} onBack={back} onNext={forward} onGoTo={go} busy={busy} />
                ) : (
                    <DoneStep state={state} onBack={back} onFinish={() => void finish()} onGoTo={go} busy={busy} />
                )}
            </div>
        </div>
    );
}

export function SetupWizardPage() {
    const { t } = useTranslation();
    return (
        <OnboardingShell
            exitLabel={t('onboarding.shell.pause')}
            aside={
                <span className="igr:hidden igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground igr:md:inline-flex">
                    <Pause className="igr:size-3.5" aria-hidden />
                    {t('onboarding.shell.saved')}
                </span>
            }
        >
            {(base) => <Wizard base={base} />}
        </OnboardingShell>
    );
}
