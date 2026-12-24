import { Check, Loader2, PencilLine, ShieldQuestion, UserRoundCheck, X } from 'lucide-react';
import { type KeyboardEvent, type SyntheticEvent, useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input, Select, Textarea } from '@/components/ui/input';
import { MoneyInput } from '@/components/ui/money-input';
import { useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import { approvalDraft, approvalError, approvalWords, changesOf, dropApproval, fieldText, keepApproval, useApprovalDrafts, WHY_MAX } from './approval';
import { ACTION, keepFocus, nameOf, nextToAnswer, QuestionFrame, QuestionHead } from './QuestionFrame';
import { QuoteChange, QuoteLook, QuoteWhy } from './QuoteApproval';
import { useWantedAnswer, wantAnswer } from './teamQuestion';
import { useDecideApproval } from './teamQuestionApi';
import { isGuest } from './mentions/guest';
import type { AiApproval, AiQuestion, ApprovalField, ConversationDetail } from './types';

/**
 * «La IA pide permiso» (0.90.0, docs/diseno/conexiones-abiertas.md §5): lo que quiere hacer con sus datos, y «Hacerlo», «Cambiar algo» o
 * «No». Se hace lo que se ve: los datos quedaron guardados cuando lo pidió y la IA no los vuelve a escribir.
 */
export function ApprovalCard({ c, q, approval, total }: { c: ConversationDetail; q: AiQuestion; approval: AiApproval; total: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const draft = approvalDraft(useApprovalDrafts((s) => s.drafts), q.id);
    const wanted = useWantedAnswer((s) => s.chat === c.id && s.after !== q.id);
    const { allow, deny } = useDecideApproval(workspace.id, c.id);
    const { take } = useConversationActions(workspace.id, c.id);
    const [wrong, setWrong] = useState<{ field: string | null; message: string } | null>(null);
    const box = useRef<HTMLDivElement>(null);
    const form = useRef<HTMLFormElement>(null);
    const why = useRef<HTMLInputElement>(null);
    const moved = useRef(false);
    const formId = useId();
    const touch = useMedia('(pointer: coarse)');
    const name = nameOf(c);
    const busy = allow.isPending || deny.isPending || take.isPending;
    const { cannot, wrote, problem } = approval;
    // Si dejó de poderse mientras se le cambiaba algo, ya no hay qué cambiar.
    const step = cannot !== null && draft.step === 'change' ? 'look' : draft.step;
    const canChange = cannot === null && approval.fields.some((f) => f.editable);
    // Una cotización (0.92.0) se ve por renglones y se manda; si falta un precio, lo primero es ponerlo.
    const quote = approval.card?.kind === 'quote' ? approval.card : null;
    const noPrice = quote !== null && quote.missing > 0;
    const w = (key: string) => approvalWords(approval, key);

    // «Revisar» en el aviso del celular: se llega a la tarjeta y no a un botón, para que un toque de más no lo haga.
    useEffect(() => {
        if (!wanted) return;
        wantAnswer(null);
        box.current?.focus({ preventScroll: true });
        box.current?.closest('section')?.scrollIntoView({ block: 'nearest' });
    }, [wanted]);

    // Con promesas y no con los avisos de la consulta: la tarjeta se va apenas el chat dice que ya se decidió.
    const decide = async (run: () => Promise<ConversationDetail>, said: 'done' | 'denied') => {
        if (busy) return;
        const next = nextToAnswer(box.current, c.id, q.id);
        setWrong(null);
        try {
            const chat = await run();
            dropApproval(q.id);
            next(chat);
            if (chat.ai_questions?.find((x) => x.id === q.id)?.state === 'ready') toast.info(t(w(said)), t(w(`${said}Kept`)));
            else toast.success(t(w(said)), name === null ? t(w(`${said}TellsNoName`)) : t(w(`${said}Tells`), { name }));
        } catch (e) {
            const failed = approvalError(e);
            if (failed?.code === 'invalid') {
                keepApproval(q.id, { step: 'change' });
                setWrong({ field: approval.fields.some((f) => f.editable && f.key === failed.field) ? failed.field : null, message: errorMessage(e, t) });
            } else if (failed?.code === 'resolved') {
                toast.info(errorMessage(e, t));
            } else if (failed === null || failed.code === 'unsure' || !isApiError(e)) {
                toast.error(errorMessage(e, t));
            }
            // Lo demás (el cliente escribió, ya no se puede, el sistema dijo que no) lo dice la tarjeta, que se vuelve a pedir.
        }
    };
    const seen = wrote !== null ? { seen: wrote.id } : {};
    const doIt = () => void decide(() => allow.mutateAsync({ question: q.id, ...seen }), 'done');
    const doChanged = (e: SyntheticEvent) => {
        e.preventDefault();
        const changes = changesOf(approval.fields, draft.typed);
        void decide(() => allow.mutateAsync({ question: q.id, ...seen, ...(Object.keys(changes).length > 0 ? { changes } : {}) }), 'done');
    };
    const sayNo = (e: SyntheticEvent) => {
        e.preventDefault();
        const text = draft.why.trim();
        void decide(() => deny.mutateAsync({ question: q.id, ...(text !== '' ? { why: text } : {}) }), 'denied');
    };
    const takeChat = async () => {
        try {
            await take.mutateAsync();
            dropApproval(q.id);
        } catch (e) {
            toast.error(errorMessage(e, t));
        }
    };
    const go = (to: 'look' | 'change' | 'deny') => {
        moved.current = true;
        setWrong(null);
        keepApproval(q.id, to === 'look' ? { step: to, typed: {}, why: '' } : { step: to });
    };
    // El botón que se tocó ya no está: el cursor va a lo primero que se puede escribir. Con el dedo, a la tarjeta: si no, el teclado se
    // abriría encima de los botones sin que nadie lo pida (el motivo es opcional).
    useEffect(() => {
        if (!moved.current) return;
        moved.current = false;
        const field = touch ? null : step === 'deny' ? why.current : step === 'change' ? (form.current?.querySelector<HTMLElement>('[data-first]') ?? form.current?.querySelector<HTMLElement>('input, select, textarea')) : null;
        (field ?? box.current)?.focus({ preventScroll: true });
        box.current?.closest('section')?.scrollIntoView({ block: 'nearest' });
        // El precio que falta puede quedar más abajo: a la vista, también cuando con el dedo no lleva el cursor.
        form.current?.querySelector('[data-first]')?.scrollIntoView({ block: 'center' });
    }, [step, touch]);
    const onKeyDown = (e: KeyboardEvent) => {
        if (e.key !== 'Escape' || step === 'look' || e.nativeEvent.isComposing) return;
        e.preventDefault();
        e.stopPropagation();
        go('look');
    };

    const type = (key: string, value: string) => keepApproval(q.id, { typed: { ...draft.typed, [key]: value } });
    const field = (f: ApprovalField) => (
        <DataField key={f.key} f={f} value={draft.typed[f.key] ?? fieldText(f)} error={wrong?.field === f.key ? wrong.message : undefined} busy={busy} onChange={(value) => type(f.key, value)} />
    );
    const takeButton = (
        <Button size="sm" variant="ghost" className={ACTION} loading={take.isPending} disabled={busy} onMouseDown={keepFocus} onClick={() => void takeChat()}>
            <UserRoundCheck aria-hidden />
            {t('inbox.question.take')}
        </Button>
    );
    const backButton = (
        <Button size="sm" variant="ghost" className={ACTION} disabled={busy} onClick={() => go('look')}>
            {t('inbox.approval.back')}
        </Button>
    );

    return (
        <div onKeyDown={onKeyDown}>
            <QuestionFrame
                foot={
                    isGuest(c) ? (
                        // La nombraron en una nota (0.88.0): puede leerlo y contestar un dato, pero decidir es de quien lleva el chat.
                        <p className="igr:text-support igr:text-muted-foreground">{t('inbox.approval.guest')}</p>
                    ) : step === 'deny' ? (
                        <form onSubmit={sayNo} className="igr:space-y-2">
                            <Field label={t('inbox.approval.why')} optional hint={name === null ? t('inbox.approval.whyHelpNoName') : t('inbox.approval.whyHelp', { name })}>
                                {(field) => (
                                    <Input
                                        {...field}
                                        ref={why}
                                        maxLength={WHY_MAX}
                                        autoComplete="off"
                                        placeholder={t(w('whyPlaceholder'))}
                                        value={draft.why}
                                        readOnly={busy}
                                        className="igr:pointer-coarse:h-10"
                                        onChange={(e) => keepApproval(q.id, { why: e.target.value })}
                                    />
                                )}
                            </Field>
                            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                <Button type="submit" size="sm" className={ACTION} loading={deny.isPending} disabled={busy} onMouseDown={keepFocus}>
                                    {t('inbox.approval.noDo')}
                                </Button>
                                {backButton}
                            </div>
                        </form>
                    ) : step === 'change' ? (
                        <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                            <Button type="submit" form={formId} size="sm" className={ACTION} loading={allow.isPending} disabled={busy} onMouseDown={keepFocus}>
                                <Check aria-hidden />
                                {t(w('changeDo'))}
                            </Button>
                            {backButton}
                        </div>
                    ) : (
                        <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                            {cannot === null && !noPrice ? (
                                <Button size="sm" className={ACTION} loading={allow.isPending} disabled={busy} onMouseDown={keepFocus} onClick={doIt}>
                                    <Check aria-hidden />
                                    {t(w(wrote !== null ? 'doAnyway' : 'do'))}
                                </Button>
                            ) : null}
                            {canChange && noPrice ? (
                                <Button size="sm" className={ACTION} disabled={busy} onMouseDown={keepFocus} onClick={() => go('change')}>
                                    <PencilLine aria-hidden />
                                    {t('inbox.approval.quote.setPrice', { count: quote.missing })}
                                </Button>
                            ) : canChange ? (
                                <Button size="sm" variant="outline" className={ACTION} disabled={busy} onMouseDown={keepFocus} onClick={() => go('change')}>
                                    <PencilLine aria-hidden />
                                    {t('inbox.approval.change')}
                                </Button>
                            ) : null}
                            <Button size="sm" variant="outline" className={ACTION} disabled={busy} onMouseDown={keepFocus} onClick={() => go('deny')}>
                                <X aria-hidden />
                                {t('inbox.approval.no')}
                            </Button>
                            {takeButton}
                        </div>
                    )
                }
            >
                <div ref={box} tabIndex={-1} className="igr:outline-none">
                    <QuestionHead q={q} total={total} icon={ShieldQuestion} title={t(w('title'))} />
                    <p className="igr:mt-1 igr:text-body igr:font-semibold igr:break-words igr:text-foreground">{quote !== null ? q.question : approval.name}</p>
                    {quote !== null ? <QuoteWhy card={quote} /> : approval.system !== '' ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{t('inbox.approval.where', { system: approval.system })}</p> : null}
                    {step === 'change' && !isGuest(c) ? (
                        <form ref={form} id={formId} onSubmit={doChanged} className="igr:mt-2 igr:space-y-2.5 igr:pb-1">
                            {quote !== null ? (
                                <QuoteChange card={quote} typed={draft.typed} wrong={wrong} busy={busy} onType={type}>
                                    {approval.fields.filter((f) => f.key === 'valid_until').map(field)}
                                </QuoteChange>
                            ) : approval.fields.map((f) =>
                                f.editable ? (
                                    field(f)
                                ) : f.text !== '' ? (
                                    <p key={f.key} className="igr:text-support igr:break-words igr:text-foreground">
                                        <span className="igr:text-muted-foreground">{f.label}:</span> {f.text}
                                    </p>
                                ) : null,
                            )}
                        </form>
                    ) : quote !== null ? (
                        <QuoteLook card={quote} />
                    ) : (
                        <Data fields={approval.fields} />
                    )}
                    <div role="status" className="igr:text-support igr:break-words">
                        {wrong !== null && wrong.field === null ? <p className="igr:mt-2 igr:font-medium igr:text-destructive">{wrong.message}</p> : null}
                        {problem !== null ? <p className="igr:mt-2 igr:font-medium igr:text-destructive">{t('inbox.approval.problem', { why: problem })}</p> : null}
                        {cannot !== null ? <p className="igr:mt-2 igr:font-medium igr:text-warning">{cannot}</p> : null}
                        {wrote !== null ? <p className="igr:mt-2 igr:font-medium igr:text-warning">{name === null ? t('inbox.approval.wroteNoName', { text: wrote.text }) : t('inbox.approval.wrote', { name, text: wrote.text })}</p> : null}
                    </div>
                </div>
            </QuestionFrame>
        </div>
    );
}

/** Los datos como se leen. Un dato que la IA dejó vacío no sale: se puede llenar en «Cambiar algo». */
function Data({ fields }: { fields: ApprovalField[] }) {
    const { t } = useTranslation();
    const filled = fields.filter((f) => f.text !== '');
    if (filled.length === 0) return null;
    return (
        <dl aria-label={t('inbox.approval.data')} className="igr:mt-2 igr:grid igr:grid-cols-[fit-content(45%)_minmax(0,1fr)] igr:gap-x-3 igr:gap-y-1 igr:text-support">
            {filled.map((f) => (
                <div key={f.key} className="igr:contents">
                    <dt className="igr:break-words igr:text-muted-foreground">{f.label}</dt>
                    <dd className="igr:font-medium igr:break-words igr:whitespace-pre-wrap igr:text-foreground">{f.text}</dd>
                </div>
            ))}
        </dl>
    );
}

/** Desde aquí el texto va en una caja que crece. */
const LONG_TEXT = 80;
/** Lo que el hub guarda de un texto (`ActionValues::STRING_MAX`). */
const TEXT_MAX = 500;

/** El campo de un dato, según lo que sea. */
function DataField({ f, value, error, busy, onChange }: { f: ApprovalField; value: string; error: string | undefined; busy: boolean; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const input = 'igr:pointer-coarse:h-10';
    return (
        <Field label={f.label} optional={!f.required} error={error}>
            {(field) => {
                if (f.type === 'enum' || f.type === 'boolean') {
                    const options = f.type === 'enum' ? f.options.map((o) => ({ value: o, label: o })) : [{ value: 'true', label: t('inbox.approval.yes') }, { value: 'false', label: t('inbox.approval.no') }];
                    return (
                        <Select {...field} className={input} disabled={busy} value={value} onChange={(e) => onChange(e.target.value)}>
                            {f.required && options.some((o) => o.value === value) ? null : <option value="">{t('inbox.approval.none')}</option>}
                            {options.map((o) => (
                                <option key={o.value} value={o.value}>
                                    {o.label}
                                </option>
                            ))}
                        </Select>
                    );
                }
                if (f.type === 'money' || f.type === 'number' || f.type === 'integer') {
                    return <MoneyInput {...field} className={input} readOnly={busy} currency={f.type === 'money' ? (f.currency ?? workspace.currency) : null} allowNegative={f.type !== 'money'} locale={workspace.locale} value={value} onValueChange={onChange} />;
                }
                if (f.type === 'date' || f.type === 'datetime') {
                    return <Input {...field} className={input} readOnly={busy} type={f.type === 'date' ? 'date' : 'datetime-local'} value={value} onChange={(e) => onChange(e.target.value)} />;
                }
                // Por como llegó, no por lo que se va escribiendo: cambiar de campo a mitad de una palabra quitaría el cursor.
                const written = fieldText(f);
                return written.length > LONG_TEXT || written.includes('\n') ? (
                    <Textarea {...field} rows={2} maxLength={TEXT_MAX} readOnly={busy} className="igr:max-h-40 igr:resize-none igr:[field-sizing:content]" value={value} onChange={(e) => onChange(e.target.value)} />
                ) : (
                    <Input {...field} className={input} maxLength={TEXT_MAX} autoComplete="off" readOnly={busy} value={value} onChange={(e) => onChange(e.target.value)} />
                );
            }}
        </Field>
    );
}

/** Alguien lo autorizó y se está haciendo en este momento. */
export function DoingLine({ approval }: { approval: AiApproval }) {
    const { t } = useTranslation();
    return (
        <p role="status" className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:text-muted-foreground">
            <Loader2 className="igr:size-3.5 igr:shrink-0 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden />
            {t(approvalWords(approval, 'doing'), { name: approval.name })}
        </p>
    );
}
