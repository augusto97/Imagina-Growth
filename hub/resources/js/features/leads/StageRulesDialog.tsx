import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useSaveStageRules } from './api';
import { addQuestion, DEFAULT_LIMITS, moveQuestion, removeQuestion, rulesBody, rulesDraft, rulesProblem, setQuestion, type StageRules, type StageRulesLimits, type StageRulesProblem } from './stageRules';

/** El tope que dice cada problema. */
const PROBLEM_LIMIT: Record<StageRulesProblem, keyof StageRulesLimits> = { goal_long: 'goal', question_long: 'question', too_many: 'questions', advance_long: 'advance_when', days: 'stale_days' };

/**
 * «Configurar etapa» (0.46.0, modulos.md M18): lo que hace el agente con IA cuando la persona está en esta etapa, sus
 * preguntas en orden, cuándo pasa un lead a ella, a los cuántos días está quieto y si cuenta como lead calificado para
 * Meta. Se monta al abrirse (el borrador nace de las reglas guardadas).
 */
export function StageRulesDialog({
    pipelineId,
    stage,
    rules,
    qualifiedStage,
    limits = DEFAULT_LIMITS,
    onClose,
}: {
    pipelineId: string;
    stage: { key: string; label: string };
    rules: StageRules | undefined;
    /** La etapa calificada de hoy (otra etapa), para decir que la marca se mueve. */
    qualifiedStage: { key: string; label: string } | null;
    limits?: StageRulesLimits;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveStageRules(workspace.id);
    const [draft, setDraft] = useState(() => rulesDraft(rules));
    const problem = rulesProblem(draft, limits);
    const set = (patch: Partial<typeof draft>) => setDraft((d) => ({ ...d, ...patch }));
    const movesFrom = draft.qualified && qualifiedStage !== null && qualifiedStage.key !== stage.key ? qualifiedStage : null;

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent className="igr:sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('leads.stageRules.title', { stage: stage.label })}</DialogTitle>
                    <DialogDescription>{t('leads.stageRules.help')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (problem !== null) return;
                        save.mutate(
                            { pipeline: pipelineId, stage: stage.key, body: rulesBody(draft) },
                            {
                                onSuccess: () => {
                                    toast.success(t('leads.stageRules.saved', { stage: stage.label }));
                                    onClose();
                                },
                                onError: (err) => toast.error(errorMessage(err, t)),
                            },
                        );
                    }}
                >
                    <div className="igr:space-y-1">
                        <Label htmlFor="stage-goal">{t('leads.stageRules.goal')}</Label>
                        <Textarea
                            id="stage-goal"
                            rows={3}
                            value={draft.goal}
                            maxLength={limits.goal}
                            placeholder={t('leads.stageRules.goalPlaceholder')}
                            aria-invalid={problem === 'goal_long' ? true : undefined}
                            onChange={(e) => set({ goal: e.target.value })}
                        />
                    </div>

                    <fieldset className="igr:space-y-2">
                        <legend className="igr:text-[13px] igr:font-medium">{t('leads.stageRules.questions')}</legend>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('leads.stageRules.questionsHelp')}</p>
                        <ol className="igr:space-y-2">
                            {draft.questions.map((q, i) => (
                                <li key={i} className="igr:flex igr:items-center igr:gap-1.5">
                                    <span className="igr:w-5 igr:shrink-0 igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">{i + 1}.</span>
                                    <Input
                                        aria-label={t('leads.stageRules.question', { n: i + 1 })}
                                        value={q}
                                        maxLength={limits.question}
                                        placeholder={i === 0 ? t('leads.stageRules.questionPlaceholder') : undefined}
                                        onChange={(e) => set({ questions: setQuestion(draft.questions, i, e.target.value) })}
                                    />
                                    <Button type="button" variant="ghost" size="icon" className="igr:size-8 igr:shrink-0" disabled={i === 0} aria-label={t('leads.stageRules.up', { n: i + 1 })} onClick={() => set({ questions: moveQuestion(draft.questions, i, -1) })}>
                                        <ArrowUp />
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="igr:size-8 igr:shrink-0"
                                        disabled={i === draft.questions.length - 1}
                                        aria-label={t('leads.stageRules.down', { n: i + 1 })}
                                        onClick={() => set({ questions: moveQuestion(draft.questions, i, 1) })}
                                    >
                                        <ArrowDown />
                                    </Button>
                                    <Button type="button" variant="ghost" size="icon" className="igr:size-8 igr:shrink-0" aria-label={t('leads.stageRules.remove', { n: i + 1 })} onClick={() => set({ questions: removeQuestion(draft.questions, i) })}>
                                        <Trash2 />
                                    </Button>
                                </li>
                            ))}
                        </ol>
                        <Button type="button" variant="outline" size="sm" disabled={draft.questions.length >= limits.questions} onClick={() => set({ questions: addQuestion(draft.questions, limits.questions) })}>
                            <Plus aria-hidden />
                            {t('leads.stageRules.addQuestion')}
                        </Button>
                    </fieldset>

                    <div className="igr:space-y-1">
                        <Label htmlFor="stage-advance">{t('leads.stageRules.advanceWhen')}</Label>
                        <Textarea
                            id="stage-advance"
                            rows={2}
                            value={draft.advance_when}
                            maxLength={limits.advance_when}
                            placeholder={t('leads.stageRules.advancePlaceholder')}
                            aria-invalid={problem === 'advance_long' ? true : undefined}
                            onChange={(e) => set({ advance_when: e.target.value })}
                        />
                        <p className="igr:text-caption igr:text-muted-foreground">{t('leads.stageRules.advanceHelp')}</p>
                    </div>

                    <div className="igr:space-y-1">
                        <Label htmlFor="stage-stale">{t('leads.stageRules.staleDays')}</Label>
                        <Input
                            id="stage-stale"
                            inputMode="numeric"
                            className="igr:w-28"
                            value={draft.stale_days}
                            placeholder={t('leads.stageRules.stalePlaceholder')}
                            aria-invalid={problem === 'days' ? true : undefined}
                            onChange={(e) => set({ stale_days: e.target.value.replace(/[^\d]/g, '') })}
                        />
                        <p className="igr:text-caption igr:text-muted-foreground">{t('leads.stageRules.staleHelp', { max: limits.stale_days })}</p>
                    </div>

                    <div className="igr:space-y-1">
                        <label className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                            <Checkbox className="igr:mt-0.5" checked={draft.qualified} onChange={(e) => set({ qualified: e.target.checked })} />
                            <span>
                                <span className="igr:font-medium">{t('leads.stageRules.qualified')}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('leads.stageRules.qualifiedHelp')}</span>
                            </span>
                        </label>
                        {movesFrom ? <p className="igr:text-caption igr:text-warning">{t('leads.stageRules.qualifiedMoves', { stage: movesFrom.label })}</p> : null}
                    </div>

                    {problem !== null ? <Callout tone="warning">{t(`leads.stageRules.problems.${problem}`, { max: limits[PROBLEM_LIMIT[problem]] })}</Callout> : null}

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={problem !== null || save.isPending}>
                            {t('leads.stageRules.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
