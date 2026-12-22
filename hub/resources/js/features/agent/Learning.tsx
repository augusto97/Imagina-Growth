import { ArrowRight, Brain, Check, GraduationCap, MessageSquareQuote, Pencil, Plus, Undo2, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAgentLessons, useCreateLesson, useUpdateLesson } from './api';
import { useConflictGuard } from './Conflicts';
import { type StudioSection } from './logic';
import { SectionHeader, StudioCard } from './Studio';
import { type AgentLearning, type AgentLesson, type AgentSettings, LEARNING_MODES } from './types';

/**
 * «Cómo aprende» (0.12.0; ordenado en 0.14.0, inteligencia.md §6.9 a §6.11): de dónde aprende (de tu equipo: solo, con tu
 * aprobación o nada), si recuerda lo que le dice cada persona, si te pregunta lo que no sabe y si ordena lo que sabe. Se
 * guarda con la barra de cambios del estudio. Las reglas que ya usa están en «Lo que sabe» → Reglas y lo que espera tu
 * aprobación, en «Por revisar».
 */
export const LESSON_MAX_CHARS = 280;

export function LearningSection({ s, set, onGo }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void; onGo: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const learning = s.learning;
    const setLearning = (patch: Partial<AgentLearning>) => set({ learning: { ...learning, ...patch } });
    return (
        <>
            <SectionHeader section="aprendizaje" />
            <Callout tone="info" className="igr:mb-4">
                {t('agent.studio.learning.instant')}
            </Callout>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <StudioCard title={t('agent.studio.learning.loopTitle')} description={t('agent.studio.learning.loopHelp')}>
                        <ul className="igr:divide-y">
                            <li className="igr:py-3 igr:first:pt-0">
                                <Switch checked={learning.ask} onCheckedChange={(ask) => setLearning({ ask })} label={t('agent.studio.questions.ask')} description={t('agent.studio.questions.askHelp')} />
                            </li>
                            <li className="igr:py-3">
                                <Switch checked={learning.organize} onCheckedChange={(organize) => setLearning({ organize })} label={t('agent.studio.learning.organize')} description={t('agent.studio.learning.organizeHelp')} />
                            </li>
                            <li className="igr:py-3 igr:last:pb-0">
                                <Switch checked={learning.memory} onCheckedChange={(memory) => setLearning({ memory })} label={t('agent.studio.learning.memory')} description={t('agent.studio.learning.memoryHelp')} />
                                <p className="igr:mt-2 igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/50 igr:p-3 igr:text-xs igr:text-muted-foreground">
                                    <Brain className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                    {t('agent.studio.learning.memoryWhere')}
                                </p>
                            </li>
                        </ul>
                    </StudioCard>
                    <StudioCard title={t('agent.studio.learning.modeTitle')} description={t('agent.studio.learning.modeHelp')}>
                        <fieldset className="igr:grid igr:gap-2 igr:lg:grid-cols-3">
                            <legend className="igr:sr-only">{t('agent.studio.learning.modeTitle')}</legend>
                            {LEARNING_MODES.map((mode) => (
                                <label
                                    key={mode}
                                    className={cn(
                                        'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:bg-card igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                        learning.mode === mode ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="agent-learning-mode"
                                        value={mode}
                                        checked={learning.mode === mode}
                                        onChange={() => setLearning({ mode })}
                                        className="igr:mt-0.5 igr:accent-primary"
                                    />
                                    <span className="igr:min-w-0">
                                        <span className="igr:block igr:text-support igr:font-medium">{t(`agent.studio.learning.modes.${mode}`)}</span>
                                        <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(`agent.studio.learning.modesHelp.${mode}`)}</span>
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                    </StudioCard>
                </div>
                <div className="igr:space-y-4">
                    <StudioCard title={t('agent.studio.learning.howTitle')}>
                        <ol className="igr:space-y-2.5 igr:text-support">
                            {(['ask', 'organize', 'team', 'check', 'approve', 'private'] as const).map((k, i) => (
                                <li key={k} className="igr:flex igr:gap-2.5">
                                    <span className="igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-[11px] igr:font-semibold igr:text-brand-soft-foreground" aria-hidden>
                                        {i + 1}
                                    </span>
                                    {t(`agent.studio.learning.loop.${k}`)}
                                </li>
                            ))}
                        </ol>
                    </StudioCard>
                    <StudioCard>
                        <div className="igr:flex igr:flex-col igr:gap-2">
                            <Button type="button" variant="outline" size="sm" className="igr:justify-between" onClick={() => onGo('revisar')}>
                                {t('agent.studio.learning.goReview')}
                                <ArrowRight aria-hidden />
                            </Button>
                            <Button type="button" variant="outline" size="sm" className="igr:justify-between" onClick={() => onGo('conocimiento', 'reglas')}>
                                {t('agent.studio.learning.goRules')}
                                <ArrowRight aria-hidden />
                            </Button>
                        </div>
                    </StudioCard>
                </div>
            </div>
        </>
    );
}

/** «Reglas» (en «Lo que sabe», 0.14.0): las que ya usa (cambiar o dejar de usar) y una nueva escrita por ti. */
export function RulesPanel() {
    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_380px]">
            <div className="igr:min-w-0">
                <Lessons only="active" />
            </div>
            <NewLesson />
        </div>
    );
}

/** Las reglas que esperan tu aprobación (en «Por revisar», 0.14.0). */
export function PendingLessons({ lessons }: { lessons: AgentLesson[] }) {
    const { t } = useTranslation();
    return (
        <StudioCard title={t('agent.studio.learning.pendingTitle', { count: lessons.length })} description={t('agent.studio.learning.pendingHelp')}>
            <ul className="igr:space-y-2">
                {lessons.map((lesson) => (
                    <LessonItem key={lesson.id} lesson={lesson} />
                ))}
            </ul>
        </StudioCard>
    );
}

/** Las reglas que ya usa. */
function Lessons({ only }: { only: 'active' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useAgentLessons(workspace.id);
    if (query.isPending) {
        return (
            <StudioCard>
                <Skeleton className="igr:h-5 igr:w-48" />
                <Skeleton className="igr:h-16 igr:w-full" />
                <Skeleton className="igr:h-16 igr:w-full" />
            </StudioCard>
        );
    }
    if (query.isError) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    const active = query.data.data.filter((l) => l.status === only);
    if (active.length === 0) {
        return (
            <StudioCard>
                <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:py-6 igr:text-center">
                    <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft igr:text-primary" aria-hidden>
                        <GraduationCap className="igr:size-5" />
                    </span>
                    <p className="igr:text-body igr:font-medium">{t('agent.studio.learning.emptyTitle')}</p>
                    <p className="igr:max-w-md igr:text-support igr:text-muted-foreground">{t('agent.studio.learning.emptyHelp')}</p>
                </div>
            </StudioCard>
        );
    }
    return (
        <StudioCard title={t('agent.studio.learning.activeTitle', { count: active.length, max: query.data.max_active })} description={t('agent.studio.learning.activeHelp')}>
            <ul className="igr:space-y-2">
                {active.map((lesson) => (
                    <LessonItem key={lesson.id} lesson={lesson} />
                ))}
            </ul>
        </StudioCard>
    );
}

export function LessonItem({ lesson }: { lesson: AgentLesson }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateLesson(workspace.id);
    const conflicts = useConflictGuard();
    const [editing, setEditing] = useState(false);
    const [text, setText] = useState(lesson.lesson);
    const run = (patch: { lesson?: string; status?: AgentLesson['status']; replaces?: string[] }, done: string) =>
        update.mutate(
            { id: lesson.id, ...patch },
            {
                onSuccess: () => {
                    setEditing(false);
                    toast.success(t(done));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const pending = lesson.status === 'pending';
    return (
        <li className="igr:space-y-2 igr:rounded-lg igr:border igr:bg-card igr:p-3">
            {editing ? (
                <div className="igr:space-y-2">
                    <Label htmlFor={`lesson-${lesson.id}`} className="igr:sr-only">
                        {t('agent.studio.learning.lesson')}
                    </Label>
                    <Textarea id={`lesson-${lesson.id}`} rows={3} maxLength={LESSON_MAX_CHARS} value={text} onChange={(e) => setText(e.target.value)} />
                    <div className="igr:flex igr:justify-end igr:gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => {
                                setText(lesson.lesson);
                                setEditing(false);
                            }}
                        >
                            {t('agent.studio.learning.cancel')}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            disabled={text.trim() === ''}
                            loading={update.isPending || conflicts.checking}
                            onClick={() =>
                                conflicts.guard({ text, ref: lesson.id }, (replaces) => run({ lesson: text.trim(), ...(replaces.length > 0 ? { replaces } : {}) }, 'agent.studio.learning.saved'))
                            }
                        >
                            {t('agent.studio.learning.save')}
                        </Button>
                    </div>
                </div>
            ) : (
                <p className="igr:text-body igr:break-words">{lesson.lesson}</p>
            )}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                <Badge variant={lesson.kind === 'fact' ? 'warning' : 'secondary'}>{t(`agent.studio.learning.kinds.${lesson.kind}`)}</Badge>
                {/* En una sola línea de texto: si no cabe, se parte entre palabras y nunca empieza con «·». */}
                <span>
                    {[
                        t(`agent.studio.learning.sources.${lesson.source}`),
                        lesson.times > 1 ? t('agent.studio.learning.times', { count: lesson.times }) : null,
                        lesson.updated_at ? formatDateTime(lesson.updated_at) : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </div>
            {lesson.example ? (
                <details className="igr:group igr:rounded-md igr:bg-muted/40 igr:px-2.5 igr:py-1.5 igr:text-xs">
                    <summary className="igr:flex igr:cursor-pointer igr:items-center igr:gap-1.5 igr:font-medium igr:text-muted-foreground igr:select-none">
                        <MessageSquareQuote className="igr:size-3.5" aria-hidden />
                        {t('agent.studio.learning.example')}
                    </summary>
                    <dl className="igr:mt-2 igr:space-y-1.5">
                        {(['customer', 'ai', 'team'] as const).map((k) =>
                            lesson.example?.[k] ? (
                                <div key={k}>
                                    <dt className="igr:font-medium">{t(`agent.studio.learning.exampleParts.${k}`)}</dt>
                                    <dd className="igr:whitespace-pre-line igr:text-muted-foreground">{lesson.example[k]}</dd>
                                </div>
                            ) : null,
                        )}
                    </dl>
                </details>
            ) : null}
            {editing ? null : (
                <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                    {pending ? (
                        <Button type="button" size="sm" loading={update.isPending} onClick={() => run({ status: 'active' }, 'agent.studio.learning.approved')}>
                            <Check aria-hidden />
                            {t('agent.studio.learning.approve')}
                        </Button>
                    ) : null}
                    <Button type="button" variant="outline" size="sm" onClick={() => setEditing(true)}>
                        <Pencil aria-hidden />
                        {t('agent.studio.learning.edit')}
                    </Button>
                    <Button type="button" variant="ghost" size="sm" loading={update.isPending} onClick={() => run({ status: 'dismissed' }, 'agent.studio.learning.dismissed')}>
                        {pending ? <X aria-hidden /> : <Undo2 aria-hidden />}
                        {t(pending ? 'agent.studio.learning.dismiss' : 'agent.studio.learning.stop')}
                    </Button>
                </div>
            )}
            {conflicts.dialog}
        </li>
    );
}

/** Enseñarle algo directamente: queda en uso desde ya. */
function NewLesson() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateLesson(workspace.id);
    const conflicts = useConflictGuard();
    const [text, setText] = useState('');
    return (
        <StudioCard title={t('agent.studio.learning.newTitle')} description={t('agent.studio.learning.newHelp')}>
            <div>
                <Label htmlFor="agent-new-lesson" className="igr:sr-only">
                    {t('agent.studio.learning.newTitle')}
                </Label>
                <Textarea
                    id="agent-new-lesson"
                    rows={3}
                    maxLength={LESSON_MAX_CHARS}
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    placeholder={t('agent.studio.learning.newPlaceholder')}
                />
                <p className="igr:mt-1 igr:text-right igr:text-xs igr:text-muted-foreground">{t('agent.studio.learning.chars', { count: text.length, max: LESSON_MAX_CHARS })}</p>
            </div>
            <div className="igr:flex igr:justify-end">
                <Button
                    type="button"
                    size="sm"
                    disabled={text.trim() === ''}
                    loading={create.isPending || conflicts.checking}
                    onClick={() =>
                        conflicts.guard({ text }, (replaces) =>
                            create.mutate(
                                { lesson: text.trim(), replaces },
                                {
                                    onSuccess: () => {
                                        setText('');
                                        toast.success(t(replaces.length > 0 ? 'agent.studio.learning.createdReplacing' : 'agent.studio.learning.created'));
                                    },
                                    onError: (e) => toast.error(errorMessage(e, t)),
                                },
                            ),
                        )
                    }
                >
                    <Plus aria-hidden />
                    {t('agent.studio.learning.teach')}
                </Button>
            </div>
            {conflicts.dialog}
        </StudioCard>
    );
}
