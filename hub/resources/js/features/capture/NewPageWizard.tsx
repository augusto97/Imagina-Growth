import { ArrowLeft, ArrowRight, Calculator, CalendarCheck, MessageCircle, Sparkles, Tag, Ticket, type LucideIcon } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { ScaleToFit } from '@/features/onsite/ScaleToFit';
import { useLandingMutations } from './api';
import { TemplatePicker, useCanWriteWithAi } from './LandingDesignParts';
import { LandingMiniature, MINIATURE_WIDTH } from './LandingMiniature';
import { DEFAULT_ACCENT, pageLook } from './model';
import type { LandingGoal, LandingTemplate } from './types';

export const GOALS: readonly LandingGoal[] = ['contact', 'quote', 'appointment', 'offer', 'event'];

export const GOAL_ICON: Record<LandingGoal, LucideIcon> = { contact: MessageCircle, quote: Calculator, appointment: CalendarCheck, offer: Tag, event: Ticket };

/** El diseño que mejor le va a cada objetivo (el mismo de `LandingPresets::TEMPLATE` en el hub). */
export const GOAL_TEMPLATE: Record<LandingGoal, LandingTemplate> = { contact: 'split', quote: 'split', appointment: 'centered', offer: 'hero', event: 'hero' };

type Step = 'goal' | 'template' | 'texts';
const STEPS: readonly Step[] = ['goal', 'template', 'texts'];

/**
 * Asistente de «Nueva página» (modulos.md M12): para qué es → diseño → nombre y título. La página nace con los
 * textos, los beneficios, las preguntas y los campos de ese objetivo, en borrador; con la IA disponible se puede abrir
 * el editor con «Escribir con IA» listo.
 */
export function NewPageWizard({ onClose, initialGoal }: { onClose: () => void; /** Elegido en la galería: empieza en los textos con su diseño. */ initialGoal?: LandingGoal }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const { create } = useLandingMutations(workspace.id);
    const canWrite = useCanWriteWithAi();
    const [step, setStep] = useState<Step>(initialGoal ? 'texts' : 'goal');
    const stepTitle = useStepFocus<HTMLHeadingElement>(step);
    const [goal, setGoal] = useState<LandingGoal>(initialGoal ?? 'contact');
    const [template, setTemplate] = useState<LandingTemplate>(GOAL_TEMPLATE[initialGoal ?? 'contact']);
    const [name, setName] = useState('');
    const [title, setTitle] = useState('');
    const [withAi, setWithAi] = useState(true);
    const index = STEPS.indexOf(step);
    const id = useId();
    const chooseGoal = (g: LandingGoal) => {
        setGoal(g);
        setTemplate(GOAL_TEMPLATE[g]);
    };
    const submit = () =>
        create.mutate(
            { name: name.trim(), goal, template, ...(title.trim() !== '' ? { title: title.trim() } : {}) },
            { onSuccess: (page) => void navigate(`/w/${workspace.id}/paginas-de-captura/${page.id}?vista=diseno${canWrite && withAi ? '&ia=1' : ''}`) },
        );
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className={cn('igr:sm:max-w-2xl', step === 'texts' && 'igr:md:max-w-3xl')}>
                <DialogHeader>
                    <DialogTitle ref={stepTitle}>{t(`capture.wizard.steps.${step}.title`)}</DialogTitle>
                    <DialogDescription>{t(`capture.wizard.steps.${step}.description`)}</DialogDescription>
                </DialogHeader>
                <ol className="igr:mb-3 igr:flex igr:gap-1.5" aria-label={t('capture.wizard.progress', { current: index + 1, total: STEPS.length })}>
                    {STEPS.map((s, i) => (
                        <li key={s} className={cn('igr:h-1 igr:flex-1 igr:rounded-full', i <= index ? 'igr:bg-primary' : 'igr:bg-muted')} aria-current={s === step ? 'step' : undefined}>
                            <span className="igr:sr-only">{t(`capture.wizard.steps.${s}.title`)}</span>
                        </li>
                    ))}
                </ol>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (step === 'texts') submit();
                        else setStep(STEPS[index + 1] ?? 'texts');
                    }}
                >
                    {step === 'goal' ? (
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2" role="radiogroup" aria-label={t('capture.wizard.steps.goal.title')}>
                            {GOALS.map((g) => {
                                const Icon = GOAL_ICON[g];
                                return (
                                    <label
                                        key={g}
                                        className={cn(
                                            'igr:flex igr:cursor-pointer igr:items-start igr:gap-3 igr:rounded-xl igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                            goal === g ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent',
                                        )}
                                    >
                                        <input type="radio" name={`${id}-goal`} className="igr:sr-only" checked={goal === g} onChange={() => chooseGoal(g)} />
                                        <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-brand-soft igr:text-brand-soft-foreground">
                                            <Icon className="igr:size-4.5" aria-hidden />
                                        </span>
                                        <span className="igr:min-w-0">
                                            <span className="igr:block igr:text-support igr:font-medium">{t(`capture.wizard.goals.${g}.name`)}</span>
                                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`capture.wizard.goals.${g}.help`)}</span>
                                        </span>
                                    </label>
                                );
                            })}
                        </div>
                    ) : null}
                    {step === 'template' ? <TemplatePicker value={template} accent={DEFAULT_ACCENT} onChange={setTemplate} /> : null}
                    {step === 'texts' ? (
                        <div className="igr:grid igr:gap-5 igr:md:grid-cols-[minmax(0,1fr)_17rem]">
                            <div className="igr:min-w-0 igr:space-y-4">
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor={`${id}-name`}>{t('capture.pages.create.name')}</Label>
                                    <Input
                                        id={`${id}-name`}
                                        required
                                        minLength={2}
                                        maxLength={160}
                                        value={name}
                                        onChange={(e) => setName(e.target.value)}
                                        placeholder={t(`capture.wizard.goals.${goal}.namePlaceholder`)}
                                        autoFocus
                                    />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('capture.pages.create.nameHelp')}</p>
                                </div>
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor={`${id}-title`}>{t('capture.pages.create.headline')}</Label>
                                    <Input id={`${id}-title`} maxLength={120} value={title} onChange={(e) => setTitle(e.target.value)} placeholder={t(`capture.wizard.goals.${goal}.title`)} />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('capture.wizard.titleHelp')}</p>
                                </div>
                                {canWrite ? (
                                    <label className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-support">
                                        <input type="checkbox" className="igr:mt-0.5 igr:size-4 igr:accent-primary" checked={withAi} onChange={(e) => setWithAi(e.target.checked)} />
                                        <span>
                                            <span className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                                                <Sparkles className="igr:size-4 igr:text-primary" aria-hidden />
                                                {t('capture.wizard.ai')}
                                            </span>
                                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('capture.wizard.aiHelp')}</span>
                                        </span>
                                    </label>
                                ) : null}
                                {create.isError ? <FieldError message={errorMessage(create.error, t)} /> : null}
                            </div>
                            <WizardPreview goal={goal} template={template} title={title} />
                        </div>
                    ) : null}
                    <DialogFooter>
                        {index > 0 ? (
                            <Button type="button" variant="ghost" onClick={() => setStep(STEPS[index - 1] ?? 'goal')}>
                                <ArrowLeft aria-hidden />
                                {t('capture.wizard.back')}
                            </Button>
                        ) : (
                            <Button type="button" variant="ghost" onClick={onClose}>
                                {t('common.cancel')}
                            </Button>
                        )}
                        {step === 'texts' ? (
                            <Button type="submit" loading={create.isPending} disabled={name.trim().length < 2}>
                                {t('capture.pages.create.submit')}
                            </Button>
                        ) : (
                            <Button type="submit">
                                {t('capture.wizard.next')}
                                <ArrowRight aria-hidden />
                            </Button>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Cómo se verá la página (0.61.0): la miniatura con el diseño elegido, el título que se escribe (o el del ejemplo), la
 * etiqueta, el botón y los beneficios del objetivo, en el color de la marca. Cambia mientras se escribe.
 */
function WizardPreview({ goal, template, title }: { goal: LandingGoal; template: LandingTemplate; title: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const k = `capture.wizard.goals.${goal}`;
    const look = pageLook(
        { title: title.trim() || t(`${k}.title`), look: { template, color: null, eyebrow: t(`${k}.eyebrow`), button: t(`${k}.button`), image_src: null } },
        workspace.brand_kit?.color,
    );
    return (
        <figure className="igr:min-w-0 igr:space-y-2 igr:max-md:hidden">
            <figcaption className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('capture.wizard.preview')}</figcaption>
            <div className="igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted/40 igr:shadow-xs">
                <ScaleToFit virtualWidth={MINIATURE_WIDTH} height={190} fallbackWidth={272} label={t('capture.wizard.previewLabel', { title: look.title })}>
                    <LandingMiniature look={{ ...look, benefits: t(`${k}.benefits`, { returnObjects: true }) as string[] }} business={workspace.name} />
                </ScaleToFit>
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('capture.wizard.previewHelp')}</p>
        </figure>
    );
}
