import { ArrowRight, Check, CircleHelp, CopyCheck, GraduationCap, ListChecks, MessageSquareWarning, MoveRight, PartyPopper, Search, Split, ThumbsUp, Wand2, type LucideIcon } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAgentLessons, useAgentProposals, useAgentQuestions, useApplyProposal, useDismissProposal, useReviewKnowledge } from './api';
import { GapsCard } from './KnowledgeTab';
import { useKnowledge } from './knowledgeApi';
import { PendingLessons } from './Learning';
import { ProcedureSuggestionsPart } from './Procedures';
import { useProcedures } from './proceduresApi';
import { ExperiencePart } from './Quality';
import { useExperience } from './qualityApi';
import { changeShape, REVIEW_PARTS, type ReviewCounts, type ReviewPart, reviewTotal, type StudioSection } from './logic';
import { QuestionsFilter, QuestionsList, ReviewQuestionsButton } from './Questions';
import { PartNav, SectionHeader, StudioCard } from './Studio';
import { type AgentProposal, type AgentSettings, type ProposalChange, type ProposalKind } from './types';

/**
 * «Por revisar» (0.14.0, modulos.md M11, inteligencia.md §6.10 y §6.11): una sola bandeja con todo lo que el agente
 * necesita de ti para mejorar, como la bandeja de un equipo de soporte: lo que propone ordenar en lo que sabe (choques,
 * repetidos, cosas en el lugar equivocado), lo que te pregunta, las reglas nuevas que esperan tu aprobación y las
 * preguntas de clientes que no supo responder. Lo más importante va primero; cada cosa se resuelve ahí mismo.
 */

/** Lo que espera tu respuesta (para el número del menú y el resumen). Null mientras carga. */
export function useReviewCounts(enabled: boolean): ReviewCounts | null {
    const { workspace } = useWorkspace();
    const questions = useAgentQuestions(workspace.id, 'pending', enabled);
    const proposals = useAgentProposals(workspace.id, 'pending', enabled);
    const lessons = useAgentLessons(workspace.id, enabled);
    const knowledge = useKnowledge(workspace.id, enabled);
    const procedures = useProcedures(workspace.id, enabled);
    const experience = useExperience(workspace.id, enabled);
    if (!questions.data && !proposals.data && !lessons.data && !knowledge.data && !procedures.data && !experience.data) return null;
    return {
        preguntas: questions.data?.counts.pending ?? 0,
        orden: proposals.data?.counts.pending ?? 0,
        reglas: lessons.data?.counts.pending ?? 0,
        vacios: knowledge.data?.gaps_open ?? 0,
        procedimientos: procedures.data?.suggestions ?? 0,
        experiencia: experience.data?.counts.pending ?? 0,
    };
}

export function ReviewSection({
    s,
    part,
    onPart,
    onGo,
    responses,
}: {
    s: AgentSettings;
    part: ReviewPart;
    onPart: (p: ReviewPart) => void;
    onGo: (section: StudioSection, part?: string) => void;
    /** «Sus respuestas» (0.32.0, antes la sección «Revisión y entrenamiento»): la revisión de cada respuesta, a lo ancho. */
    responses?: ReactNode;
}) {
    const counts = useReviewCounts(true);
    const total = counts ? reviewTotal(counts) : 0;
    return (
        <>
            <SectionHeader section="revisar">
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <ReviewQuestionsButton ask={s.learning.ask} />
                    <ReviewKnowledgeButton />
                </div>
            </SectionHeader>
            <PartNav
                section="revisar"
                parts={REVIEW_PARTS}
                value={part}
                onChange={onPart}
                counts={counts ? { todo: total, preguntas: counts.preguntas, orden: counts.orden, reglas: counts.reglas, procedimientos: counts.procedimientos ?? 0, experiencia: counts.experiencia ?? 0, vacios: counts.vacios } : {}}
            />
            {part === 'respuestas' ? (
                responses
            ) : (
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_320px]">
                <div className="igr:min-w-0 igr:space-y-6">
                    {part === 'todo' ? <Everything counts={counts} s={s} onPart={onPart} /> : null}
                    {part === 'preguntas' ? <QuestionsPart ask={s.learning.ask} /> : null}
                    {part === 'orden' ? <ProposalsPart /> : null}
                    {part === 'reglas' ? <LessonsPart /> : null}
                    {part === 'procedimientos' ? <ProcedureSuggestionsPart /> : null}
                    {part === 'experiencia' ? <ExperiencePart onGo={onGo} /> : null}
                    {part === 'vacios' ? <GapsCard open={counts?.vacios ?? 0} canManage /> : null}
                </div>
                <HowItWorks s={s} onGo={onGo} />
            </div>
            )}
        </>
    );
}

/** «Todo»: lo más importante primero (lo que choca en lo que sabe), después lo que pregunta, las reglas y lo que no supo. */
function Everything({ counts, s, onPart }: { counts: ReviewCounts | null; s: AgentSettings; onPart: (p: ReviewPart) => void }) {
    const { t } = useTranslation();
    if (counts === null) {
        return (
            <div className="igr:space-y-3">
                <Skeleton className="igr:h-40 igr:rounded-xl" />
                <Skeleton className="igr:h-40 igr:rounded-xl" />
            </div>
        );
    }
    if (reviewTotal(counts) === 0) return <AllClear />;
    return (
        <>
            {counts.orden > 0 ? (
                <Group icon={Wand2} title={t('agent.queue.groups.orden', { count: counts.orden })} onMore={() => onPart('orden')}>
                    <ProposalsList status="pending" />
                </Group>
            ) : null}
            {counts.preguntas > 0 ? (
                <Group icon={CircleHelp} title={t('agent.queue.groups.preguntas', { count: counts.preguntas })} onMore={() => onPart('preguntas')}>
                    <QuestionsList ask={s.learning.ask} status="pending" />
                </Group>
            ) : null}
            {counts.reglas > 0 ? <LessonsPart /> : null}
            {(counts.procedimientos ?? 0) > 0 ? (
                <Group icon={ListChecks} title={t('agent.queue.groups.procedimientos', { count: counts.procedimientos ?? 0 })} onMore={() => onPart('procedimientos')}>
                    <ProcedureSuggestionsPart />
                </Group>
            ) : null}
            {(counts.experiencia ?? 0) > 0 ? (
                <Group icon={MessageSquareWarning} title={t('agent.queue.groups.experiencia', { count: counts.experiencia ?? 0 })} onMore={() => onPart('experiencia')}>
                    <ExperiencePart />
                </Group>
            ) : null}
            {counts.vacios > 0 ? <GapsCard open={counts.vacios} canManage /> : null}
        </>
    );
}

function Group({ icon: Icon, title, onMore, children }: { icon: LucideIcon; title: string; onMore: () => void; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <section className="igr:space-y-3">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                    <Icon className="igr:size-4 igr:text-primary" aria-hidden />
                    {title}
                </h3>
                <Button type="button" variant="ghost" size="sm" onClick={onMore}>
                    {t('agent.queue.onlyThese')}
                    <ArrowRight aria-hidden />
                </Button>
            </div>
            {children}
        </section>
    );
}

function AllClear() {
    const { t } = useTranslation();
    return (
        <StudioCard>
            <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:py-8 igr:text-center">
                <span className="igr:flex igr:size-12 igr:items-center igr:justify-center igr:rounded-2xl igr:bg-success/12 igr:text-success" aria-hidden>
                    <PartyPopper className="igr:size-6" />
                </span>
                <p className="igr:text-section igr:font-semibold">{t('agent.queue.clearTitle')}</p>
                <p className="igr:max-w-md igr:text-support igr:text-muted-foreground">{t('agent.queue.clearHelp')}</p>
            </div>
        </StudioCard>
    );
}

function QuestionsPart({ ask }: { ask: boolean }) {
    const [status, setStatus] = useState<'pending' | 'answered'>('pending');
    return (
        <div className="igr:space-y-4">
            <QuestionsFilter value={status} onChange={setStatus} />
            <QuestionsList ask={ask} status={status} />
        </div>
    );
}

function LessonsPart() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const lessons = useAgentLessons(workspace.id);
    if (lessons.isPending) return <Skeleton className="igr:h-32 igr:rounded-xl" />;
    if (lessons.isError) return <ErrorState error={lessons.error} onRetry={() => void lessons.refetch()} />;
    const pending = lessons.data.data.filter((l) => l.status === 'pending');
    if (pending.length === 0) {
        return (
            <StudioCard>
                <p className="igr:py-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.queue.noLessons')}</p>
            </StudioCard>
        );
    }
    return <PendingLessons lessons={pending} />;
}

/* ---- Lo que propone ordenar ---- */

const KIND_ICON: Record<ProposalKind, LucideIcon> = {
    conflict: Split,
    duplicate: CopyCheck,
    move: MoveRight,
    clarify: CircleHelp,
    taught: GraduationCap,
};

function ProposalsPart() {
    const { t } = useTranslation();
    const [status, setStatus] = useState<'pending' | 'resolved'>('pending');
    return (
        <div className="igr:space-y-4">
            <SegmentedControl
                size="sm"
                label={t('agent.proposals.filter')}
                value={status}
                onChange={setStatus}
                options={[
                    { value: 'pending', label: t('agent.proposals.pendingTab') },
                    { value: 'resolved', label: t('agent.proposals.resolvedTab') },
                ]}
            />
            <ProposalsList status={status} />
        </div>
    );
}

export function ProposalsList({ status }: { status: 'pending' | 'resolved' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useAgentProposals(workspace.id, status);
    if (query.isPending) {
        return (
            <StudioCard>
                <Skeleton className="igr:h-5 igr:w-2/3" />
                <Skeleton className="igr:h-28 igr:w-full" />
            </StudioCard>
        );
    }
    if (query.isError) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    const d = query.data;
    if (d.data.length === 0) {
        return (
            <StudioCard>
                <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:py-6 igr:text-center">
                    <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft igr:text-primary" aria-hidden>
                        <Wand2 className="igr:size-5" />
                    </span>
                    <p className="igr:text-body igr:font-medium">{t(status === 'pending' ? 'agent.proposals.emptyTitle' : 'agent.proposals.resolvedEmpty')}</p>
                    {status === 'pending' ? (
                        <p className="igr:max-w-md igr:text-support igr:text-muted-foreground">
                            {d.reviewing
                                ? t('agent.proposals.reviewing')
                                : d.last_review_at
                                  ? t('agent.proposals.emptyHelp', { when: formatRelative(d.last_review_at, workspace.locale) })
                                  : t('agent.proposals.neverReviewed')}
                        </p>
                    ) : null}
                </div>
            </StudioCard>
        );
    }
    return (
        <ul className="igr:space-y-3">
            {d.data.map((p) => (status === 'pending' ? <ProposalCard key={p.id} proposal={p} /> : <ResolvedProposal key={p.id} proposal={p} />))}
        </ul>
    );
}

/** Una propuesta: qué encontró, qué necesita saber y las opciones con lo que cambiaría (antes y después). */
export function ProposalCard({ proposal: p }: { proposal: AgentProposal }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const apply = useApplyProposal(workspace.id);
    const dismiss = useDismissProposal(workspace.id);
    const [option, setOption] = useState(0);
    const Icon = KIND_ICON[p.kind];
    const chosen = p.options[option];
    const name = `proposal-${p.id}`;
    const run = () =>
        apply.mutate(
            { id: p.id, option },
            {
                onSuccess: () => toast.success(t('agent.proposals.applied')),
                // El hub dice por qué no se pudo (ya no está pendiente, algo cambió desde la revisión, el tope de la ficha…).
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <li className={cn('igr:space-y-4 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:sm:p-5', p.kind === 'conflict' && 'igr:border-warning/50')}>
            <div className="igr:flex igr:gap-3">
                <span
                    className={cn(
                        'igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg',
                        p.kind === 'conflict' ? 'igr:bg-warning/12 igr:text-warning' : 'igr:bg-brand-soft igr:text-primary',
                    )}
                    aria-hidden
                >
                    <Icon className="igr:size-4" />
                </span>
                <div className="igr:min-w-0 igr:flex-1 igr:space-y-1">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        <Badge variant={p.kind === 'conflict' ? 'warning' : 'secondary'}>{t(`agent.proposals.kinds.${p.kind}`)}</Badge>
                        {p.impact === 'high' ? <Badge variant="destructive">{t('agent.proposals.important')}</Badge> : null}
                    </div>
                    <h3 className="igr:text-body igr:font-semibold igr:break-words">{p.title}</h3>
                    {p.summary ? <p className="igr:text-support igr:text-muted-foreground igr:break-words">{p.summary}</p> : null}
                </div>
            </div>

            {p.items.length > 0 ? (
                <details className="igr:rounded-lg igr:bg-muted/40 igr:px-3 igr:py-2" open={p.kind === 'conflict'}>
                    <summary className="igr:flex igr:cursor-pointer igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground igr:select-none">
                        <Search className="igr:size-3.5" aria-hidden />
                        {t('agent.proposals.found', { count: p.items.length })}
                    </summary>
                    <ul className="igr:mt-2 igr:space-y-2">
                        {p.items.map((it) => (
                            <li key={it.ref} className="igr:rounded-md igr:border igr:bg-card igr:p-2.5">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                                    <span>{t(`agent.items.${it.type}`, { defaultValue: t('agent.items.other') })}</span>
                                    {it.label && it.type !== 'rule' && it.label !== it.text ? <span className="igr:font-medium igr:text-foreground">{it.label}</span> : null}
                                </p>
                                {it.question && it.question !== it.label ? <p className="igr:mt-1 igr:text-xs igr:font-medium">{it.question}</p> : null}
                                <p className="igr:mt-1 igr:text-support igr:whitespace-pre-line igr:break-words">{it.exists ? it.text : t('agent.proposals.gone')}</p>
                            </li>
                        ))}
                    </ul>
                </details>
            ) : null}

            {p.question ? (
                <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-brand-soft/60 igr:px-3 igr:py-2.5 igr:text-support igr:font-medium igr:text-brand-soft-foreground">
                    <CircleHelp className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                    {p.question}
                </p>
            ) : null}

            {p.options.length > 1 ? (
                <fieldset className="igr:space-y-2">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.proposals.chooseTitle')}</legend>
                    {p.options.map((o, i) => (
                        <label
                            key={i}
                            className={cn(
                                'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                option === i ? 'igr:border-primary igr:bg-brand-soft/40' : 'igr:hover:bg-accent/50',
                            )}
                        >
                            <input type="radio" name={name} checked={option === i} onChange={() => setOption(i)} className="igr:mt-0.5 igr:accent-primary" />
                            <span className="igr:min-w-0">
                                <span className="igr:block igr:text-support igr:font-medium">{o.label}</span>
                                {o.note ? <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{o.note}</span> : null}
                            </span>
                        </label>
                    ))}
                </fieldset>
            ) : chosen?.note ? (
                <p className="igr:text-support igr:text-muted-foreground">{chosen.note}</p>
            ) : null}

            {chosen && chosen.changes.length > 0 ? (
                <div className="igr:space-y-2">
                    <p className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.proposals.wouldChange', { count: chosen.changes.length })}</p>
                    {chosen.changes.map((c, i) => (
                        <ChangeRow key={`${option}-${i}`} change={c} />
                    ))}
                </div>
            ) : null}

            <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    loading={dismiss.isPending}
                    onClick={() =>
                        dismiss.mutate(p.id, {
                            onSuccess: () => toast.success(t('agent.proposals.dismissed')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    <ThumbsUp aria-hidden />
                    {t('agent.proposals.dismiss')}
                </Button>
                <Button type="button" size="sm" loading={apply.isPending} disabled={!chosen} onClick={run}>
                    <Check aria-hidden />
                    {t(p.options.length > 1 ? 'agent.proposals.applyChosen' : 'agent.proposals.apply')}
                </Button>
            </div>
        </li>
    );
}

/** Un cambio de una propuesta: dónde, cómo está y cómo quedaría. */
export function ChangeRow({ change: c }: { change: ProposalChange }) {
    const { t } = useTranslation();
    const shape = changeShape(c);
    return (
        <div className="igr:overflow-hidden igr:rounded-lg igr:border">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:bg-muted/40 igr:px-3 igr:py-1.5 igr:text-xs">
                <Badge variant={shape === 'delete' ? 'destructive' : shape === 'create' ? 'success' : 'info'}>{t(`agent.proposals.op.${shape}`)}</Badge>
                <span className="igr:text-muted-foreground">{t(`agent.items.${c.type}`, { defaultValue: t('agent.items.other') })}</span>
                {c.label && c.type !== 'rule' ? <span className="igr:min-w-0 igr:truncate igr:font-medium">{c.label}</span> : null}
            </div>
            {c.question && c.question !== c.label ? <p className="igr:px-3 igr:pt-2 igr:text-xs igr:font-medium">{c.question}</p> : null}
            {c.before !== null && shape !== 'create' ? (
                <p className="igr:flex igr:gap-2 igr:bg-destructive/5 igr:px-3 igr:py-2 igr:text-support igr:text-muted-foreground">
                    <span className="igr:font-mono igr:text-destructive" aria-hidden>
                        −
                    </span>
                    <span className="igr:sr-only">{t('agent.proposals.before')}</span>
                    <span className={cn('igr:min-w-0 igr:whitespace-pre-line igr:break-words', shape === 'delete' && 'igr:line-through igr:decoration-destructive/40')}>{c.before}</span>
                </p>
            ) : null}
            {c.after !== null && shape !== 'delete' ? (
                <p className="igr:flex igr:gap-2 igr:bg-success/8 igr:px-3 igr:py-2 igr:text-support">
                    <span className="igr:font-mono igr:text-success" aria-hidden>
                        +
                    </span>
                    <span className="igr:sr-only">{t('agent.proposals.after')}</span>
                    <span className="igr:min-w-0 igr:whitespace-pre-line igr:break-words">{c.after}</span>
                </p>
            ) : null}
        </div>
    );
}

function ResolvedProposal({ proposal: p }: { proposal: AgentProposal }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const option = p.chosen !== null ? p.options[p.chosen] : undefined;
    return (
        <li className="igr:space-y-1 igr:rounded-lg igr:border igr:bg-card igr:p-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <Badge variant={p.status === 'applied' ? 'success' : 'secondary'}>{t(`agent.proposals.status.${p.status}`)}</Badge>
                <p className="igr:min-w-0 igr:text-support igr:font-medium igr:break-words">{p.title}</p>
            </div>
            <p className="igr:text-xs igr:text-muted-foreground">
                {[option ? option.label : null, p.resolved_at ? formatDateTime(p.resolved_at, workspace.locale) : null].filter(Boolean).join(' · ')}
            </p>
        </li>
    );
}

/** Que revise ya todo lo que sabe. */
export function ReviewKnowledgeButton({ variant = 'outline' }: { variant?: 'outline' | 'default' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const review = useReviewKnowledge(workspace.id);
    const reviewing = useAgentProposals(workspace.id, 'pending').data?.reviewing ?? false;
    return (
        <Button
            type="button"
            variant={variant}
            size="sm"
            loading={review.isPending || reviewing}
            onClick={() =>
                review.mutate(undefined, {
                    onSuccess: () => toast.success(t('agent.proposals.reviewQueued')),
                    onError: (e) => toast.error(errorMessage(e, t)),
                })
            }
        >
            <Wand2 aria-hidden />
            {t(reviewing ? 'agent.proposals.reviewingShort' : 'agent.proposals.reviewNow')}
        </Button>
    );
}

/** El estado de lo que sabe (arriba de «Lo que sabe»): si está en orden, cuándo lo revisó y si hay algo para ordenar. */
export function KnowledgeHealth({ onGo }: { onGo: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const q = useAgentProposals(workspace.id, 'pending');
    if (q.isError) return null;
    if (!q.data) return <Skeleton className="igr:h-16 igr:rounded-xl" />;
    const d = q.data;
    const pending = d.counts.pending;
    const when = d.last_review_at ? formatRelative(d.last_review_at, workspace.locale) : null;
    if (d.reviewing) {
        return (
            <Callout tone="info" icon={Wand2} title={t('agent.health.reviewingTitle')}>
                {t('agent.health.reviewingBody')}
            </Callout>
        );
    }
    if (pending > 0) {
        return (
            <Callout
                tone="warning"
                icon={Split}
                title={t('agent.health.pendingTitle', { count: pending })}
                action={
                    <Button type="button" size="sm" onClick={() => onGo('revisar', 'orden')}>
                        {t('agent.health.pendingAction')}
                    </Button>
                }
            >
                {t('agent.health.pendingBody')}
            </Callout>
        );
    }
    return (
        <Callout
            tone={when ? 'success' : 'neutral'}
            title={t(when ? 'agent.health.okTitle' : 'agent.health.neverTitle')}
            action={d.changed_since_review || !when ? <ReviewKnowledgeButton /> : undefined}
        >
            {when ? t(d.changed_since_review ? 'agent.health.okChanged' : 'agent.health.okBody', { when }) : t('agent.health.neverBody')}
            {d.organize ? null : <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('agent.health.organizeOff')}</span>}
        </Callout>
    );
}

/** Cómo se entrena (a la derecha de «Por revisar»): las revisiones de cada día y cuándo fue la última. */
function HowItWorks({ s, onGo }: { s: AgentSettings; onGo: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const questions = useAgentQuestions(workspace.id, 'pending');
    const proposals = useAgentProposals(workspace.id, 'pending');
    const lastQuestions = questions.data?.last_review_at ?? null;
    const lastKnowledge = proposals.data?.last_review_at ?? null;
    const line = (on: boolean, last: string | null, key: string) =>
        !on ? t('agent.queue.off') : last ? t(`agent.queue.last.${key}`, { when: formatRelative(last, workspace.locale) }) : t(`agent.queue.never.${key}`);
    return (
        <aside className="igr:space-y-4">
            <StudioCard title={t('agent.queue.howTitle')}>
                <ul className="igr:space-y-3 igr:text-support">
                    <li>
                        <p className="igr:font-medium">{t('agent.queue.how.chats')}</p>
                        <p className="igr:text-xs igr:text-muted-foreground">{line(s.learning.ask, lastQuestions, 'chats')}</p>
                    </li>
                    <li>
                        <p className="igr:font-medium">{t('agent.queue.how.knowledge')}</p>
                        <p className="igr:text-xs igr:text-muted-foreground">{line(s.learning.organize, lastKnowledge, 'knowledge')}</p>
                    </li>
                    <li>
                        <p className="igr:font-medium">{t('agent.queue.how.team')}</p>
                        <p className="igr:text-xs igr:text-muted-foreground">{t(`agent.queue.teamMode.${s.learning.mode}`)}</p>
                    </li>
                    <li>
                        <p className="igr:font-medium">{t('agent.queue.how.check')}</p>
                        <p className="igr:text-xs igr:text-muted-foreground">{t('agent.queue.how.checkHelp')}</p>
                    </li>
                </ul>
                <Button type="button" variant="outline" size="sm" className="igr:w-full igr:justify-between" onClick={() => onGo('aprendizaje')}>
                    {t('agent.queue.changeHow')}
                    <ArrowRight aria-hidden />
                </Button>
            </StudioCard>
        </aside>
    );
}
