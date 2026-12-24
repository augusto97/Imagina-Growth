import { BotMessageSquare, Check, CircleHelp, MessageSquareQuote, RefreshCw, Sparkles, Users, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { InlineFold } from '@/components/ui/fold';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useAgentQuestions, useAnswerQuestion, useDismissQuestion, useReviewQuestions } from './api';
import { useConflictGuard } from './Conflicts';
import { PROFILE_KEYS, type ProfileKey } from './knowledge';
import { QUESTION_ANSWER_MAX, QUESTION_RULE_MAX, answerProblem, defaultSaveAs } from './logic';
import { QuestionChats, TeamReplies } from './QuestionParts';
import { StudioCard } from './Studio';
import { trainingLink } from './training';
import { type AgentQuestion, QUESTION_SAVE_AS, type QuestionSaveAs, type QuestionStatus } from './types';

/**
 * «Te pregunta» (0.13.0, inteligencia.md §6.10; en «Por revisar» desde la 0.14.0): una vez al día el agente revisa sus
 * chats y te pregunta lo que no sabe o le genera dudas. Respondes y queda en lo que sabe: como pregunta frecuente, como
 * regla, en la ficha o como «que lo atienda mi equipo». Nada se aprende sin tu respuesta. Si te aparece una respuesta
 * sugerida, salió de lo que respondió tu equipo: revísala antes de enseñarla. Antes de guardar, revisa si choca con algo
 * que ya sabe (0.14.0).
 */
export function QuestionsList({ ask, status }: { ask: boolean; status: Exclude<QuestionStatus, 'dismissed'> }) {
    const { workspace } = useWorkspace();
    const query = useAgentQuestions(workspace.id, status);
    if (query.isPending) {
        return (
            <StudioCard>
                <Skeleton className="igr:h-5 igr:w-2/3" />
                <Skeleton className="igr:h-24 igr:w-full" />
            </StudioCard>
        );
    }
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.data.data.length === 0) return <Empty status={status} ask={ask} lastReview={query.data.last_review_at} />;
    return (
        <>
            <StaleLine query={query} />
            <ul className="igr:space-y-3">
                {query.data.data.map((q) => (status === 'pending' ? <QuestionCard key={q.id} question={q} /> : <AnsweredItem key={q.id} question={q} />))}
            </ul>
        </>
    );
}

/** Los filtros de las preguntas (por responder y respondidas), con su número. */
export function QuestionsFilter({ value, onChange }: { value: Exclude<QuestionStatus, 'dismissed'>; onChange: (v: Exclude<QuestionStatus, 'dismissed'>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const counts = useAgentQuestions(workspace.id, 'pending').data?.counts;
    return (
        <SegmentedControl
            size="sm"
            label={t('agent.studio.questions.filter')}
            value={value}
            onChange={onChange}
            options={[
                { value: 'pending', label: t('agent.studio.questions.pendingTab', { count: counts?.pending ?? 0 }) },
                { value: 'answered', label: t('agent.studio.questions.answeredTab', { count: counts?.answered ?? 0 }) },
            ]}
        />
    );
}

/** Que revise ya sus conversaciones. */
export function ReviewQuestionsButton({ ask }: { ask: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const review = useReviewQuestions(workspace.id);
    return (
        <Button
            type="button"
            variant="outline"
            size="sm"
            loading={review.isPending}
            disabled={!ask}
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
    );
}

function Empty({ status, ask, lastReview }: { status: QuestionStatus; ask: boolean; lastReview: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const title = status !== 'pending' ? t('agent.studio.questions.answeredEmpty') : ask ? t('agent.studio.questions.emptyTitle') : t('agent.studio.questions.offTitle');
    const help = status !== 'pending' ? null : ask ? t('agent.studio.questions.emptyHelp') : t('agent.studio.questions.offHelp');
    return (
        <StudioCard>
            <EmptyState
                size="compact"
                bordered={false}
                icon={CircleHelp}
                title={title}
                description={[help, status === 'pending' && ask && lastReview ? t('agent.studio.questions.lastReview', { when: formatRelative(lastReview, workspace.locale) }) : null].filter(Boolean).join(' ') || undefined}
            />
        </StudioCard>
    );
}

/** Una pregunta por responder: lo que vio, cómo lo preguntaron, tu respuesta (con la sugerida, si hay) y dónde guardarla. */
export function QuestionCard({ question }: { question: AgentQuestion }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const answer = useAnswerQuestion(workspace.id);
    const conflicts = useConflictGuard();
    const dismiss = useDismissQuestion(workspace.id);
    const initial = defaultSaveAs(question.target);
    const [saveAs, setSaveAs] = useState<QuestionSaveAs>(initial.saveAs);
    const [profileKey, setProfileKey] = useState<ProfileKey>(initial.profileKey);
    const [text, setText] = useState(question.proposed_answer ?? '');
    const [situation, setSituation] = useState(question.situation ?? '');
    const problem = answerProblem(saveAs, text);
    // Una respuesta a medio escribir pregunta antes de perderse (0.84.0).
    useUnsaved(!answer.isSuccess && text.trim() !== '' && text !== (question.proposed_answer ?? ''), undefined, { within: ['seccion', 'parte'] });
    const variant = workspace.capabilities?.store ? 'store' : 'services';
    const id = `q-${question.id}`;
    const max = saveAs === 'lesson' ? QUESTION_RULE_MAX : saveAs === 'handoff' ? QUESTION_RULE_MAX - 120 : QUESTION_ANSWER_MAX;
    const save = (replaces: string[]) =>
        answer.mutate(
            {
                id: question.id,
                answer: text.trim(),
                save_as: saveAs,
                situation: saveAs === 'faq' ? situation.trim() || null : null,
                profile_key: saveAs === 'profile' ? profileKey : null,
                ...(replaces.length > 0 ? { replaces } : {}),
            },
            {
                onSuccess: () => toast.success(t(`agent.studio.questions.saved.${saveAs}`)),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    // «Que lo atienda mi equipo» no enseña una respuesta: no hay con qué chocar.
    const submit = () => (saveAs === 'handoff' ? save([]) : conflicts.guard({ text, question: saveAs === 'faq' ? situation || question.question : null }, save));
    return (
        <li className="igr:space-y-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:sm:p-5">
            <div className="igr:flex igr:gap-3">
                <CircleHelp className="igr:mt-1 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <div className="igr:min-w-0 igr:flex-1 igr:space-y-1">
                    <h3 className="igr:text-body igr:font-semibold igr:break-words">{question.question}</h3>
                    {question.why ? <p className="igr:text-support igr:text-muted-foreground">{question.why}</p> : null}
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5">
                        <Badge variant="secondary">{t(`agent.studio.questions.kinds.${question.kind}`)}</Badge>
                        {question.chats > 0 ? <QuestionChats question={question} /> : question.asks > 1 ? <Badge variant="outline">{t('agent.studio.questions.asks', { count: question.asks })}</Badge> : null}
                    </div>
                </div>
            </div>
            {question.examples.length > 0 || question.team ? (
                <InlineFold
                    className="igr:rounded-md igr:bg-muted/40 igr:px-2.5 igr:py-1.5 igr:text-caption"
                    label={
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:font-medium igr:text-muted-foreground">
                            <MessageSquareQuote className="igr:size-3.5" aria-hidden />
                            {t('agent.studio.questions.context')}
                        </span>
                    }
                >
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
                </InlineFold>
            ) : null}
            {saveAs === 'handoff' ? null : <TeamReplies question={question} value={text} onPick={setText} />}
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-answer`}>{t(saveAs === 'handoff' ? 'agent.studio.questions.handoffNote' : 'agent.studio.questions.yourAnswer')}</Label>
                {question.proposed_answer && question.origin !== 'setup' ? (
                    <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <Sparkles className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-ai-icon" aria-hidden />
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
                <p className={cn('igr:text-right igr:text-caption', problem === 'tooLongRule' ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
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
                    <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t(`agent.studio.questions.saveAsHelp.${saveAs}`)}</p>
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
                {/* «Responder en el chat» (0.38.0): el agente pregunta en «Entrenar» y ordena la respuesta donde va. */}
                <Button asChild variant="ghost" size="sm" className="igr:mr-auto">
                    <Link to={`/w/${workspace.id}/${trainingLink({ question: question.id })}`}>
                        <BotMessageSquare aria-hidden />
                        {t('agent.train.answerInChat')}
                    </Link>
                </Button>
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
                <Button type="button" size="sm" disabled={problem !== null} loading={answer.isPending || conflicts.checking} onClick={submit}>
                    {saveAs === 'handoff' ? <Users aria-hidden /> : <Check aria-hidden />}
                    {t(saveAs === 'handoff' ? 'agent.studio.questions.sendHandoff' : 'agent.studio.questions.teach')}
                </Button>
            </div>
            {conflicts.dialog}
        </li>
    );
}

/** Una pregunta que ya respondiste: qué respondiste y dónde quedó. */
export function AnsweredItem({ question }: { question: AgentQuestion }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <li className="igr:space-y-1.5 igr:rounded-lg igr:border igr:bg-card igr:p-3">
            <p className="igr:text-support igr:font-medium igr:break-words">{question.question}</p>
            {question.answer ? <p className="igr:text-support igr:whitespace-pre-line igr:text-muted-foreground igr:break-words">{question.answer}</p> : null}
            <p className="igr:text-caption igr:text-muted-foreground">
                {[question.saved_as ? t(`agent.studio.questions.savedAs.${question.saved_as}`) : null, question.answered_at ? formatDateTime(question.answered_at, workspace.locale) : null]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
        </li>
    );
}
