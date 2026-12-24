import { FileText, Loader2, MessageCircleQuestion, MessageSquareText, Send, ShieldQuestion, UserRoundCheck, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Chip } from '@/components/ui/chip';
import { CopyButton } from '@/components/ui/copy-field';
import { HelpTip } from '@/components/ui/help-tip';
import { Checkbox, Textarea } from '@/components/ui/input';
import { useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import { sendToComposer } from './chatBus';
import { signalTyping } from './chatPresence';
import { sendsOnKey } from './lib';
import { isGuest } from './mentions/guest';
import { useChatPrefs } from './prefs';
import { approvalWords } from './approval';
import { ApprovalCard, DoingLine } from './ApprovalCard';
import { ACTION, keepFocus, nameOf, nextToAnswer, QuestionFrame, QuestionHead } from './QuestionFrame';
import { ANSWER_MAX, answerDraft, dropAnswer, keepAnswer, looksPersonal, type LostAnswer, lostAnswers, questionsOf, useQuestionDrafts, useWantedAnswer, wantAnswer, waysToWrite } from './teamQuestion';
import { useAnswerQuestion } from './teamQuestionApi';
import type { AiQuestion, ConversationDetail, ConversationSummary } from './types';
import { putInComposer } from './unsent';

/*
 * La IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): la tarjeta sobre el editor, y la marca y el filtro de
 * la lista. La lógica está en `teamQuestion.ts`.
 */

/**
 * Lo que pide el chat: contestarle a la IA o autorizar lo que quiere hacer (de a una, la más antigua primero), enviar una respuesta que
 * ella no pudo dar o recuperar lo que se estaba escribiendo cuando otra persona contestó.
 *
 * En el celular, mientras se escribe aquí el editor del chat se esconde (`igr:peer/question` en `ChatPane`): con el teclado abierto cabe la
 * tarjeta entera y no hay dos cajas donde escribir.
 */
export function TeamQuestionCard({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { asks, doing, telling, ready } = questionsOf(c);
    const lost = lostAnswers(useQuestionDrafts((s) => s.drafts), c);
    const box = useRef<HTMLElement>(null);
    // Al abrirse el teclado del celular, la tarjeta completa queda a la vista: la pregunta arriba y sus botones abajo.
    useEffect(() => {
        const view = window.visualViewport;
        if (!view) return undefined;
        const show = () => {
            if (box.current?.contains(document.activeElement)) box.current.scrollIntoView({ block: 'nearest' });
        };
        view.addEventListener('resize', show);
        return () => view.removeEventListener('resize', show);
    }, []);
    const first = asks[0];
    return (
        <>
            {/* Siempre está, aunque no haya preguntas: así el lector de pantalla dice la que llega con el chat abierto. */}
            <span role="status" className="igr:sr-only">
                {first === undefined ? '' : `${t(first.approval ? approvalWords(first.approval, 'title') : 'inbox.question.title')}: ${first.question}`}
            </span>
            {first === undefined && doing.length === 0 && ready.length === 0 && telling.length === 0 && lost.length === 0 ? null : (
                <section
                    ref={box}
                    aria-label={t('inbox.question.regionLabel')}
                    className="igr:peer/question igr:max-h-[75dvh] igr:shrink-0 igr:space-y-2 igr:overflow-y-auto igr:border-t igr:bg-card igr:px-3 igr:py-3 igr:md:px-4"
                >
                    {lost.map((answer) => (
                        <Lost key={answer.id} c={c} answer={answer} />
                    ))}
                    {doing.map((q) => (q.approval ? <DoingLine key={q.id} approval={q.approval} /> : null))}
                    {first === undefined ? null : first.approval ? (
                        <ApprovalCard key={first.id} c={c} q={first} approval={first.approval} total={asks.length} />
                    ) : (
                        <Asking key={first.id} c={c} q={first} total={asks.length} />
                    )}
                    {ready.map((q) => (
                        <Ready key={q.id} c={c} q={q} />
                    ))}
                    {first === undefined && doing.length === 0 && ready.length === 0 && telling[0] !== undefined ? <Telling c={c} approval={telling[0].approval !== undefined} /> : null}
                </section>
            )}
        </>
    );
}

function Asking({ c, q, total }: { c: ConversationDetail; q: AiQuestion; total: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const teaches = useCan('manageInbox');
    const enterSends = useChatPrefs((s) => s.enterSends);
    const draft = answerDraft(useQuestionDrafts((s) => s.drafts), q);
    const wanted = useWantedAnswer((s) => s.chat === c.id && s.after !== q.id);
    const answer = useAnswerQuestion(workspace.id, c.id);
    const { take } = useConversationActions(workspace.id, c.id);
    const field = useRef<HTMLTextAreaElement>(null);
    const touch = useMedia('(pointer: coarse)');
    const name = nameOf(c);
    const text = draft.text.trim();
    const busy = draft.sending;

    // «Responder» en el aviso del celular, o la siguiente después de contestar una: el cursor va directo a la respuesta.
    useEffect(() => {
        if (!wanted) return;
        wantAnswer(null);
        field.current?.focus({ preventScroll: true });
        field.current?.closest('section')?.scrollIntoView({ block: 'nearest' });
    }, [wanted]);

    // Con promesas y no con los avisos de la consulta: la tarjeta se va apenas el chat dice que ya la contestaron.
    const send = async () => {
        if (text === '' || busy) return;
        const next = nextToAnswer(field.current, c.id, q.id);
        keepAnswer(c.id, q, { sending: true });
        try {
            const chat = await answer.mutateAsync({ question: q.id, answer: text, remember: draft.remember });
            const now = chat.ai_questions?.find((x) => x.id === q.id);
            dropAnswer(q.id);
            next(chat);
            if (now?.state === 'ready') toast.info(t('inbox.question.ready.kept'), t('inbox.question.ready.keptHelp'));
            else toast.success(name === null ? t('inbox.question.sentNoName') : t('inbox.question.sent', { name }), draft.remember && now ? t(learnedKey(now, text)) : undefined);
        } catch (e) {
            keepAnswer(c.id, q, { sending: false });
            // Llegó tarde: la tarjeta dice quién contestó y qué, y deja lo escrito a la mano.
            if (!isApiError(e) || e.status !== 409) toast.error(errorMessage(e, t));
        }
    };
    const takeChat = async () => {
        keepAnswer(c.id, q, { sending: true });
        try {
            await take.mutateAsync();
            if (text === '' || putInComposer(c.id, text)) dropAnswer(q.id);
        } catch (e) {
            toast.error(errorMessage(e, t));
        } finally {
            if (useQuestionDrafts.getState().drafts[q.id]) keepAnswer(c.id, q, { sending: false });
        }
    };
    const pick = (option: string) => {
        const before = draft.text;
        keepAnswer(c.id, q, { text: option });
        if (before.trim() !== '' && !q.options.includes(before)) toast.undo(t('inbox.composer.suggestedOver'), t('inbox.undo.action'), () => keepAnswer(c.id, q, { text: before }));
        // Con el dedo no: se abriría el teclado y no hay nada más que escribir.
        if (!touch) field.current?.focus();
    };

    return (
        <QuestionFrame
            foot={
                <>
                    <Textarea
                        ref={field}
                        rows={1}
                        maxLength={ANSWER_MAX}
                        aria-label={t('inbox.question.label')}
                        aria-describedby={`igr-question-${q.id}`}
                        placeholder={name === null ? t('inbox.question.placeholderNoName') : t('inbox.question.placeholder', { name })}
                        value={draft.text}
                        readOnly={busy}
                        className="igr:max-h-32 igr:min-h-9 igr:resize-none igr:py-1.5 igr:[field-sizing:content] igr:pointer-coarse:min-h-10"
                        onChange={(e) => {
                            keepAnswer(c.id, q, { text: e.target.value });
                            signalTyping(c.id);
                        }}
                        onKeyDown={(e) => {
                            if (sendsOnKey({ ...e, isComposing: e.nativeEvent.isComposing }, enterSends)) {
                                e.preventDefault();
                                void send();
                            } else if (e.key === 'Escape' && !e.nativeEvent.isComposing) {
                                // Como en el editor: el foco vuelve a su chat en la lista y sirven los atajos.
                                e.preventDefault();
                                e.currentTarget.blur();
                                document.getElementById(`chat-row-${c.id}`)?.focus();
                            }
                        }}
                    />
                    <div className="igr:mt-1 igr:flex igr:items-center igr:gap-1.5">
                        <label className="igr:flex igr:min-h-8 igr:cursor-pointer igr:items-center igr:gap-2 igr:text-support igr:text-foreground igr:pointer-coarse:min-h-10">
                            <Checkbox checked={draft.remember} disabled={busy} onMouseDown={keepFocus} onChange={(e) => keepAnswer(c.id, q, { remember: e.target.checked })} />
                            {t('inbox.question.remember')}
                        </label>
                        <HelpTip label={t('inbox.question.rememberHelpLabel')} content={t(teaches ? 'inbox.question.rememberHelp' : 'inbox.question.rememberHelpAgent')} />
                    </div>
                    <div className="igr:mt-1 igr:flex igr:flex-wrap igr:gap-1.5">
                        <Button size="sm" className={ACTION} loading={answer.isPending} disabled={text === '' || busy} onMouseDown={keepFocus} onClick={() => void send()}>
                            <Send aria-hidden />
                            {t('inbox.question.send')}
                        </Button>
                        {isGuest(c) ? null : (
                            <Button size="sm" variant="ghost" className={ACTION} loading={take.isPending} disabled={busy} onMouseDown={keepFocus} onClick={() => void takeChat()}>
                                <UserRoundCheck aria-hidden />
                                {t('inbox.question.take')}
                            </Button>
                        )}
                    </div>
                </>
            }
        >
            <QuestionHead q={q} total={total} icon={MessageCircleQuestion} title={t('inbox.question.title')} />
            <p id={`igr-question-${q.id}`} className="igr:mt-1 igr:text-body igr:font-semibold igr:break-words igr:text-foreground">
                {q.question}
            </p>
            {q.context ? <p className="igr:mt-0.5 igr:text-support igr:break-words igr:text-muted-foreground">{q.context}</p> : null}
            {q.options.length > 0 ? (
                <div role="group" aria-label={t('inbox.question.options')} className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                    {q.options.map((option) => (
                        <Button
                            key={option}
                            size="sm"
                            variant="outline"
                            aria-pressed={draft.text === option}
                            disabled={busy}
                            className={cn('igr:h-auto igr:min-h-8 igr:max-w-full igr:py-1 igr:text-left igr:whitespace-normal igr:pointer-coarse:min-h-10', draft.text === option && 'igr:border-primary/35 igr:bg-brand-soft igr:text-brand-soft-foreground')}
                            onMouseDown={keepFocus}
                            onClick={() => pick(option)}
                        >
                            {option}
                        </Button>
                    ))}
                </div>
            ) : null}
        </QuestionFrame>
    );
}

/** Qué pasó con «Que lo recuerde para otros clientes». */
function learnedKey(q: AiQuestion, answer: string): string {
    if (q.learned === 'saved') return 'inbox.question.sentSaved';
    if (q.learned === 'proposed') return 'inbox.question.sentProposed';
    return looksPersonal(`${q.question} ${answer}`) ? 'inbox.question.sentPersonal' : 'inbox.question.sentNotSaved';
}

/** Ya hay respuesta y la IA no se la pudo dar: qué es, por qué y cómo enviársela. */
function Ready({ c, q }: { c: ConversationDetail; q: AiQuestion }) {
    const { t } = useTranslation();
    const name = nameOf(c);
    const way = waysToWrite(c);
    // De lo que se autorizó o se negó (0.90.0) se le cuenta cómo quedó o el motivo, si lo hubo.
    const { approval } = q;
    const answer = approval?.decision === 'denied' ? (approval.why ?? '') : (q.answer ?? '');
    const title = approval ? (approval.decision === 'denied' ? 'inbox.approval.ready.denied' : approvalWords(approval, 'ready.allowed')) : 'inbox.question.ready.title';
    const by = approval ? 'inbox.approval.ready.by' : 'inbox.question.ready.by';
    const why = q.reason === 'window' ? (c.channel === 'whatsapp' ? 'window' : 'windowOther') : q.reason;
    const whyKey = approval && (why === 'ai' || why === 'taken') ? `inbox.approval.ready.why.${why}` : `inbox.question.ready.why.${why}`;
    const wanted = useWantedAnswer((s) => s.chat === c.id);
    const box = useRef<HTMLDivElement>(null);
    // El aviso decía que preguntaba algo y ya lo contestaron: se ve en qué quedó.
    useEffect(() => {
        if (!wanted) return;
        wantAnswer(null);
        box.current?.focus({ preventScroll: true });
        box.current?.scrollIntoView({ block: 'nearest' });
    }, [wanted]);
    return (
        <QuestionFrame>
            <div ref={box} tabIndex={-1} className="igr:outline-none">
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-foreground">
                    <MessageCircleQuestion className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    {name === null ? t(`${title}NoName`) : t(title, { name })}
                </p>
                <p className="igr:mt-1 igr:text-support igr:break-words igr:text-muted-foreground">{q.question}</p>
                {answer !== '' ? <p className="igr:mt-0.5 igr:max-h-32 igr:overflow-y-auto igr:text-body igr:font-semibold igr:break-words igr:whitespace-pre-wrap igr:text-foreground">{answer}</p> : null}
                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                    {[q.answered_by ? `${t(by, { name: q.answered_by })}.` : null, why ? t(whyKey) : null].filter(Boolean).join(' ')}
                </p>
                <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                    {way === 'template' ? (
                        <Button size="sm" className={ACTION} onClick={() => void sendToComposer(c.id, 'template')}>
                            <FileText aria-hidden />
                            {t('inbox.question.ready.template')}
                        </Button>
                    ) : way === 'message' && answer === '' ? (
                        <Button size="sm" className={ACTION} onClick={() => void sendToComposer(c.id, 'reply')}>
                            <MessageSquareText aria-hidden />
                            {t('inbox.approval.ready.write')}
                        </Button>
                    ) : way === 'message' ? (
                        <Button size="sm" className={ACTION} onClick={() => putInComposer(c.id, answer) || toast.info(t('inbox.unsent.noteFirst'))}>
                            <MessageSquareText aria-hidden />
                            {t('inbox.question.ready.toMessage')}
                        </Button>
                    ) : null}
                    {way === 'message' || answer === '' ? null : (
                        <CopyButton size="sm" className={ACTION} value={answer}>
                            {t('inbox.question.ready.copy')}
                        </CopyButton>
                    )}
                </div>
            </div>
        </QuestionFrame>
    );
}

function Telling({ c, approval }: { c: ConversationDetail; approval: boolean }) {
    const { t } = useTranslation();
    const name = nameOf(c);
    const key = approval ? 'inbox.approval.telling' : 'inbox.question.telling';
    return (
        <p role="status" className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:text-muted-foreground">
            <Loader2 className="igr:size-3.5 igr:shrink-0 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden />
            {name === null ? t(`${key}NoName`) : t(key, { name })}
        </p>
    );
}

/** Lo que se estaba escribiendo cuando la pregunta dejó de esperar: quién contestó y qué hacer con lo escrito. */
function Lost({ c, answer }: { c: ConversationDetail; answer: LostAnswer }) {
    const { t } = useTranslation();
    const { by, said, text } = answer;
    const title = said === null ? t('inbox.question.lost.gone') : by === null ? t('inbox.question.lost.team', { said }) : t('inbox.question.lost.by', { name: by, said });
    const toMessage = () => {
        if (putInComposer(c.id, text.trim())) dropAnswer(answer.id);
        else toast.info(t('inbox.unsent.noteFirst'));
    };
    return (
        <div role="status" className="igr:rounded-xl igr:border igr:border-border igr:bg-muted/50 igr:p-3">
            <p className="igr:text-support igr:font-medium igr:break-words igr:text-foreground">{title}</p>
            <p className="igr:mt-0.5 igr:line-clamp-3 igr:text-support igr:break-words igr:text-muted-foreground">{t('inbox.question.lost.yours', { text: text.trim() })}</p>
            <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                {waysToWrite(c) === 'message' ? (
                    <Button size="sm" variant="outline" className={ACTION} onClick={toMessage}>
                        <MessageSquareText aria-hidden />
                        {t('inbox.question.lost.toMessage')}
                    </Button>
                ) : (
                    <CopyButton size="sm" className={ACTION} value={text.trim()}>
                        {t('inbox.question.lost.copy')}
                    </CopyButton>
                )}
                <Button size="sm" variant="ghost" className={ACTION} onClick={() => dropAnswer(answer.id)}>
                    <X aria-hidden />
                    {t('inbox.question.lost.drop')}
                </Button>
            </div>
        </div>
    );
}

/** La marca de la lista: la IA pregunta algo, pide permiso para hacerlo (0.90.0) o ya hay respuesta y falta enviarla. Sin recuadro, como «Necesita a una persona». */
export function QuestionRowMark({ c }: { c: Pick<ConversationSummary, 'ai_question'> }) {
    const { t } = useTranslation();
    if (!c.ai_question) return null;
    const key = c.ai_question.state === 'ready' ? 'inbox.question.rowReady' : c.ai_question.kind === 'approval' ? 'inbox.approval.row' : 'inbox.question.row';
    const Icon = key === 'inbox.approval.row' ? ShieldQuestion : MessageCircleQuestion;
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-warning" title={t(`${key}Help`)}>
            <Icon className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
            {t(key)}
        </span>
    );
}

/** El filtro «Te preguntan»: se ve si hay alguna esperando (o si ya está puesto). */
export function QuestionFilterChip({ active, count, onChange }: { active: boolean; count: number; onChange: (active: boolean) => void }) {
    const { t } = useTranslation();
    if (!active && count === 0) return null;
    return (
        <Chip pressed={active} icon={MessageCircleQuestion} count={count > 0 ? count : undefined} onClick={() => onChange(!active)} className={cn(!active && 'igr:border-warning-line')}>
            {t('inbox.question.filter')}
        </Chip>
    );
}
