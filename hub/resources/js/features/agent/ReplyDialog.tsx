import { type KeyboardEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { useToasts } from '@/stores/toast';
import { ChangeList } from './ChangeRow';
import {
    type AiFix,
    checkBlocked,
    checkOutcome,
    type Correction,
    type CorrectionProblems,
    type CorrectionProposal,
    costText,
    fixOf,
    type ReplyBasis,
    testsToRun,
    useCorrection,
    useCorrectionActions,
    useReplyBasis,
} from './reply';
import { BasisList, ReplySnippet } from './ReplyBasisView';
import { ReplyGone, ReplyResult } from './ReplyResult';
import { type ChangeDrafts, editsPayload, emptyEdit, keptChanges } from './training';

/** Lo más largo que se puede escribir (`TrainAgent::TEXT_MAX`). */
const TEXT_MAX = 2000;

type Step = 'basis' | 'write' | 'review' | 'result';

/**
 * Una respuesta de la IA, sin salir del chat (0.87.0, inteligencia.md §6.25). «En qué se basó»: lo que leyó, consultó y recordaba, en
 * palabras. «Corregir»: qué debió responder, el cambio con el antes y el después, y cómo quedó, con «Deshacer». Aplicar no gasta; comprobar
 * corre las pruebas del negocio con la IA y dice antes cuántas son. Se puede cerrar mientras comprueba: al terminar lo dice.
 */
export function ReplyDialog({
    open,
    onOpenChange,
    turn,
    start,
    fix,
    customer,
    onFix,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** El turno que escribió esa respuesta. */
    turn: string;
    start: 'basis' | 'fix';
    /** Si ya está corregida, «Corregir» abre cómo quedó. */
    fix: AiFix;
    /** Quién escribe en el chat. */
    customer: string;
    onFix: (turn: string, fix: AiFix) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [step, setStep] = useState<Step>(start === 'basis' ? 'basis' : fix !== null ? 'result' : 'write');
    const [text, setText] = useState('');
    const [proposal, setProposal] = useState<CorrectionProposal | null>(null);
    const [drafts, setDrafts] = useState<ChangeDrafts>({});
    const [save, setSave] = useState(true);
    const [problems, setProblems] = useState<CorrectionProblems>({});
    const [undone, setUndone] = useState<Correction | null>(null);
    const [error, setError] = useState<{ text: string; stale: boolean } | null>(null);
    const basis = useReplyBasis(workspace.id, turn, step === 'basis' || step === 'write');
    const saved = useCorrection(workspace.id, turn, step === 'result' && undone === null);
    const correction = undone ?? saved.data?.correction ?? null;
    const actions = useCorrectionActions(workspace.id, turn);
    const applying = actions.apply.isPending;
    const box = useStepFocus(step);
    const visible = useRef(open);
    useEffect(() => {
        visible.current = open;
    }, [open]);

    const go = (next: Step) => {
        setError(null);
        setStep(next);
    };
    const close = () => {
        // Cerró sin aplicar: la propuesta no queda esperando.
        if (proposal !== null && !applying) {
            actions.dismiss.mutate(proposal.message.id);
            setProposal(null);
        }
        onOpenChange(false);
    };
    const reopen = { label: t('agentReply.told.see'), onClick: () => onOpenChange(true) };
    const failed = (e: unknown) => setError({ text: errorMessage(e, t), stale: isApiError(e) && 'changes' in e.fieldErrors });

    const propose = () => {
        setError(null);
        actions.propose.mutate(
            { text: text.trim(), after: proposal?.message.id },
            {
                onSuccess: (r) => {
                    // Cerró mientras la IA lo pensaba.
                    if (!visible.current) return actions.dismiss.mutate(r.message.id);
                    setProposal(r);
                    setDrafts({});
                    if (r.message.changes.length > 0) go('review');
                    else setText('');
                },
                onError: failed,
            },
        );
    };
    const apply = (check: boolean) => {
        if (proposal === null) return;
        const edits = editsPayload(proposal.message.changes, drafts);
        setError(null);
        actions.apply.mutate(
            { id: proposal.message.id, save_test: proposal.can_manage && save, check, ...(Object.keys(edits).length > 0 ? { edits } : {}) },
            {
                onSuccess: (r) => {
                    setProblems(r.problems);
                    setProposal(null);
                    setText('');
                    onFix(turn, fixOf(r.correction.status));
                    go('result');
                },
                onError: (e) => {
                    failed(e);
                    // Cerró sin esperar: creería que quedó.
                    if (!visible.current) useToasts.getState().push({ title: errorMessage(e, t), tone: 'error', action: reopen });
                },
            },
        );
    };
    const undo = (id: string) => {
        setError(null);
        actions.undo.mutate(id, {
            onSuccess: (r) => {
                setUndone(r.correction);
                setProblems({});
                onFix(turn, r.fix);
            },
            onError: failed,
        });
    };
    const again = () => {
        setProposal(null);
        setDrafts({});
        setProblems({});
        setUndone(null);
        setSave(true);
        go('write');
    };

    // Se cerró mientras comprobaba: al terminar lo dice, y si algo salió mal lleva de vuelta.
    const check = correction?.check ?? null;
    const running = check?.status === 'running';
    const wasRunning = useRef(false);
    useEffect(() => {
        if (wasRunning.current && !running && !visible.current && check !== null) {
            const good = checkOutcome(check) === 'good';
            useToasts.getState().push({ title: t(good ? 'agentReply.told.good' : 'agentReply.told.bad'), tone: good ? 'success' : 'error', action: { label: t('agentReply.told.see'), onClick: () => onOpenChange(true) } });
        }
        wasRunning.current = running;
    }, [running, check, t, onOpenChange]);

    const actionError = error ? (
        <Callout
            tone="danger"
            action={
                error.stale ? (
                    <Button size="sm" variant="outline" onClick={() => go('write')}>
                        {t('agentReply.review.askAgain')}
                    </Button>
                ) : undefined
            }
        >
            {error.text}
        </Callout>
    ) : null;

    return (
        <Dialog open={open} onOpenChange={(next) => (next ? onOpenChange(true) : close())}>
            <DialogContent className="igr:max-w-xl igr:max-sm:p-4" dirty={!applying && (step === 'review' || (step === 'write' && text.trim() !== ''))}>
                <div ref={box}>
                    {step === 'basis' ? <BasisStep query={basis} customer={customer} fixed={fix !== null} onClose={close} onFix={() => go(fix !== null ? 'result' : 'write')} /> : null}
                    {step === 'write' ? (
                        <WriteStep
                            basis={basis.data}
                            customer={customer}
                            asked={proposal !== null && proposal.message.changes.length === 0 ? proposal.message.text : null}
                            text={text}
                            onText={setText}
                            onSend={propose}
                            onCancel={close}
                            working={actions.propose.isPending}
                            error={error?.text}
                        />
                    ) : null}
                    {step === 'review' && proposal !== null ? (
                        <ReviewStep
                            proposal={proposal}
                            drafts={drafts}
                            onDraft={(i, patch) => setDrafts((prev) => ({ ...prev, [i]: { ...prev[i], ...patch } }))}
                            save={save}
                            onSave={setSave}
                            onBack={() => go('write')}
                            onApply={apply}
                            applying={applying ? (actions.apply.variables.check ? 'check' : 'only') : null}
                            stale={error?.stale ?? false}
                            error={actionError}
                        />
                    ) : null}
                    {step === 'result' && correction !== null ? (
                        <ReplyResult
                            correction={correction}
                            problems={problems}
                            error={actionError}
                            onUndo={() => undo(correction.id)}
                            undoing={actions.undo.isPending}
                            onCheck={() => {
                                setError(null);
                                setProblems({});
                                actions.check.mutate(correction.id, { onError: failed });
                            }}
                            checking={actions.check.isPending}
                            onAgain={again}
                            onClose={close}
                        />
                    ) : null}
                    {step === 'result' && correction === null ? saved.isSuccess ? <ReplyGone onAgain={again} onClose={close} /> : <ResultWaiting query={saved} /> : null}
                </div>
            </DialogContent>
        </Dialog>
    );
}

function ResultWaiting({ query }: { query: ReturnType<typeof useCorrection> }) {
    const { t } = useTranslation();
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('agentReply.result.titleApplied')}</DialogTitle>
            </DialogHeader>
            {blockedByError(query) ? <ErrorState error={query.error} onRetry={() => void query.refetch()} /> : <Skeleton className="igr:h-28 igr:rounded-xl" />}
        </>
    );
}

function BasisStep({ query, customer, fixed, onClose, onFix }: { query: ReturnType<typeof useReplyBasis>; customer: string; fixed: boolean; onClose: () => void; onFix: () => void }) {
    const { t } = useTranslation();
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('agentReply.basis.title')}</DialogTitle>
                <DialogDescription>{t('agentReply.basis.description')}</DialogDescription>
            </DialogHeader>
            {query.data ? (
                <div className="igr:space-y-4">
                    <ReplySnippet basis={query.data} customer={customer} />
                    <BasisList basis={query.data} />
                </div>
            ) : blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : (
                <div className="igr:space-y-3">
                    <Skeleton className="igr:h-16 igr:rounded-xl" />
                    <Skeleton className="igr:h-24 igr:rounded-xl" />
                </div>
            )}
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.close')}
                </Button>
                <Button type="button" onClick={onFix}>
                    {t(fixed ? 'agentReply.open.menuFixed' : 'agentReply.open.fix')}
                </Button>
            </DialogFooter>
        </>
    );
}

/** Qué debió responder, con sus palabras. Si la IA necesita un dato más, lo pregunta aquí mismo. */
function WriteStep({
    basis,
    customer,
    asked,
    text,
    onText,
    onSend,
    onCancel,
    working,
    error,
}: {
    basis: ReplyBasis | undefined;
    customer: string;
    /** Lo que pregunta la IA antes de proponer el cambio. */
    asked: string | null;
    text: string;
    onText: (text: string) => void;
    onSend: () => void;
    onCancel: () => void;
    working: boolean;
    error: string | undefined;
}) {
    const { t } = useTranslation();
    const [missing, setMissing] = useState(false);
    const empty = text.trim() === '';
    const send = () => {
        if (working) return;
        setMissing(empty);
        if (!empty) onSend();
    };
    const onKeyDown = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key !== 'Enter' || !(e.metaKey || e.ctrlKey) || e.nativeEvent.isComposing) return;
        e.preventDefault();
        send();
    };
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                send();
            }}
        >
            <DialogHeader>
                <DialogTitle>{t('agentReply.write.title')}</DialogTitle>
                <DialogDescription>{t(basis === undefined || basis.can_manage ? 'agentReply.write.description' : 'agentReply.write.descriptionReview')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                {basis ? <ReplySnippet basis={basis} customer={customer} /> : null}
                {basis?.fixed && asked === null ? (
                    <Callout tone="neutral" title={t('agentReply.write.fixedTitle')}>
                        {t('agentReply.write.fixedBody')}
                    </Callout>
                ) : null}
                {asked !== null ? (
                    <div role="status" className="igr:space-y-0.5">
                        <p className="igr:text-caption igr:font-medium igr:text-ai">{t('agentReply.write.asks')}</p>
                        <p className="igr:text-support igr:break-words igr:whitespace-pre-line">{asked}</p>
                    </div>
                ) : null}
                <Field key={asked === null ? 'first' : 'answer'} label={t(asked === null ? 'agentReply.write.label' : 'agentReply.write.answer')} error={missing && empty ? t('agentReply.write.missing') : error}>
                    {(field) => (
                        <Textarea
                            {...field}
                            autoFocus
                            value={text}
                            onChange={(e) => onText(e.target.value)}
                            onKeyDown={onKeyDown}
                            rows={3}
                            maxLength={TEXT_MAX}
                            readOnly={working}
                            placeholder={asked === null ? t('agentReply.write.placeholder') : undefined}
                        />
                    )}
                </Field>
                <p role="status" className="igr:text-support igr:text-muted-foreground igr:empty:hidden">
                    {working ? t('agentReply.write.working') : ''}
                </p>
            </div>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={working}>
                    {t('agentReply.write.send')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/** El cambio con el antes y el después: se corrige, se quita o se aplica. Quien no administra el agente lo manda a revisión. */
function ReviewStep({
    proposal,
    drafts,
    onDraft,
    save,
    onSave,
    onBack,
    onApply,
    applying,
    stale,
    error,
}: {
    proposal: CorrectionProposal;
    drafts: ChangeDrafts;
    onDraft: (index: number, patch: Partial<ChangeDrafts[number]>) => void;
    save: boolean;
    onSave: (save: boolean) => void;
    onBack: () => void;
    onApply: (check: boolean) => void;
    applying: 'check' | 'only' | null;
    /** Lo que tocaba cambió: queda pedirlo otra vez. */
    stale: boolean;
    error: ReactNode;
}) {
    const { t } = useTranslation();
    const { message: m, can_manage: manages, tests } = proposal;
    const problem = keptChanges(m.changes, drafts) === 0 ? 'agentReply.review.removedAll' : emptyEdit(m.changes, drafts) ? 'agentReply.review.empty' : null;
    const blocked = checkBlocked(tests, save);
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('agentReply.review.title')}</DialogTitle>
                {m.text !== '' ? <DialogDescription>{m.text}</DialogDescription> : null}
            </DialogHeader>
            <div className="igr:space-y-4">
                <ChangeList changes={m.changes} drafts={drafts} editable={applying === null && !stale} onDraft={onDraft} />
                {m.origin === 'rules' ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.train.changes.rulesHint')}</p> : null}
                {problem !== null ? (
                    <p role="alert" className="igr:text-support igr:text-destructive">
                        {t(problem)}
                    </p>
                ) : null}
                {manages ? (
                    <div className="igr:space-y-3 igr:border-t igr:pt-4">
                        <label className="igr:flex igr:items-start igr:gap-2.5">
                            <Checkbox className="igr:mt-0.5" checked={save} onChange={(e) => onSave(e.target.checked)} />
                            <span className="igr:min-w-0">
                                <span className="igr:block igr:text-support igr:font-medium">{t(tests?.own ? 'agentReply.review.testAgain' : 'agentReply.review.test')}</span>
                                <span className="igr:block igr:text-support igr:text-muted-foreground">{t('agentReply.review.testHelp')}</span>
                            </span>
                        </label>
                        <p className="igr:text-support igr:text-muted-foreground" aria-live="polite">
                            {blocked !== null || tests === null ? t(`agentReply.blocked.${blocked ?? 'none'}`) : `${costText(tests, save, t)} ${t('agentReply.review.free')}`}
                        </p>
                    </div>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('agentReply.review.sendHelp')}</p>
                )}
                {error}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" className="igr:mr-auto" onClick={onBack} disabled={applying !== null}>
                    {t('common.back')}
                </Button>
                {stale ? null : !manages || blocked !== null ? (
                    <Button type="button" onClick={() => onApply(false)} loading={applying !== null} disabled={problem !== null}>
                        {t(manages ? 'agentReply.review.apply' : 'agentReply.review.send')}
                    </Button>
                ) : (
                    <>
                        <Button type="button" variant="outline" onClick={() => onApply(false)} loading={applying === 'only'} disabled={problem !== null || applying === 'check'}>
                            {t('agentReply.review.applyOnly')}
                        </Button>
                        <Button type="button" className="igr:max-sm:w-full" onClick={() => onApply(true)} loading={applying === 'check'} disabled={problem !== null || applying === 'only'}>
                            {t('agentReply.review.applyCheck', { count: tests !== null ? testsToRun(tests, save).total : 0 })}
                        </Button>
                    </>
                )}
            </DialogFooter>
        </>
    );
}
