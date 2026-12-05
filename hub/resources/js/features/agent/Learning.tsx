import { Brain, Check, GraduationCap, MessageSquareQuote, Pencil, Plus, Undo2, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { SectionHeader, StudioCard } from './Studio';
import { type AgentLearning, type AgentLesson, type AgentSettings, LEARNING_MODES } from './types';

/**
 * «Lo que aprendió» (0.12.0, inteligencia.md §6.9): cómo aprende (solo, con tu aprobación o nada) y si recuerda lo que
 * le dice cada persona, que se guardan con la barra de cambios del estudio, y las lecciones: las que esperan tu
 * aprobación, las que ya usa (aprobar, cambiar, dejar de usar) y una nueva escrita por ti.
 */
export const LESSON_MAX_CHARS = 280;

export function LearningSection({ s, set }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void }) {
    const { t } = useTranslation();
    const learning = s.learning;
    const setLearning = (patch: Partial<AgentLearning>) => set({ learning: { ...learning, ...patch } });
    return (
        <>
            <SectionHeader section="aprendizaje" />
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <Lessons />
                    <NewLesson />
                </div>
                <div className="igr:space-y-4">
                    <StudioCard title={t('agent.studio.learning.modeTitle')} description={t('agent.studio.learning.modeHelp')}>
                        <fieldset className="igr:space-y-2">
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
                    <StudioCard title={t('agent.studio.learning.memoryTitle')}>
                        <Switch checked={learning.memory} onCheckedChange={(memory) => setLearning({ memory })} label={t('agent.studio.learning.memory')} description={t('agent.studio.learning.memoryHelp')} />
                        <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/50 igr:p-3 igr:text-xs igr:text-muted-foreground">
                            <Brain className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                            {t('agent.studio.learning.memoryWhere')}
                        </p>
                    </StudioCard>
                    <StudioCard title={t('agent.studio.learning.howTitle')}>
                        <ul className="igr:space-y-1.5 igr:text-support">
                            {(['corrections', 'team', 'edited', 'facts', 'private'] as const).map((k) => (
                                <li key={k} className="igr:flex igr:gap-2">
                                    <span className="igr:mt-2 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" aria-hidden />
                                    {t(`agent.studio.learning.how.${k}`)}
                                </li>
                            ))}
                        </ul>
                    </StudioCard>
                </div>
            </div>
        </>
    );
}

/** Las lecciones: primero las que esperan tu aprobación, después las que ya usa. */
function Lessons() {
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
    const pending = query.data.data.filter((l) => l.status === 'pending');
    const active = query.data.data.filter((l) => l.status === 'active');
    if (pending.length === 0 && active.length === 0) {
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
        <>
            {pending.length > 0 ? (
                <StudioCard title={t('agent.studio.learning.pendingTitle', { count: pending.length })} description={t('agent.studio.learning.pendingHelp')} className="igr:border-warning/40">
                    <ul className="igr:space-y-2">
                        {pending.map((lesson) => (
                            <LessonItem key={lesson.id} lesson={lesson} />
                        ))}
                    </ul>
                </StudioCard>
            ) : null}
            <StudioCard title={t('agent.studio.learning.activeTitle', { count: active.length, max: query.data.max_active })} description={t('agent.studio.learning.activeHelp')}>
                {active.length > 0 ? (
                    <ul className="igr:space-y-2">
                        {active.map((lesson) => (
                            <LessonItem key={lesson.id} lesson={lesson} />
                        ))}
                    </ul>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('agent.studio.learning.activeEmpty')}</p>
                )}
            </StudioCard>
        </>
    );
}

function LessonItem({ lesson }: { lesson: AgentLesson }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateLesson(workspace.id);
    const [editing, setEditing] = useState(false);
    const [text, setText] = useState(lesson.lesson);
    const run = (patch: { lesson?: string; status?: AgentLesson['status'] }, done: string) =>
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
                        <Button type="button" size="sm" disabled={text.trim() === ''} loading={update.isPending} onClick={() => run({ lesson: text.trim() }, 'agent.studio.learning.saved')}>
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
        </li>
    );
}

/** Enseñarle algo directamente: queda en uso desde ya. */
function NewLesson() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateLesson(workspace.id);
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
                    loading={create.isPending}
                    onClick={() =>
                        create.mutate(text.trim(), {
                            onSuccess: () => {
                                setText('');
                                toast.success(t('agent.studio.learning.created'));
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    <Plus aria-hidden />
                    {t('agent.studio.learning.teach')}
                </Button>
            </div>
        </StudioCard>
    );
}
