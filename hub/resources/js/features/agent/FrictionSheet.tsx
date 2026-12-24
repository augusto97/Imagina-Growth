import { ChevronRight, CircleAlert, CircleCheck, CircleHelp, ArrowRightLeft, type LucideIcon } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button, type ButtonProps } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CARD_ROW_LINK } from '@/components/ui/card';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton, SkeletonText } from '@/components/ui/skeleton';
import { FixQuestion } from '@/features/brief/FixQuestion';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { useAnswerQuestion, useDismissQuestion } from './api';
import { useConflictGuard } from './Conflicts';
import {
    aboutText,
    checkText,
    type FrictionChat,
    type FrictionCheck,
    type FrictionDetail,
    openedInside,
    taughtText,
    useCorrectAnswer,
    useFriction,
    useFrictionChats,
    useFrictionLink,
    useShowQuestion,
    useStartCheck,
} from './frictions';
import { defaultSaveAs, QUESTION_ANSWER_MAX, QUESTION_RULE_MAX, studioParams } from './logic';
import { Said } from './ReplyBasisView';
import type { AgentQuestion, QuestionSaveAs } from './types';

/*
 * La hoja de «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6), para una sola cosa: contestar lo que la IA no sabe con lo que ya
 * respondió el equipo, ver los chats que se contaron, probar la respuesta con lo que preguntaron de verdad y ver qué se le enseñó. Nada se
 * guarda, se prueba ni se gasta sin que la persona lo toque.
 */

/** Los botones: en el celular uno debajo del otro, a todo el ancho y con el principal arriba; el error, junto a ellos. */
function Actions({ error = null, children }: { error?: string | null; children: ReactNode }) {
    return (
        <SheetFooter className="igr:max-sm:flex-col-reverse igr:max-sm:[&>*]:w-full">
            {error === null ? null : (
                <p role="alert" className="igr:w-full igr:text-support igr:text-destructive igr:max-sm:order-last">
                    {error}
                </p>
            )}
            {children}
        </SheetFooter>
    );
}

function Header({ title, children }: { title: string; children?: ReactNode }) {
    return (
        <SheetHeader>
            <SheetTitle>{title}</SheetTitle>
            {children ? <SheetDescription>{children}</SheetDescription> : null}
        </SheetHeader>
    );
}

/** Con qué empieza el campo: lo que respondió el equipo o, si ya se contestó, lo que se le enseñó. */
const startText = ({ question, gone }: FrictionDetail): string => (gone || question.status === 'answered' ? question.answer : question.proposed_answer) ?? '';

/* ---- Contestar ---- */

/**
 * Lo que pregunta, con lo que respondió el equipo listo para revisar. Queda donde la IA la va a leer: una pregunta frecuente, una regla o la ficha.
 * Si ya se lo habían enseñado y lo borraron, trae esa respuesta.
 */
function Teach({ detail, answer, onAnswer, onTaught, onClose }: { detail: FrictionDetail; answer: string | null; onAnswer: (text: string) => void; onTaught: (question: AgentQuestion) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const question = detail.gone ? { ...detail.question, proposed_answer: null } : detail.question;
    const save = useAnswerQuestion(workspace.id);
    const dismiss = useDismissQuestion(workspace.id);
    const conflicts = useConflictGuard();
    const [empty, setEmpty] = useState(false);
    const { saveAs, profileKey } = defaultSaveAs(question.target);
    const text = answer ?? startText(detail);
    const busy = save.isPending || dismiss.isPending || conflicts.checking;
    const change = (next: string) => {
        onAnswer(next);
        setEmpty(false);
        if (save.isError) save.reset();
    };
    const leave = (message: string) => {
        dropUnsaved();
        toast.success(message);
        onClose();
    };
    const send = (as: QuestionSaveAs, replaces: string[] = []) =>
        save.mutate(
            { id: question.id, answer: as === 'handoff' ? '' : text.trim(), save_as: as, situation: null, profile_key: as === 'profile' ? profileKey : null, ...(replaces.length > 0 ? { replaces } : {}) },
            { onSuccess: ({ data }) => (as === 'handoff' ? leave(t('agent.studio.questions.saved.handoff')) : onTaught(data)) },
        );
    const teach = () => {
        if (text.trim() === '') return setEmpty(true);
        conflicts.guard({ text, question: saveAs === 'faq' ? (question.situation ?? question.question) : null }, (replaces) => send(saveAs, replaces));
    };
    const failed = save.error ?? dismiss.error;
    const answerError = empty ? t('agentFrictions.teach.empty') : isApiError(save.error) ? save.error.fieldErrors.answer : undefined;
    const asHandoff = save.isPending && save.variables.save_as === 'handoff';
    return (
        <>
            <Header title={t('agentFrictions.teach.title')} />
            <SheetBody className="igr:space-y-5">
                {detail.gone ? <Callout tone="warning">{t(question.saved_as === 'handoff' ? 'agentFrictions.teach.goneHandoff' : 'agentFrictions.teach.gone')}</Callout> : null}
                <FixQuestion question={{ ...question, save_as: saveAs === 'handoff' ? 'faq' : saveAs, max: saveAs === 'lesson' ? QUESTION_RULE_MAX : QUESTION_ANSWER_MAX }} value={text} onChange={change} error={answerError} />
                <div className="igr:space-y-1.5 igr:text-support igr:text-muted-foreground">
                    <p>{t(`agentFrictions.teach.kept.${saveAs === 'handoff' ? 'faq' : saveAs}`)}</p>
                    <div className="igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-1">
                        <Button asChild variant="link" size="sm" className="igr:h-auto igr:p-0">
                            <Link to={`/w/${workspace.id}/bandeja/agente?${studioParams('revisar', 'preguntas').toString()}`}>{t('agentFrictions.teach.elsewhere')}</Link>
                        </Button>
                        <Button
                            type="button"
                            variant="link"
                            size="sm"
                            className="igr:h-auto igr:p-0"
                            disabled={busy}
                            onClick={() => dismiss.mutate(question.id, { onSuccess: () => leave(t('agent.studio.questions.dismissed')) })}
                        >
                            {t('agent.studio.questions.dismiss')}
                        </Button>
                    </div>
                </div>
            </SheetBody>
            <Actions error={failed === null || answerError !== undefined ? null : errorMessage(failed, t)}>
                <Button type="button" variant="outline" loading={asHandoff} disabled={busy && !asHandoff} onClick={() => send('handoff')}>
                    {t('agentFrictions.teach.handoff')}
                </Button>
                <Button type="button" loading={conflicts.checking || (save.isPending && !asHandoff)} disabled={asHandoff || dismiss.isPending} onClick={teach}>
                    {t('agentFrictions.teach.submit')}
                </Button>
            </Actions>
            {conflicts.dialog}
        </>
    );
}

/* ---- Lo que se le enseñó y la prueba ---- */

/** Lo que se acaba de guardar. Recibe el foco: el botón que se tocó ya no está y el lector de pantalla lo dice. */
function Saved({ message }: { message: string }) {
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => box.current?.focus(), []);
    return (
        <div ref={box} tabIndex={-1} className="igr:rounded-xl igr:focus:outline-none">
            <Callout tone="success">{message}</Callout>
        </div>
    );
}

function Taught({ id, detail, saved, draft, onDraft, onSaved, aiReady, onClose }: {
    id: string;
    detail: FrictionDetail;
    /** Lo que se acaba de guardar, si viene de contestarla o de corregirla. */
    saved: string | null;
    /** La corrección que está escribiendo; null si no la está corrigiendo. */
    draft: string | null;
    onDraft: (text: string | null) => void;
    onSaved: (message: string) => void;
    aiReady: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const start = useStartCheck(workspace.id, id);
    const correct = useCorrectAnswer(workspace.id, id);
    const conflicts = useConflictGuard();
    const [empty, setEmpty] = useState(false);
    const { question, check, chats } = detail;
    if (question.status === 'dismissed') {
        return (
            <>
                <Header title={question.question} />
                <SheetBody>
                    <p className="igr:text-body igr:text-muted-foreground">{t('agentFrictions.taught.dismissed')}</p>
                </SheetBody>
                <Actions>
                    <Button onClick={onClose}>{t('agentFrictions.taught.done')}</Button>
                </Actions>
            </>
        );
    }
    const running = check?.status === 'running';
    const offers = aiReady && chats > 0 && !running;
    const missed = check !== null && check.status === 'done' && check.ok < check.total;
    const place = question.saved_as === 'lesson' ? 'lesson' : question.saved_as === 'faq' ? 'faq' : null;
    const edit = (text: string | null) => {
        onDraft(text);
        setEmpty(false);
        if (correct.isError) correct.reset();
    };
    // La pregunta frecuente o la regla se corrige aquí, con lo que contestó mal a la vista; la ficha, con el resto de esa parte.
    const fix = (look: ButtonProps) =>
        place !== null && question.result_id !== null ? (
            <Button type="button" {...look} onClick={() => edit(question.answer ?? '')}>
                {t('agentFrictions.taught.fix')}
            </Button>
        ) : (
            <Button asChild {...look}>
                <Link to={`/w/${workspace.id}/${detail.to}`}>{t('agentFrictions.taught.fix')}</Link>
            </Button>
        );
    const save = () => {
        const answer = (draft ?? '').trim();
        if (answer === '') return setEmpty(true);
        if (answer === question.answer) return edit(null);
        conflicts.guard({ text: answer, question: place === 'faq' ? (question.situation ?? question.question) : null, ref: question.result_id }, (replaces) =>
            correct.mutate(
                { question, answer, replaces },
                {
                    onSuccess: () => {
                        edit(null);
                        onSaved(t('agentFrictions.taught.fixed'));
                    },
                },
            ),
        );
    };
    const fields = isApiError(correct.error) ? correct.error.fieldErrors : {};
    const textError = empty ? t('agentFrictions.teach.empty') : (fields.body ?? fields.lesson);
    const failed = draft === null ? start.error : textError === undefined ? correct.error : null;
    return (
        <>
            <Header title={t('agentFrictions.taught.title')} />
            <SheetBody className="igr:space-y-5">
                {saved !== null && check === null && draft === null ? <Saved message={saved} /> : null}
                <section className="igr:space-y-1">
                    <h3 className="igr:text-body igr:font-semibold igr:break-words">{question.situation ?? question.question}</h3>
                    {draft !== null && place !== null ? (
                        <Field label={t('agent.studio.questions.yourAnswer')} hint={t(`agentFrictions.taught.fixHelp.${place}`)} error={textError} className="igr:pt-3">
                            {(field) => <Textarea {...field} autoFocus rows={4} maxLength={place === 'lesson' ? QUESTION_RULE_MAX : QUESTION_ANSWER_MAX} value={draft} onChange={(e) => edit(e.target.value)} />}
                        </Field>
                    ) : (
                        <>
                            {question.answer ? <p className="igr:text-body igr:break-words igr:whitespace-pre-line">{question.answer}</p> : null}
                            <p className="igr:text-support igr:text-muted-foreground">
                                {[question.saved_as ? t(`agent.studio.questions.savedAs.${question.saved_as}`) : null, question.answered_at ? formatRelative(question.answered_at, workspace.locale) : null].filter(Boolean).join(' · ')}
                            </p>
                            {missed ? null : fix({ variant: 'link', size: 'sm', className: 'igr:h-auto igr:p-0' })}
                        </>
                    )}
                </section>
                {check !== null ? (
                    <CheckResult check={check} />
                ) : offers && draft === null ? (
                    <section className="igr:space-y-1 igr:border-t igr:pt-5">
                        <h3 className="igr:text-body igr:font-semibold">{t('agentFrictions.check.offer', { count: chats })}</h3>
                        <p className="igr:text-support igr:text-muted-foreground">{t('agentFrictions.check.help')}</p>
                    </section>
                ) : null}
            </SheetBody>
            {draft !== null ? (
                <Actions error={failed === null ? null : errorMessage(failed, t)}>
                    <Button type="button" variant="outline" disabled={conflicts.checking || correct.isPending} onClick={() => edit(null)}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" loading={conflicts.checking || correct.isPending} onClick={save}>
                        {t('agentFrictions.taught.fixSave')}
                    </Button>
                </Actions>
            ) : (
                <Actions error={failed === null ? null : errorMessage(failed, t)}>
                    {offers && check !== null ? (
                        <Button type="button" variant="outline" loading={start.isPending} onClick={() => start.mutate()}>
                            {t('agentFrictions.check.again')}
                        </Button>
                    ) : null}
                    {missed ? (
                        fix({})
                    ) : offers && check === null ? (
                        <>
                            <Button type="button" variant="outline" onClick={onClose}>
                                {t('common.close')}
                            </Button>
                            <Button type="button" loading={start.isPending} onClick={() => start.mutate()}>
                                {t('agentFrictions.check.start')}
                            </Button>
                        </>
                    ) : (
                        <Button type="button" variant={running ? 'outline' : 'default'} onClick={onClose}>
                            {t(running ? 'common.close' : 'agentFrictions.taught.done')}
                        </Button>
                    )}
                </Actions>
            )}
            {conflicts.dialog}
        </>
    );
}

const RESULTS: Record<FrictionCheck['items'][number]['result'], { icon: LucideIcon; tone: string }> = {
    ok: { icon: CircleCheck, tone: 'igr:text-success-icon' },
    off: { icon: CircleAlert, tone: 'igr:text-warning-icon' },
    passed: { icon: ArrowRightLeft, tone: 'igr:text-warning-icon' },
    asks: { icon: CircleHelp, tone: 'igr:text-warning-icon' },
    error: { icon: CircleAlert, tone: 'igr:text-muted-foreground' },
};

/** Cómo va o cómo salió: una frase arriba y, debajo, lo que contestaría ahora a cada chat. */
function CheckResult({ check }: { check: FrictionCheck }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const running = check.status === 'running';
    const going = t('agentFrictions.check.running', { done: check.items.length, total: check.total });
    const failed = !running && (check.status === 'failed' || check.items.every((item) => item.result === 'error'));
    return (
        <section className="igr:space-y-4 igr:border-t igr:pt-5">
            {running ? (
                <div className="igr:space-y-2">
                    <p role="status" className="igr:text-support igr:font-medium igr:tabular-nums">
                        {going}
                    </p>
                    <Progress value={check.total > 0 ? check.items.length / check.total : 0} label={going} />
                    <p className="igr:text-support igr:text-muted-foreground">{t('agentFrictions.check.runningHelp')}</p>
                </div>
            ) : (
                <Callout tone={!failed && check.ok === check.total ? 'success' : 'warning'} title={checkText(check, t)}>
                    {failed ? t('agentFrictions.check.failedHelp') : t('agentFrictions.check.asOf', { when: formatRelative(check.at, workspace.locale) })}
                </Callout>
            )}
            {check.items.length > 0 && !failed ? (
                <ul aria-label={t('agentFrictions.check.list')} className="igr:divide-y">
                    {check.items.map((item, i) => {
                        const { icon: Icon, tone } = RESULTS[item.result];
                        const verdict = t(`agentFrictions.check.results.${item.result}`);
                        return (
                            <li key={i} className="igr:space-y-2.5 igr:py-4 igr:first:pt-0 igr:last:pb-0">
                                <Said who={t('agentFrictions.check.asked')} text={item.asked} />
                                {item.said === '' ? null : <Said who={t('agentFrictions.check.said')} text={item.said} ai />}
                                <p className="igr:flex igr:gap-1.5 igr:text-support igr:font-medium">
                                    <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', tone)} aria-hidden />
                                    <span className="igr:min-w-0 igr:break-words">{item.why === null ? verdict : t('agentFrictions.check.why', { result: verdict, why: item.why })}</span>
                                </p>
                            </li>
                        );
                    })}
                </ul>
            ) : null}
        </section>
    );
}

/* ---- Los chats ---- */

function ChatRow({ chat, slots }: { chat: FrictionChat; slots: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const how =
        chat.wanted !== null
            ? t('agentFrictions.chats.wanted', { date: dateTimeFormat(workspace.locale, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${chat.wanted}T12:00:00Z`)) })
            : slots
              ? null
              : t(`agentFrictions.chats.how.${chat.how}`);
    return (
        <li>
            <Link to={`/w/${workspace.id}/bandeja/${chat.chat}`} className={cn(CARD_ROW_LINK, 'igr:flex igr:items-center igr:gap-3 igr:px-5 igr:py-3 igr:text-support')}>
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                        <span className="igr:truncate igr:font-medium">{chat.name}</span>
                        <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{formatRelative(chat.at, workspace.locale)}</span>
                    </span>
                    <span className="igr:mt-0.5 igr:line-clamp-2 igr:break-words">{chat.asked === '' ? t('agentFrictions.chats.noText') : `«${chat.asked}»`}</span>
                    {how === null ? null : <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{how}</span>}
                </span>
                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            </Link>
        </li>
    );
}

/** Los mismos chats que se contaron. Volver de uno trae otra vez aquí. */
function Chats({ id, manages }: { id: string; manages: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const link = useFrictionLink();
    const query = useFrictionChats(workspace.id, id);
    const last = query.data?.pages.at(-1);
    if (last === undefined) {
        const failed = blockedByError(query);
        return (
            <>
                <Header title={t('agentFrictions.chats.loading')} />
                <SheetBody aria-busy={!failed} className="igr:space-y-4">
                    {failed ? <ErrorState error={query.error} onRetry={() => void query.refetch()} /> : [0, 1, 2].map((i) => <SkeletonText key={i} lines={2} />)}
                </SheetBody>
            </>
        );
    }
    const slots = last.kind === 'slots';
    const about =
        last.kind === 'slots'
            ? t('agentFrictions.chats.about.slots', { name: last.name })
            : t(`agentFrictions.chats.about.${last.kind}`, { about: last.kind === 'again' ? taughtText(last, t) : aboutText(last, t) });
    return (
        <>
            <Header title={t(slots ? 'agentFrictions.chats.people' : 'agentFrictions.chats.title', { count: last.total })}>{about}</Header>
            <SheetBody className="igr:px-0 igr:py-0">
                <StaleLine query={query} />
                <ul className="igr:divide-y">
                    {query.data?.pages.flatMap((page) => page.data).map((chat) => (
                        <ChatRow key={chat.chat} chat={chat} slots={slots} />
                    ))}
                </ul>
                {query.hasNextPage ? (
                    <div className="igr:flex igr:justify-center igr:border-t igr:py-3">
                        <Button type="button" variant="ghost" size="sm" loading={query.isFetchingNextPage} onClick={() => void query.fetchNextPage()}>
                            {t('agentFrictions.chats.more')}
                        </Button>
                    </div>
                ) : null}
                {last.visible < last.total ? (
                    <p className="igr:border-t igr:px-5 igr:py-3 igr:text-support igr:text-muted-foreground">
                        {t('agentFrictions.chats.partial', { count: last.total, visible: formatNumber(last.visible, workspace.locale) })}
                    </p>
                ) : null}
            </SheetBody>
            {manages ? (
                <Actions>
                    <Button asChild>
                        {slots ? (
                            <Link to={`/w/${workspace.id}/agenda?pestana=personas&servicio=${id}`}>{t('agentFrictions.do.slots')}</Link>
                        ) : (
                            <Link {...link(id)}>{t(last.kind === 'again' ? 'agentFrictions.chats.taught' : 'agentFrictions.do.unknown')}</Link>
                        )}
                    </Button>
                </Actions>
            ) : null}
        </>
    );
}

/* ---- La hoja ---- */

function Friction({ id, chats, aiReady, onClose, onDirty }: { id: string; chats: boolean; aiReady: boolean; onClose: () => void; onDirty: (dirty: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const manages = useCan('manageInbox');
    const answers = manages && id.startsWith('aqs_');
    const detail = useFriction(workspace.id, id, answers);
    const show = useShowQuestion(workspace.id, id);
    // Lo escrito, al contestarla o al corregirla, se conserva al ir a mirar los chats y volver.
    const [draft, setDraft] = useState<string | null>(null);
    const [saved, setSaved] = useState<string | null>(null);
    const dirty = detail.data !== undefined && draft !== null && draft.trim() !== '' && draft !== startText(detail.data);
    useUnsaved(dirty, undefined, { within: ['freno', 'seccion', 'parte'] });
    useEffect(() => {
        onDirty(dirty);
        return () => onDirty(false);
    }, [dirty, onDirty]);

    if (chats || !answers) return <Chats id={id} manages={manages} />;
    if (detail.data === undefined) {
        const failed = blockedByError(detail);
        const gone = failed && isApiError(detail.error, 'not_found');
        return (
            <>
                <Header title={t(gone ? 'agentFrictions.taught.gone' : 'agentFrictions.teach.title')} />
                <SheetBody aria-busy={!failed} className="igr:space-y-5">
                    {gone ? (
                        <p className="igr:text-body igr:text-muted-foreground">{t('agentFrictions.taught.goneHelp')}</p>
                    ) : failed ? (
                        <ErrorState error={detail.error} onRetry={() => void detail.refetch()} />
                    ) : (
                        <>
                            <SkeletonText lines={2} />
                            <Skeleton className="igr:h-28 igr:rounded-xl" />
                        </>
                    )}
                </SheetBody>
            </>
        );
    }
    const taught = (next: AgentQuestion) => {
        setDraft(null);
        setSaved(t(`agent.studio.questions.saved.${next.saved_as ?? 'faq'}`));
        show(next);
    };
    return detail.data.question.status === 'pending' || detail.data.gone ? (
        <Teach detail={detail.data} answer={draft} onAnswer={setDraft} onTaught={taught} onClose={onClose} />
    ) : (
        <Taught id={id} detail={detail.data} saved={saved} draft={draft} onDraft={setDraft} onSaved={setSaved} aiReady={aiReady} onClose={onClose} />
    );
}

export function FrictionSheet({ id, chats, aiReady }: { id: string | null; chats: boolean; aiReady: boolean }) {
    const navigate = useNavigate();
    const { pathname, search, state } = useLocation() as { pathname: string; search: string; state: unknown };
    const [dirty, setDirty] = useState(false);
    const close = () => {
        dropUnsaved();
        // Desde el estudio, cerrarla es volver atrás: no queda una hoja escondida en el historial.
        if (openedInside(state)) return void navigate(-1);
        const rest = new URLSearchParams(search);
        rest.delete('freno');
        rest.delete('ver');
        void navigate({ pathname, search: rest.toString() }, { replace: true });
    };
    return (
        <Sheet open={id !== null} onOpenChange={(open) => (open ? undefined : close())}>
            <SheetContent
                side="right"
                className="igr:sm:max-w-lg"
                aria-describedby={undefined}
                dirty={dirty}
                // El foco queda en la hoja (no en el primer botón): el lector de pantalla empieza por el título.
                onOpenAutoFocus={(e) => {
                    e.preventDefault();
                    (e.currentTarget as HTMLElement | null)?.focus();
                }}
            >
                {id === null ? null : <Friction key={id} id={id} chats={chats} aiReady={aiReady} onClose={close} onDirty={setDirty} />}
            </SheetContent>
        </Sheet>
    );
}
