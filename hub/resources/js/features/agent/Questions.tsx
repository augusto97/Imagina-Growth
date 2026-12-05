import { Check, CircleHelp, MessageSquareQuote, RefreshCw, Sparkles, Users, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAgentQuestions, useAnswerQuestion, useDismissQuestion, useReviewQuestions } from './api';
import { PROFILE_KEYS, type ProfileKey } from './knowledge';
import { QUESTION_ANSWER_MAX, QUESTION_RULE_MAX, answerProblem, defaultSaveAs } from './logic';
import { SectionHeader, StudioCard } from './Studio';
import { type AgentQuestion, type AgentSettings, QUESTION_SAVE_AS, type QuestionSaveAs, type QuestionStatus } from './types';

/**
 * «Te pregunta» (0.13.0, inteligencia.md §6.10): una vez al día el agente revisa sus chats y te pregunta lo que no sabe o
 * le genera dudas. Respondes y queda en lo que sabe: como pregunta frecuente, como regla, en la ficha o como «que lo
 * atienda mi equipo». Nada se aprende sin tu respuesta. Si te aparece una respuesta sugerida, salió de lo que respondió
 * tu equipo: revísala antes de enseñarla.
 */
export function QuestionsSection({ s, set }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [status, setStatus] = useState<Exclude<QuestionStatus, 'dismissed'>>('pending');
    const query = useAgentQuestions(workspace.id, status);
    const review = useReviewQuestions(workspace.id);
    const counts = query.data?.counts;
    return (
        <>
            <SectionHeader section="preguntas">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    loading={review.isPending}
                    disabled={!s.learning.ask}
                    onClick={() =>
                        review.mutate(undefined, {
                            onSuccess: () => toast.success(t('agent.studio.questions.reviewQueued')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    <RefreshCw aria-hidden />
                    {t('agent.studio.questions.reviewNow')}
                </Button>
            </SectionHeader>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <SegmentedControl
                        size="sm"
                        label={t('agent.studio.questions.filter')}
                        value={status}
                        onChange={setStatus}
                        options={[
                            { value: 'pending', label: t('agent.studio.questions.pendingTab', { count: counts?.pending ?? 0 }) },
                            { value: 'answered', label: t('agent.studio.questions.answeredTab', { count: counts?.answered ?? 0 }) },
                        ]}
                    />
                    {query.isPending ? (
                        <StudioCard>
                            <Skeleton className="igr:h-5 igr:w-2/3" />
                            <Skeleton className="igr:h-24 igr:w-full" />
                        </StudioCard>
                    ) : query.isError ? (
                        <ErrorState error={query.error} onRetry={() => void query.refetch()} />
                    ) : query.data.data.length === 0 ? (
                        <Empty status={status} ask={s.learning.ask} lastReview={query.data.last_review_at} />
                    ) : (
                        <ul className="igr:space-y-3">
                            {query.data.data.map((q) => (status === 'pending' ? <QuestionCard key={q.id} question={q} /> : <AnsweredItem key={q.id} question={q} />))}
                        </ul>
                    )}
                </div>
                <div className="igr:space-y-4">
                    <StudioCard title={t('agent.studio.questions.askTitle')}>
                        <Switch
                            checked={s.learning.ask}
                            onCheckedChange={(ask) => set({ learning: { ...s.learning, ask } })}
                            label={t('agent.studio.questions.ask')}
                            description={t('agent.studio.questions.askHelp')}
                        />
                    </StudioCard>
                    <StudioCard title={t('agent.studio.questions.howTitle')}>
                        <ul className="igr:space-y-1.5 igr:text-support">
                            {(['review', 'group', 'suggest', 'approve', 'private'] as const).map((k) => (
                                <li key={k} className="igr:flex igr:gap-2">
                                    <span className="igr:mt-2 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" aria-hidden />
                                    {t(`agent.studio.questions.how.${k}`)}
                                </li>
                            ))}
                        </ul>
                    </StudioCard>
                </div>
            </div>
        </>
    );
}

function Empty({ status, ask, lastReview }: { status: QuestionStatus; ask: boolean; lastReview: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const title = status !== 'pending' ? t('agent.studio.questions.answeredEmpty') : ask ? t('agent.studio.questions.emptyTitle') : t('agent.studio.questions.offTitle');
    const help = status !== 'pending' ? null : ask ? t('agent.studio.questions.emptyHelp') : t('agent.studio.questions.offHelp');
    return (
        <StudioCard>
            <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:py-6 igr:text-center">
                <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft igr:text-primary" aria-hidden>
                    <CircleHelp className="igr:size-5" />
                </span>
                <p className="igr:text-body igr:font-medium">{title}</p>
                {help ? <p className="igr:max-w-md igr:text-support igr:text-muted-foreground">{help}</p> : null}
                {status === 'pending' && ask && lastReview ? (
                    <p className="igr:text-xs igr:text-muted-foreground">{t('agent.studio.questions.lastReview', { when: formatRelative(lastReview, workspace.locale) })}</p>
                ) : null}
            </div>
        </StudioCard>
    );
}

/** Una pregunta por responder: lo que vio, cómo lo preguntaron, tu respuesta (con la sugerida, si hay) y dónde guardarla. */
function QuestionCard({ question }: { question: AgentQuestion }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const answer = useAnswerQuestion(workspace.id);
    const dismiss = useDismissQuestion(workspace.id);
    const initial = defaultSaveAs(question.target);
    const [saveAs, setSaveAs] = useState<QuestionSaveAs>(initial.saveAs);
    const [profileKey, setProfileKey] = useState<ProfileKey>(initial.profileKey);
    const [text, setText] = useState(question.proposed_answer ?? '');
    const [situation, setSituation] = useState(question.situation ?? '');
    const problem = answerProblem(saveAs, text);
    const variant = workspace.capabilities?.store ? 'store' : 'services';
    const id = `q-${question.id}`;
    const max = saveAs === 'lesson' ? QUESTION_RULE_MAX : saveAs === 'handoff' ? QUESTION_RULE_MAX - 120 : QUESTION_ANSWER_MAX;
    const submit = () =>
        answer.mutate(
            { id: question.id, answer: text.trim(), save_as: saveAs, situation: saveAs === 'faq' ? situation.trim() || null : null, profile_key: saveAs === 'profile' ? profileKey : null },
            {
                onSuccess: () => toast.success(t(`agent.studio.questions.saved.${saveAs}`)),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <li className={cn('igr:space-y-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:sm:p-5', question.asks > 1 && 'igr:border-warning/40')}>
            <div className="igr:flex igr:gap-3">
                <span className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-brand-soft igr:text-primary" aria-hidden>
                    <CircleHelp className="igr:size-4" />
                </span>
                <div className="igr:min-w-0 igr:flex-1 igr:space-y-1">
                    <h3 className="igr:text-body igr:font-semibold igr:break-words">{question.question}</h3>
                    {question.why ? <p className="igr:text-support igr:text-muted-foreground">{question.why}</p> : null}
                    <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                        <Badge variant={question.kind === 'confirm' ? 'warning' : 'secondary'}>{t(`agent.studio.questions.kinds.${question.kind}`)}</Badge>
                        {question.asks > 1 ? <Badge variant="outline">{t('agent.studio.questions.asks', { count: question.asks })}</Badge> : null}
                    </div>
                </div>
            </div>
            {question.examples.length > 0 || question.team ? (
                <details className="igr:rounded-md igr:bg-muted/40 igr:px-2.5 igr:py-1.5 igr:text-xs">
                    <summary className="igr:flex igr:cursor-pointer igr:items-center igr:gap-1.5 igr:font-medium igr:text-muted-foreground igr:select-none">
                        <MessageSquareQuote className="igr:size-3.5" aria-hidden />
                        {t('agent.studio.questions.context')}
                    </summary>
                    <dl className="igr:mt-2 igr:space-y-1.5">
                        {question.examples.length > 0 ? (
                            <div>
                                <dt className="igr:font-medium">{t('agent.studio.questions.examples')}</dt>
                                {question.examples.map((e, i) => (
                                    <dd key={i} className="igr:whitespace-pre-line igr:text-muted-foreground">
                                        «{e}»
                                    </dd>
                                ))}
                            </div>
                        ) : null}
                        {question.team ? (
                            <div>
                                <dt className="igr:font-medium">{t('agent.studio.questions.team')}</dt>
                                <dd className="igr:whitespace-pre-line igr:text-muted-foreground">{question.team}</dd>
                            </div>
                        ) : null}
                    </dl>
                </details>
            ) : null}
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-answer`}>{t(saveAs === 'handoff' ? 'agent.studio.questions.handoffNote' : 'agent.studio.questions.yourAnswer')}</Label>
                {question.proposed_answer ? (
                    <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                        <Sparkles className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
                        {t('agent.studio.questions.proposedHelp')}
                    </p>
                ) : null}
                <Textarea
                    id={`${id}-answer`}
                    rows={3}
                    maxLength={max}
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    placeholder={t(saveAs === 'handoff' ? 'agent.studio.questions.handoffPlaceholder' : 'agent.studio.questions.answerPlaceholder')}
                    aria-invalid={problem === 'tooLongRule' || problem === 'tooLong' ? true : undefined}
                />
                <p className={cn('igr:text-right igr:text-xs', problem === 'tooLongRule' ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                    {problem === 'tooLongRule' ? t('agent.studio.questions.ruleTooLong', { max }) : t('agent.studio.learning.chars', { count: text.length, max })}
                </p>
            </div>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <div>
                    <Label htmlFor={`${id}-save`}>{t('agent.studio.questions.saveAs')}</Label>
                    <Select id={`${id}-save`} className="igr:mt-1.5" value={saveAs} onChange={(e) => setSaveAs(e.target.value as QuestionSaveAs)}>
                        {QUESTION_SAVE_AS.map((v) => (
                            <option key={v} value={v}>
                                {t(`agent.studio.questions.saveAsOptions.${v}`)}
                            </option>
                        ))}
                    </Select>
                    <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t(`agent.studio.questions.saveAsHelp.${saveAs}`)}</p>
                </div>
                {saveAs === 'faq' ? (
                    <div>
                        <Label htmlFor={`${id}-situation`}>{t('agent.studio.questions.situation')}</Label>
                        <Input id={`${id}-situation`} className="igr:mt-1.5" maxLength={500} value={situation} onChange={(e) => setSituation(e.target.value)} placeholder={question.question} />
                    </div>
                ) : null}
                {saveAs === 'profile' ? (
                    <div>
                        <Label htmlFor={`${id}-profile`}>{t('agent.studio.questions.profilePart')}</Label>
                        <Select id={`${id}-profile`} className="igr:mt-1.5" value={profileKey} onChange={(e) => setProfileKey(e.target.value as ProfileKey)}>
                            {PROFILE_KEYS.map((k) => (
                                <option key={k} value={k}>
                                    {t(`agent.knowledge.profile.labels.${variant}.${k}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                ) : null}
            </div>
            <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    loading={dismiss.isPending}
                    onClick={() =>
                        dismiss.mutate(question.id, {
                            onSuccess: () => toast.success(t('agent.studio.questions.dismissed')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    <X aria-hidden />
                    {t('agent.studio.questions.dismiss')}
                </Button>
                <Button type="button" size="sm" disabled={problem !== null} loading={answer.isPending} onClick={submit}>
                    {saveAs === 'handoff' ? <Users aria-hidden /> : <Check aria-hidden />}
                    {t(saveAs === 'handoff' ? 'agent.studio.questions.sendHandoff' : 'agent.studio.questions.teach')}
                </Button>
            </div>
        </li>
    );
}

/** Una pregunta que ya respondiste: qué respondiste y dónde quedó. */
function AnsweredItem({ question }: { question: AgentQuestion }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <li className="igr:space-y-1.5 igr:rounded-lg igr:border igr:bg-card igr:p-3">
            <p className="igr:text-support igr:font-medium igr:break-words">{question.question}</p>
            {question.answer ? <p className="igr:text-support igr:whitespace-pre-line igr:text-muted-foreground igr:break-words">{question.answer}</p> : null}
            <p className="igr:text-xs igr:text-muted-foreground">
                {[question.saved_as ? t(`agent.studio.questions.savedAs.${question.saved_as}`) : null, question.answered_at ? formatDateTime(question.answered_at, workspace.locale) : null]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
        </li>
    );
}
