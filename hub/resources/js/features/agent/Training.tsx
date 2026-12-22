import { ArrowLeft, BotMessageSquare, Check, ListChecks, type LucideIcon, MessageCircleQuestion, Pencil, PenLine, Plus, Send, Undo2, X } from 'lucide-react';
import { type KeyboardEvent, type SyntheticEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Input, Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { aiUnavailableNotice } from './aiUnavailable';
import { ChangeRow } from './Review';
import { SectionHeader } from './Studio';
import {
    canSend,
    type ChangeDrafts,
    draftedChange,
    editableQuestion,
    editsPayload,
    emptyEdit,
    hasPendingChanges,
    keptChanges,
    type Training,
    type TrainingKind,
    type TrainingMessage,
    type TrainingResponse,
    trainingStartFromParams,
    useApplyTraining,
    useDismissTraining,
    useSendTraining,
    useStartTraining,
    useTraining,
    withoutStartParams,
} from './training';

/**
 * «Entrenar» (0.38.0, inteligencia.md §6.20): un chat para enseñarle y corregir al agente con IA. Empieza con «Hazme
 * preguntas» (lo que espera en «Te pregunta» y lo vacío de la ficha) o «Quiero corregir algo»; también llega aquí desde
 * «Corregir» en una respuesta de la bandeja o de «Por revisar» y desde «Responder en el chat» de «Te pregunta». Cada
 * respuesta del agente puede traer cambios con el antes y el después: se editan, se quitan y se aplican (o se mandan a
 * revisión si quien entrena no administra la bandeja).
 */
export function TrainingSection() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useTraining(workspace.id);
    const start = useStartTraining(workspace.id);
    const [params, setParams] = useSearchParams();
    const [confirmNew, setConfirmNew] = useState(false);
    // «Nueva conversación» vuelve a la elección de cómo empezar sin cerrar la actual hasta que se elige.
    const [choosing, setChoosing] = useState(false);
    const auto = useRef<string | null>(null);
    const wanted = trainingStartFromParams(params);
    const wantedKey = wanted ? `${wanted.kind}:${wanted.turn ?? wanted.question ?? ''}` : null;

    // Llegó con algo para empezar (Corregir, Responder en el chat, Hazme preguntas): empieza una vez y limpia la URL.
    useEffect(() => {
        if (!wanted || !query.data || auto.current === wantedKey) return;
        auto.current = wantedKey;
        start.mutate(wanted, {
            onError: (err) => toast.error(errorMessage(err, t)),
            onSettled: () => setParams(withoutStartParams(params), { replace: true }),
        });
    }, [wantedKey, query.data, params, setParams, start, t, wanted]);

    const begin = (kind: TrainingKind) => start.mutate({ kind }, { onSuccess: () => setChoosing(false), onError: (err) => toast.error(errorMessage(err, t)) });
    const data = query.data;
    const training = data?.data && data.data.status === 'open' ? data.data : null;

    return (
        <>
            <SectionHeader section="entrenar">
                {training && !choosing ? (
                    <Button type="button" variant="outline" size="sm" onClick={() => (hasPendingChanges(training) ? setConfirmNew(true) : setChoosing(true))} disabled={start.isPending}>
                        <Plus aria-hidden />
                        {t('agent.train.new')}
                    </Button>
                ) : null}
                {training && choosing ? (
                    <Button type="button" variant="ghost" size="sm" onClick={() => setChoosing(false)}>
                        <ArrowLeft aria-hidden />
                        {t('agent.train.back')}
                    </Button>
                ) : null}
            </SectionHeader>
            {query.isError ? <ErrorState error={query.error} onRetry={() => void query.refetch()} /> : null}
            {query.isPending || start.isPending ? <Skeleton className="igr:h-80 igr:rounded-xl" /> : null}
            {data ? <AiNotice data={data} /> : null}
            {data && (!training || choosing) && !start.isPending ? <StartPanel data={data} onStart={begin} /> : null}
            {data && training && !choosing && !start.isPending ? <TrainingChat key={training.id} data={data} training={training} /> : null}
            <ConfirmDialog
                open={confirmNew}
                onOpenChange={setConfirmNew}
                title={t('agent.train.confirmNew.title')}
                description={t('agent.train.confirmNew.body')}
                confirmLabel={t('agent.train.confirmNew.confirm')}
                onConfirm={() => {
                    setConfirmNew(false);
                    setChoosing(true);
                }}
            />
        </>
    );
}

/** Sin IA el chat sigue: ordena con reglas simples. Se dice para que revise bien dónde queda cada cosa. */
function AiNotice({ data }: { data: TrainingResponse }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    if (data.ai_available) return null;
    const notice = aiUnavailableNotice(data.ai_unavailable, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace'));
    return (
        <Callout
            tone="info"
            className="igr:mb-4"
            title={t('agent.train.noAiTitle')}
            action={
                notice.action ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${notice.action.to}`}>{t(notice.action.label)}</Link>
                    </Button>
                ) : undefined
            }
        >
            {t('agent.train.noAi')}
        </Callout>
    );
}

function StartPanel({ data, onStart }: { data: TrainingResponse; onStart: (kind: TrainingKind) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-4">
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <StartCard
                    icon={MessageCircleQuestion}
                    title={t('agent.train.start.interviewTitle')}
                    body={data.pending_questions > 0 ? t('agent.train.start.interviewPending', { count: data.pending_questions }) : t('agent.train.start.interviewBody')}
                    action={t('agent.train.start.interview')}
                    onClick={() => onStart('interview')}
                />
                <StartCard
                    icon={PenLine}
                    title={t('agent.train.start.freeTitle')}
                    body={t('agent.train.start.freeBody')}
                    action={t('agent.train.start.free')}
                    onClick={() => onStart('free')}
                />
            </div>
            <p className="igr:text-support igr:text-muted-foreground">{data.can_apply ? t('agent.train.start.howApply') : t('agent.train.start.howReview')}</p>
            <p className="igr:text-support igr:text-muted-foreground">{t('agent.train.start.fromInbox')}</p>
        </div>
    );
}

function StartCard({ icon: Icon, title, body, action, onClick }: { icon: LucideIcon; title: string; body: string; action: string; onClick: () => void }) {
    return (
        <div className="igr:flex igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
            <div className="igr:flex igr:items-center igr:gap-2.5">
                <span className="igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:bg-brand-soft igr:text-primary">
                    <Icon className="igr:size-4.5" aria-hidden />
                </span>
                <h3 className="igr:font-semibold">{title}</h3>
            </div>
            <p className="igr:flex-1 igr:text-support igr:text-muted-foreground">{body}</p>
            <Button type="button" onClick={onClick} className="igr:self-start">
                {action}
            </Button>
        </div>
    );
}

function TrainingChat({ data, training }: { data: TrainingResponse; training: Training }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const send = useSendTraining(workspace.id);
    const [text, setText] = useState('');
    const [sending, setSending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const end = useRef<HTMLLIElement>(null);
    const count = training.messages.length;

    useEffect(() => {
        end.current?.scrollIntoView({ block: 'nearest' });
    }, [count, sending]);

    const submit = (e?: SyntheticEvent) => {
        e?.preventDefault();
        if (!canSend(text, data.text_max, send.isPending)) return;
        const body = text.trim();
        setSending(body);
        setError(null);
        setText('');
        send.mutate(
            { id: training.id, text: body },
            {
                onError: (err) => {
                    setText(body);
                    setError(errorMessage(err, t));
                },
                onSettled: () => setSending(null),
            },
        );
    };
    const onKey = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
            e.preventDefault();
            submit();
        }
    };

    return (
        <div className="igr:space-y-3">
            <ContextBanner training={training} />
            <ol
                className="igr:flex igr:min-h-72 igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-muted/40 igr:p-3 igr:sm:p-4 igr:lg:max-h-[62vh] igr:lg:overflow-y-auto"
                aria-live="polite"
                aria-label={t('agent.train.conversation')}
            >
                {training.messages.map((m) => (m.role === 'owner' ? <OwnerBubble key={m.id} text={m.text} /> : <AgentBubble key={m.id} message={m} canApply={data.can_apply} />))}
                {sending !== null ? <OwnerBubble text={sending} /> : null}
                {send.isPending ? (
                    <li className="igr:flex igr:items-center igr:gap-1 igr:self-start igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2.5">
                        <span className="igr:sr-only">{t('agent.train.thinking')}</span>
                        {[0, 150, 300].map((delay) => (
                            <span
                                key={delay}
                                aria-hidden
                                className="igr:size-1.5 igr:animate-bounce igr:rounded-full igr:bg-muted-foreground/60 igr:motion-reduce:animate-none"
                                style={{ animationDelay: `${delay}ms` }}
                            />
                        ))}
                    </li>
                ) : null}
                <li ref={end} aria-hidden className="igr:h-px" />
            </ol>
            <form onSubmit={submit} className="igr:space-y-1.5">
                <div className="igr:flex igr:items-end igr:gap-2">
                    <Textarea
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        onKeyDown={onKey}
                        rows={2}
                        maxLength={data.text_max}
                        placeholder={t('agent.train.placeholder')}
                        aria-label={t('agent.train.placeholder')}
                        className="igr:min-h-14 igr:flex-1 igr:resize-y"
                    />
                    <Button type="submit" disabled={!canSend(text, data.text_max, send.isPending)} aria-label={t('agent.train.send')}>
                        <Send aria-hidden />
                        <span className="igr:max-sm:hidden">{t('agent.train.send')}</span>
                    </Button>
                </div>
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-xs igr:text-muted-foreground">
                    <span>{error ? <span className="igr:text-destructive">{error}</span> : t('agent.train.enterHint')}</span>
                    <span className={cn('igr:tabular-nums', text.length > data.text_max * 0.9 && 'igr:text-warning')}>
                        {text.length}/{data.text_max}
                    </span>
                </div>
            </form>
        </div>
    );
}

/** Al corregir una respuesta: qué escribió el cliente y qué respondió el agente (sin datos de la persona). */
function ContextBanner({ training }: { training: Training }) {
    const { t } = useTranslation();
    const c = training.context;
    if (c.kind !== 'turn' || (!c.customer && !c.reply)) return null;
    return (
        <div className="igr:space-y-2 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:text-support">
            <p className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.train.context.title')}</p>
            {c.customer ? (
                <p>
                    <span className="igr:font-medium">{t('agent.train.context.customer')}</span> <span className="igr:whitespace-pre-line">{c.customer}</span>
                </p>
            ) : null}
            {c.reply ? (
                <p>
                    <span className="igr:font-medium">{t('agent.train.context.reply')}</span> <span className="igr:whitespace-pre-line">{c.reply}</span>
                </p>
            ) : null}
        </div>
    );
}

function OwnerBubble({ text }: { text: string }) {
    return <li className="igr:max-w-[85%] igr:self-end igr:rounded-2xl igr:rounded-br-md igr:bg-primary igr:px-3 igr:py-2 igr:text-[13px] igr:whitespace-pre-wrap igr:text-primary-foreground">{text}</li>;
}

function AgentBubble({ message: m, canApply }: { message: TrainingMessage; canApply: boolean }) {
    const { t } = useTranslation();
    return (
        <li className="igr:flex igr:max-w-[92%] igr:flex-col igr:gap-2 igr:self-start igr:sm:max-w-[85%]">
            <div className="igr:flex igr:items-start igr:gap-2">
                <span className="igr:mt-0.5 igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-primary" aria-hidden>
                    <BotMessageSquare className="igr:size-4" />
                </span>
                <div className="igr:min-w-0 igr:rounded-2xl igr:rounded-tl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:text-[13px] igr:whitespace-pre-wrap">
                    <span className="igr:sr-only">{t('agent.train.agentSays')}</span>
                    {m.text}
                </div>
            </div>
            {m.changes.length > 0 ? <ChangesCard message={m} canApply={canApply} /> : null}
        </li>
    );
}

const STATUS_BADGE: Record<string, 'success' | 'info' | 'secondary' | 'warning'> = { applied: 'success', sent: 'info', dismissed: 'secondary', stale: 'warning' };

/** Los cambios que propone: antes y después, editar o quitar cada uno, y aplicar o descartar todo. */
function ChangesCard({ message: m, canApply }: { message: TrainingMessage; canApply: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const apply = useApplyTraining(workspace.id);
    const dismiss = useDismissTraining(workspace.id);
    const [drafts, setDrafts] = useState<ChangeDrafts>({});
    const [editing, setEditing] = useState<number | null>(null);
    const pending = m.change_status === 'pending';
    const kept = keptChanges(m.changes, drafts);
    const busy = apply.isPending || dismiss.isPending;
    const setDraft = (i: number, patch: Partial<ChangeDrafts[number]>) => setDrafts((prev) => ({ ...prev, [i]: { ...prev[i], ...patch } }));

    const doApply = () =>
        apply.mutate(
            { id: m.id, edits: editsPayload(m.changes, drafts) },
            {
                onSuccess: (res) => toast.success(res.data.change_status === 'sent' ? t('agent.train.sentToast') : t('agent.train.appliedToast')),
                onError: (err) => toast.error(errorMessage(err, t)),
            },
        );

    return (
        <div className="igr:ml-9 igr:space-y-2 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:shadow-xs">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <ListChecks className="igr:size-4 igr:text-primary" aria-hidden />
                <p className="igr:text-support igr:font-medium">{pending ? t('agent.train.changes.title', { count: m.changes.length }) : t('agent.train.changes.done')}</p>
                {m.change_status && !pending ? <Badge variant={STATUS_BADGE[m.change_status] ?? 'secondary'}>{t(`agent.train.status.${m.change_status}`)}</Badge> : null}
                {m.origin === 'rules' && pending ? <Badge variant="outline">{t('agent.train.changes.rules')}</Badge> : null}
            </div>
            <ul className="igr:space-y-2">
                {m.changes.map((c, i) => {
                    const d = drafts[i];
                    const skipped = Boolean(d?.skip);
                    return (
                        <li key={i} className={cn('igr:space-y-1.5', skipped && 'igr:opacity-50')}>
                            <ChangeRow change={draftedChange(c, d)} />
                            {pending && editing === i && !skipped ? (
                                <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/40 igr:p-2">
                                    {editableQuestion(c) ? (
                                        <Input
                                            value={d?.question ?? c.question ?? ''}
                                            onChange={(e) => setDraft(i, { question: e.target.value })}
                                            maxLength={500}
                                            aria-label={t('agent.train.changes.question')}
                                            placeholder={t('agent.train.changes.question')}
                                        />
                                    ) : null}
                                    {c.after !== null ? (
                                        <Textarea
                                            value={d?.text ?? c.after}
                                            onChange={(e) => setDraft(i, { text: e.target.value })}
                                            rows={3}
                                            maxLength={5000}
                                            aria-label={t('agent.train.changes.text')}
                                        />
                                    ) : null}
                                    <Button type="button" size="sm" variant="outline" onClick={() => setEditing(null)}>
                                        <Check aria-hidden />
                                        {t('agent.train.changes.doneEditing')}
                                    </Button>
                                </div>
                            ) : null}
                            {pending ? (
                                <div className="igr:flex igr:flex-wrap igr:gap-1">
                                    {!skipped && c.after !== null && editing !== i ? (
                                        <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(i)}>
                                            <Pencil aria-hidden />
                                            {t('agent.train.changes.edit')}
                                        </Button>
                                    ) : null}
                                    {m.changes.length > 1 ? (
                                        <Button type="button" size="sm" variant="ghost" onClick={() => setDraft(i, { skip: !skipped })}>
                                            {skipped ? <Undo2 aria-hidden /> : <X aria-hidden />}
                                            {skipped ? t('agent.train.changes.keep') : t('agent.train.changes.skip')}
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {pending && m.origin === 'rules' ? <p className="igr:text-xs igr:text-muted-foreground">{t('agent.train.changes.rulesHint')}</p> : null}
            {pending ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:pt-2">
                    <Button type="button" size="sm" onClick={doApply} disabled={busy || kept === 0 || emptyEdit(m.changes, drafts)}>
                        <Check aria-hidden />
                        {canApply ? t('agent.train.apply', { count: kept }) : t('agent.train.sendReview')}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" onClick={() => dismiss.mutate(m.id, { onError: (err) => toast.error(errorMessage(err, t)) })} disabled={busy}>
                        {t('agent.train.dismiss')}
                    </Button>
                    {!canApply ? <span className="igr:text-xs igr:text-muted-foreground">{t('agent.train.reviewHint')}</span> : null}
                </div>
            ) : m.change_status ? (
                <p className="igr:text-xs igr:text-muted-foreground">{t(`agent.train.statusHint.${m.change_status}`)}</p>
            ) : null}
        </div>
    );
}
