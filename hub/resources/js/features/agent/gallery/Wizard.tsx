import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { IconTile } from '@/components/ui/icon-tile';
import { SheetBody, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useStepFocus } from '@/hooks/useStepFocus';
import { cn } from '@/lib/cn';
import { ActionStatusBadge, DownCallout } from '../ActionDown';
import type { AgentAction } from '../actions';
import type { GalleryIcon } from './icons';
import type { WizardStep } from './types';

/*
 * El marco de los asistentes de «Nueva acción» (0.90.0): la cabecera con de qué es, los tres pasos, lo que se ve y los botones de abajo. Va dentro
 * del cajón de `ActionStudio`, que es el mismo para la lista y para cada asistente: pasar de una a otro no cierra ni abre nada.
 */

export function Wizard({
    icon,
    title,
    help,
    current,
    changed,
    steps,
    step,
    onStep,
    flagged,
    onBack,
    notice,
    children,
    foot,
}: {
    icon: GalleryIcon;
    title: string;
    help: string;
    /** La que se está cambiando; `null`, una nueva. */
    current: AgentAction | null;
    changed: boolean;
    steps: readonly [string, string, string];
    step: WizardStep;
    onStep: (step: WizardStep) => void;
    /** Los pasos con algo por arreglar, cuando ya se intentó seguir. */
    flagged: readonly WizardStep[];
    /** Volver a la lista (solo en una nueva). */
    onBack: (() => void) | null;
    notice?: ReactNode;
    children: ReactNode;
    foot: ReactNode;
}) {
    const { t } = useTranslation();
    const stepBox = useStepFocus(step);
    return (
        <>
            <SheetHeader>
                {onBack ? (
                    <Button type="button" variant="ghost" size="sm" className="igr:-mt-1 igr:mb-1 igr:-ml-2.5 igr:self-start igr:text-muted-foreground" onClick={onBack}>
                        <ArrowLeft aria-hidden />
                        {t('actionGallery.back')}
                    </Button>
                ) : null}
                <div className="igr:flex igr:min-w-0 igr:items-start igr:gap-3">
                    <IconTile icon={icon.icon} tone={icon.tone} />
                    <div className="igr:min-w-0">
                        <SheetTitle className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <span className="igr:min-w-0 igr:break-words">{title}</span>
                            {current ? <ActionStatusBadge a={current} /> : null}
                            {changed && current ? <Badge variant="warning">{t('agent.actions.unsaved')}</Badge> : null}
                        </SheetTitle>
                        <SheetDescription>{help}</SheetDescription>
                    </div>
                </div>
            </SheetHeader>
            <nav aria-label={t('actionGallery.steps.label')} className="igr:border-b igr:px-5 igr:py-2">
                <ol className="igr:flex igr:gap-1 igr:overflow-x-auto igr:scrollbar-none">
                    {steps.map((name, i) => {
                        const at = i as WizardStep;
                        const bad = flagged.includes(at);
                        return (
                            <li key={name} className="igr:shrink-0">
                                <button
                                    type="button"
                                    aria-current={at === step ? 'step' : undefined}
                                    onClick={() => onStep(at)}
                                    className={cn(
                                        'igr:inline-flex igr:h-8 igr:items-center igr:gap-1.5 igr:rounded-full igr:px-2.5 igr:text-caption igr:font-medium igr:transition-colors igr:pointer-coarse:h-10 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                        at === step ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded-full igr:text-caption igr:tabular-nums',
                                            bad ? 'igr:bg-destructive igr:text-destructive-foreground' : at === step ? 'igr:bg-primary igr:text-primary-foreground' : 'igr:bg-muted',
                                        )}
                                    >
                                        {i + 1}
                                    </span>
                                    {name}
                                    {bad ? <span className="igr:sr-only">{t('agent.actions.steps.hasProblems')}</span> : null}
                                </button>
                            </li>
                        );
                    })}
                </ol>
            </nav>
            <SheetBody>
                <div ref={stepBox} className="igr:min-w-0 igr:space-y-5">
                    {current?.down ? <DownCallout down={current.down} /> : null}
                    {notice}
                    {children}
                </div>
            </SheetBody>
            {foot}
        </>
    );
}

/** De qué trata el paso: a dónde va el foco al llegar. */
export function StepTitle({ title, help }: { title: string; help?: ReactNode }) {
    return (
        <div>
            <h3 data-step-title className="igr:text-heading igr:font-semibold igr:text-foreground igr:focus:outline-none">
                {title}
            </h3>
            {help ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}
