import { CalendarDays, CalendarRange, Check, CircleDashed, Sun } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CARD_ROW, Card } from '@/components/ui/card';
import { cn } from '@/lib/cn';
import { pendingSteps, stepOf, timelineText } from '../flow';
import { StepFrame } from '../StepFrame';
import type { Onboarding, OnboardingStepKey } from '../types';

/*
 * El último paso (docs/diseno/rediseno-v2.md §4.2): lo que quedó configurado y lo que falta, con un botón para hacerlo de
 * una vez (0.84.0: antes decía «¡Listo!» con pasos pendientes), y qué va a pasar ahora en una línea de tiempo (hoy, esta
 * semana, este mes) que arma el servidor según lo que quedó prendido. «Ir a mi Inicio» termina el asistente.
 */

const WHEN_ICON = { today: Sun, week: CalendarDays, month: CalendarRange } as const;

export function DoneStep({
    state,
    onBack,
    onFinish,
    onGoTo,
    busy,
}: {
    state: Onboarding;
    onBack: () => void;
    onFinish: () => void;
    onGoTo: (step: OnboardingStepKey) => void;
    busy: boolean;
}) {
    const { t } = useTranslation();
    const checks = state.steps.filter((s) => s.key !== 'done');
    const pending = pendingSteps(state);
    const active = stepOf(state, 'strategies')?.active ?? [];
    const names = state.recommended.filter((s) => active.includes(s.key)).map((s) => s.name);

    return (
        <StepFrame
            state={state}
            step="done"
            title={t(pending.length === 0 ? 'onboarding.wizard.done.title' : 'onboarding.wizard.done.titlePending')}
            description={pending.length === 0 ? t('onboarding.wizard.done.description') : t('onboarding.wizard.done.descriptionPending', { count: pending.length })}
            onBack={onBack}
            onNext={onFinish}
            nextLabel={t('onboarding.wizard.done.finish')}
            busy={busy}
        >
            <div className="igr:grid igr:items-start igr:gap-x-8 igr:gap-y-7 igr:md:grid-cols-2">
                <div>
                    <Card className="igr:overflow-hidden">
                        <ul className="igr:divide-y">
                            {checks.map((step) => {
                                const off = 'available' in step && !step.available;
                                const name = t(`onboarding.wizard.done.checks.${step.key}`);
                                return (
                                    <li key={step.key} className={cn(CARD_ROW, 'igr:min-h-12')}>
                                        <span
                                            aria-hidden
                                            className={cn(
                                                'igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full',
                                                step.done ? 'igr:bg-success-soft igr:text-success-icon' : 'igr:bg-muted igr:text-muted-foreground',
                                            )}
                                        >
                                            {step.done ? <Check className="igr:size-3.5" strokeWidth={3} /> : <CircleDashed className="igr:size-3.5" />}
                                        </span>
                                        <span className="igr:min-w-0 igr:flex-1">
                                            <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{name}</span>
                                            {/* La marca verde ya dice que está hecho: el texto, solo para el lector de pantalla. */}
                                            <span className={step.done ? 'igr:sr-only' : 'igr:block igr:text-caption igr:text-muted-foreground'}>
                                                {t(step.done ? 'onboarding.wizard.done.ready' : off ? 'onboarding.wizard.done.notInPlan' : 'onboarding.wizard.done.pending')}
                                            </span>
                                        </span>
                                        {!step.done && !off ? (
                                            <Button size="sm" variant="outline" className="igr:shrink-0 igr:max-lg:h-10" onClick={() => onGoTo(step.key)}>
                                                {t('onboarding.wizard.done.do')}
                                                <span className="igr:sr-only">: {name}</span>
                                            </Button>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ul>
                    </Card>
                    {names.length > 0 ? <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('onboarding.wizard.done.on', { names: names.join(', ') })}</p> : null}
                </div>
                <div>
                    <h2 className="igr:text-body igr:font-semibold igr:text-foreground">{t('onboarding.wizard.done.next')}</h2>
                    <ol className="igr:mt-3 igr:space-y-5">
                        {state.timeline.map((item) => {
                            const Icon = WHEN_ICON[item.when];
                            return (
                                <li key={item.when} className="igr:flex igr:gap-3">
                                    <span aria-hidden className="igr:mt-0.5 igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-muted-foreground">
                                        <Icon className="igr:size-3.5" />
                                    </span>
                                    <span className="igr:min-w-0">
                                        <span className="igr:block igr:text-caption igr:font-medium igr:text-muted-foreground">{t(`onboarding.wizard.done.when.${item.when}`)}</span>
                                        <span className="igr:mt-0.5 igr:block igr:text-support igr:text-foreground">{timelineText(item.text)}</span>
                                    </span>
                                </li>
                            );
                        })}
                    </ol>
                </div>
            </div>
        </StepFrame>
    );
}
