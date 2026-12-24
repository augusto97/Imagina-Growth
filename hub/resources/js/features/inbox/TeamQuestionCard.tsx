import { FileText, Loader2, MessageCircleQuestion, MessageSquareText, Send, UserRoundCheck, X } from 'lucide-react';
import { type MouseEvent, type ReactNode, useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Chip } from '@/components/ui/chip';
import { CopyButton } from '@/components/ui/copy-field';
import { HelpTip } from '@/components/ui/help-tip';
import { Checkbox, Textarea } from '@/components/ui/input';
import { useMedia } from '@/hooks/useMedia';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import { shortName } from './chatActions';
import { sendToComposer } from './chatBus';
import { signalTyping } from './chatPresence';
import { sendsOnKey } from './lib';
import { isGuest } from './mentions/guest';
import { useChatPrefs } from './prefs';
import { ANSWER_MAX, answerDraft, dropAnswer, keepAnswer, looksPersonal, type LostAnswer, lostAnswers, questionsOf, useQuestionDrafts, useWantedAnswer, waitText, wantAnswer, waysToWrite } from './teamQuestion';
import { useAnswerQuestion } from './teamQuestionApi';
import type { AiQuestion, ConversationDetail, ConversationSummary } from './types';
import { putInComposer } from './unsent';

/*
 * La IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): la tarjeta sobre el editor, y la marca y el filtro de
 * la lista. La lógica está en `teamQuestion.ts`.
 */

/** Tocar un botón de la tarjeta no le quita el cursor a la respuesta: en el celular se cerraría el teclado y los botones se moverían. */
const keepFocus = (e: MouseEvent) => e.preventDefault();

const ACTION = 'igr:pointer-coarse:h-10';

/**
 * Lo que pide el chat: contestarle a la IA (una pregunta a la vez, la más antigua primero), enviar una respuesta que ella no pudo dar
 * o recuperar lo que se estaba escribiendo cuando otra persona contestó.
 *
 * En el celular, mientras se escribe aquí el editor del chat se esconde (`igr:peer/question` en `ChatPane`): con el teclado abierto cabe la
 * tarjeta entera y no hay dos cajas donde escribir.
 */
export function TeamQuestionCard({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { asks, telling, ready } = questionsOf(c);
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
                {first === undefined ? '' : `${t('inbox.question.title')}: ${first.question}`}
            </span>
            {first === undefined && ready.length === 0 && telling.length === 0 && lost.length === 0 ? null : (
                <section
                    ref={box}
                    aria-label={t('inbox.question.regionLabel')}
                    className="igr:peer/question igr:max-h-[75dvh] igr:shrink-0 igr:space-y-2 igr:overflow-y-auto igr:border-t igr:bg-card igr:px-3 igr:py-3 igr:md:px-4"
                >
                    {lost.map((answer) => (
                        <Lost key={answer.id} c={c} answer={answer} />
                    ))}
                    {first !== undefined ? <Asking key={first.id} c={c} q={first} total={asks.length} /> : null}
                    {ready.map((q) => (
                        <Ready key={q.id} c={c} q={q} />
                    ))}
                    {first === undefined && ready.length === 0 && telling.length > 0 ? <Telling c={c} /> : null}
                </section>
            )}
        </>
    );
}

/**
 * El recuadro. Si no cabe, se desplaza lo que se lee; lo que se toca (`foot`: el campo y sus botones) queda siempre a la vista, también en
 * los celulares donde el teclado le quita alto a la página (390 × 508, 360 × 420).
 */
function Frame({ children, foot }: { children: ReactNode; foot?: ReactNode }) {
    return (
        <div className="igr:flex igr:max-h-[max(60dvh,min(calc(100dvh_-_9rem),22rem))] igr:flex-col igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft">
            <div className={cn('igr:min-h-0 igr:overflow-y-auto igr:overscroll-contain igr:px-3 igr:pt-3', foot ? 'igr:pb-1' : 'igr:pb-3')}>{children}</div>
            {foot ? <div className="igr:shrink-0 igr:px-3 igr:pt-1 igr:pb-3">{foot}</div> : null}
        </div>
    );
}

/** El nombre corto de quien espera la respuesta; null si no se sabe. */
const nameOf = (c: ConversationDetail) => shortName(c.contact?.name);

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
    const until = waitText(q.due_at, workspace.locale, workspace.timezone, useNow(), t);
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
        const card = field.current?.closest('section') ?? null;
        const inside = card?.contains(document.activeElement) ?? false;
        keepAnswer(c.id, q, { sending: true });
        try {
            const chat = await answer.mutateAsync({ question: q.id, answer: text, remember: draft.remember });
            const now = chat.ai_questions?.find((x) => x.id === q.id);
            dropAnswer(q.id);
            // Si espera otra, el cursor pasa a ella; si no, a su chat en la lista, como con Escape. Quien ya se fue a otra parte sigue ahí.
            if (inside && (document.activeElement === document.body || card?.contains(document.activeElement))) {
                if (questionsOf(chat).asks.length > 0) wantAnswer(c.id, q.id);
                else document.getElementById(`chat-row-${c.id}`)?.focus({ preventScroll: true });
            }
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
        <Frame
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
            <p className="igr:flex igr:items-center igr:gap-x-1.5 igr:text-caption igr:font-medium igr:text-foreground">
                <MessageCircleQuestion className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                <span className="igr:shrink-0">{t('inbox.question.title')}</span>
                {until !== '' ? (
                    <>
                        <span aria-hidden>·</span>
                        <span className="igr:min-w-0 igr:tabular-nums">{until}</span>
                    </>
                ) : null}
                {total > 1 ? <span className="igr:ml-auto igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{t('inbox.question.position', { n: 1, total })}</span> : null}
            </p>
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
        </Frame>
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
    const answer = q.answer ?? '';
    const why = q.reason === 'window' ? (c.channel === 'whatsapp' ? 'window' : 'windowOther') : q.reason;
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
        <Frame>
            <div ref={box} tabIndex={-1} className="igr:outline-none">
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-foreground">
                    <MessageCircleQuestion className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    {name === null ? t('inbox.question.ready.titleNoName') : t('inbox.question.ready.title', { name })}
                </p>
                <p className="igr:mt-1 igr:text-support igr:break-words igr:text-muted-foreground">{q.question}</p>
                <p className="igr:mt-0.5 igr:max-h-32 igr:overflow-y-auto igr:text-body igr:font-semibold igr:break-words igr:whitespace-pre-wrap igr:text-foreground">{answer}</p>
                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                    {[q.answered_by ? `${t('inbox.question.ready.by', { name: q.answered_by })}.` : null, why ? t(`inbox.question.ready.why.${why}`) : null].filter(Boolean).join(' ')}
                </p>
                <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                    {way === 'template' ? (
                        <Button size="sm" className={ACTION} onClick={() => void sendToComposer(c.id, 'template')}>
                            <FileText aria-hidden />
                            {t('inbox.question.ready.template')}
                        </Button>
                    ) : way === 'message' ? (
                        <Button size="sm" className={ACTION} onClick={() => putInComposer(c.id, answer) || toast.info(t('inbox.unsent.noteFirst'))}>
                            <MessageSquareText aria-hidden />
                            {t('inbox.question.ready.toMessage')}
                        </Button>
                    ) : null}
                    {way === 'message' ? null : (
                        <CopyButton size="sm" className={ACTION} value={answer}>
                            {t('inbox.question.ready.copy')}
                        </CopyButton>
                    )}
                </div>
            </div>
        </Frame>
    );
}

function Telling({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const name = nameOf(c);
    return (
        <p role="status" className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:text-muted-foreground">
            <Loader2 className="igr:size-3.5 igr:shrink-0 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden />
            {name === null ? t('inbox.question.tellingNoName') : t('inbox.question.telling', { name })}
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

/** La marca de la lista: la IA pregunta algo o ya hay respuesta y falta enviarla. Sin recuadro, como «Necesita a una persona». */
export function QuestionRowMark({ c }: { c: Pick<ConversationSummary, 'ai_question'> }) {
    const { t } = useTranslation();
    if (!c.ai_question) return null;
    const key = c.ai_question.state === 'ready' ? 'rowReady' : 'row';
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-warning" title={t(`inbox.question.${key}Help`)}>
            <MessageCircleQuestion className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
            {t(`inbox.question.${key}`)}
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
