import { useQueryClient } from '@tanstack/react-query';
import { ArrowRight, CircleCheck, Hourglass } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton, SkeletonText } from '@/components/ui/skeleton';
import { useConflictGuard } from '@/features/agent/Conflicts';
import { errorMessage } from '@/features/contacts/errors';
import { chosenDiscount, type DiscountChoice, RECOMMENDED } from '@/features/discount/discount';
import { DiscountLine } from '@/features/discount/DiscountField';
import { useDebounced } from '@/hooks/useDebounced';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { inWorkspace } from './api';
import { type FixInput, type FixResult, type FixSheetData, refreshAfterFix, useApplyFix, useFix, useUndoFix } from './fix';
import { FixPreview, previewTitle, WritingPreview } from './FixPreview';
import { FixQuestion } from './FixQuestion';
import { fixState } from './types';

/*
 * La hoja del arreglo listo (0.89.0, docs/diseno/se-mantiene-solo.md §2.4), la misma para cualquier punto de «Para hoy»: qué va a pasar, a
 * cuántas personas, cuánto cuesta, cuándo sale y cómo lo verá el cliente; y los botones que esa persona puede tocar. Nada sale sin «Aprobar»,
 * se aprueba lo que se está viendo (`seen`) y, si cambió, se muestra otra vez. Al terminar dice qué pasó, con «Deshacer» donde se puede.
 */

/** Lo que tarda en volver a prepararse al escribir otro porcentaje. */
const TYPING = 350;

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-2.5">
            <h3 className="igr:text-support igr:font-semibold igr:text-foreground">{title}</h3>
            {children}
        </section>
    );
}

function Steps({ steps }: { steps: string[] }) {
    return (
        <ol className="igr:space-y-2">
            {steps.map((step, i) => (
                <li key={i} className="igr:flex igr:gap-2.5 igr:text-support">
                    <span className="igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-brand-soft-foreground igr:tabular-nums">{i + 1}</span>
                    <span className="igr:min-w-0 igr:text-foreground">{step}</span>
                </li>
            ))}
        </ol>
    );
}

/** Un cambio en algo que ya funciona: el antes y el después, uno al lado del otro. */
function Changes({ changes }: { changes: FixSheetData['changes'] }) {
    const { t } = useTranslation();
    return (
        <ul className="igr:divide-y igr:rounded-xl igr:border igr:bg-card">
            {changes.map((change, i) => (
                <li key={i} className="igr:space-y-2 igr:px-3.5 igr:py-3 igr:text-support">
                    <p className="igr:font-medium igr:text-foreground">{change.label}</p>
                    <div className="igr:grid igr:gap-x-4 igr:gap-y-2 igr:sm:grid-cols-2">
                        {(['before', 'after'] as const).map((side) => (
                            <p key={side} className="igr:min-w-0 igr:break-words igr:whitespace-pre-line">
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`brief.sheet.${side}`)}</span>
                                <span className={side === 'after' ? 'igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground'}>{change[side]}</span>
                            </p>
                        ))}
                    </div>
                </li>
            ))}
        </ul>
    );
}

/** Cómo quedó. El mensaje recibe el foco: lo que se tocó ya no está y el lector de pantalla lo dice. */
function Outcome({ message, waiting = false }: { message: string; waiting?: boolean }) {
    const box = useRef<HTMLParagraphElement>(null);
    useEffect(() => box.current?.focus(), [message]);
    const Icon = waiting ? Hourglass : CircleCheck;
    return (
        <SheetBody className="igr:flex igr:flex-col igr:items-center igr:justify-center igr:gap-4 igr:text-center">
            <span className={cn('igr:flex igr:size-12 igr:items-center igr:justify-center igr:rounded-full', waiting ? 'igr:bg-secondary igr:text-muted-foreground' : 'igr:bg-success-soft igr:text-success-icon')}>
                <Icon className="igr:size-6" aria-hidden />
            </span>
            <p ref={box} tabIndex={-1} className="igr:max-w-sm igr:text-body igr:text-pretty igr:text-foreground igr:focus:outline-none">
                {message}
            </p>
        </SheetBody>
    );
}

/** Los botones: en el celular uno debajo del otro, a todo el ancho y con el principal arriba; el error, junto a ellos. */
function Actions({ error, children }: { error: string | null; children: ReactNode }) {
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

/** El cupón que eligió quien se lo dejó a quien administra; null, el recomendado. */
function keptDiscount(chosen: number | null | undefined): DiscountChoice {
    return chosen === null || chosen === undefined ? RECOMMENDED : chosen === 0 ? { given: false, percent: null } : { given: true, percent: String(chosen) };
}

function Fix({ pointKey, title, onClose, onAgain, onDirty }: { pointKey: string; title: string | null; onClose: () => void; onAgain: () => void; onDirty: (dirty: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const base = `/w/${workspace.id}`;
    // Lo que cambió la persona; lo que no tocó sigue como llegó.
    const [picks, setPicks] = useState<Record<string, string>>({});
    const [coupon, setCoupon] = useState<DiscountChoice | null>(null);
    const [answer, setAnswer] = useState<string | null>(null);
    const [unanswered, setUnanswered] = useState(false);
    const [changed, setChanged] = useState(false);
    const [done, setDone] = useState<FixResult | null>(null);

    const { value, wrong } = coupon === null ? { value: null, wrong: false } : chosenDiscount(coupon);
    const discount = useDebounced(value, TYPING);
    const input: FixInput = { ...picks, ...(discount === null ? {} : { discount }) };
    const { opened, show, writing } = useFix(workspace.id, pointKey, input);
    const apply = useApplyFix(workspace.id, pointKey);
    const undo = useUndoFix(workspace.id, pointKey);
    const conflicts = useConflictGuard();

    const found = opened.data !== undefined && !opened.data.gone ? opened.data : null;
    const sheet = found?.sheet ?? null;
    const question = sheet?.question ?? null;
    const text = answer ?? question?.proposed_answer ?? '';
    const dirty = question !== null && done === null && answer !== null && answer.trim() !== '' && answer !== (question.proposed_answer ?? '');
    useUnsaved(dirty, undefined, { within: ['punto'] });
    useEffect(() => {
        onDirty(dirty);
        return () => onDirty(false);
    }, [dirty, onDirty]);

    // Lo que se arregla en su propia pantalla no lleva una hoja con otro botón: se abre de una vez.
    const elsewhere = found !== null && found.sheet === null ? found.point.fix.to : null;
    useEffect(() => {
        if (elsewhere !== null) void navigate(inWorkspace(base, elsewhere), { replace: true });
    }, [elsewhere, base, navigate]);

    const run = (mode: string, more: FixInput = {}) => {
        if (sheet === null) return;
        apply.mutate(
            { mode, input: { ...input, ...more }, seen: sheet.seen },
            {
                onSuccess: (response) => {
                    if (response.result === undefined) {
                        show(response);
                        setChanged(response.gone !== true);
                        return;
                    }
                    const { result } = response;
                    if (result.go && result.to !== null) {
                        dropUnsaved();
                        toast.success(result.message);
                        void navigate(inWorkspace(base, result.to), { replace: true });
                    } else {
                        setDone(result);
                    }
                    refreshAfterFix(qc, workspace.id);
                },
            },
        );
    };
    const approve = () => {
        if (question === null) return run('approve');
        if (text.trim() === '') return setUnanswered(true);
        conflicts.guard({ text, question: question.save_as === 'faq' ? (question.situation ?? question.question) : null }, (replaces) => run('approve', { answer: text.trim(), ...(replaces.length > 0 ? { replaces } : {}) }));
    };

    if (undo.data) {
        return (
            <>
                <SheetHeader>
                    <SheetTitle>{sheet?.title}</SheetTitle>
                </SheetHeader>
                <Outcome message={undo.data.message} />
                <Actions error={null}>
                    <Button onClick={onClose}>{t('brief.sheet.close')}</Button>
                </Actions>
            </>
        );
    }

    if (done !== null) {
        return (
            <>
                <SheetHeader>
                    <SheetTitle>{sheet?.title}</SheetTitle>
                </SheetHeader>
                <Outcome message={done.message} waiting={done.status === 'pending'} />
                <Actions error={undo.error === null ? null : errorMessage(undo.error, t)}>
                    {done.undo ? (
                        <Button variant="ghost" loading={undo.isPending} onClick={() => undo.mutate(undefined, { onSuccess: () => refreshAfterFix(qc, workspace.id) })}>
                            {t('common.undo')}
                        </Button>
                    ) : null}
                    {done.to !== null && done.to_label !== null ? (
                        <Button asChild variant="outline">
                            <Link to={inWorkspace(base, done.to)} replace>
                                {done.to_label}
                            </Link>
                        </Button>
                    ) : null}
                    {done.more !== null ? <Button onClick={onAgain}>{done.more}</Button> : <Button onClick={onClose}>{t('brief.sheet.close')}</Button>}
                </Actions>
            </>
        );
    }

    if (opened.data?.gone) {
        const fixed = opened.data.done;
        return (
            <>
                <SheetHeader>
                    <SheetTitle>{t(fixed === null ? 'brief.sheet.gone' : 'brief.sheet.goneDone')}</SheetTitle>
                    {title === null ? null : <SheetDescription>{title}</SheetDescription>}
                </SheetHeader>
                <Outcome message={fixed === null ? t('brief.sheet.goneHelp') : fixed.message} />
                <Actions error={null}>
                    {fixed !== null && fixed.to !== null && fixed.to_label !== null ? (
                        <Button asChild variant="outline">
                            <Link to={inWorkspace(base, fixed.to)} replace>
                                {fixed.to_label}
                            </Link>
                        </Button>
                    ) : null}
                    <Button onClick={onClose}>{t('brief.sheet.close')}</Button>
                </Actions>
            </>
        );
    }

    if (found === null || sheet === null) {
        const failed = blockedByError(opened);
        return (
            <>
                <SheetHeader>
                    <SheetTitle>{t(failed ? 'brief.sheet.failed' : 'brief.sheet.loading')}</SheetTitle>
                    {title === null ? null : <SheetDescription>{title}</SheetDescription>}
                </SheetHeader>
                <SheetBody aria-busy={!failed} className="igr:space-y-5">
                    {failed ? (
                        <ErrorState error={opened.error} onRetry={() => void opened.refetch()} />
                    ) : (
                        <>
                            <Skeleton className="igr:h-20 igr:rounded-lg" />
                            <SkeletonText lines={2} />
                            <Skeleton className="igr:h-56 igr:rounded-xl" />
                        </>
                    )}
                </SheetBody>
            </>
        );
    }

    const { requested } = found;
    const { blocked, edit } = sheet;
    const switching = opened.isPlaceholderData || value !== discount;
    const pending = apply.isPending ? apply.variables.mode : null;
    const answerError = unanswered ? t('brief.sheet.answerEmpty') : isApiError(apply.error) ? apply.error.fieldErrors.answer : undefined;
    // En la hoja de una pregunta, guardarla en otro lugar va junto a donde dice que queda.
    const editInline = question !== null && edit?.to !== undefined;
    const primary = (mode: string, label: string, onClick: () => void) => (
        <Button loading={pending === mode || switching || writing || (mode === 'approve' && conflicts.checking)} disabled={wrong || (pending !== null && pending !== mode)} onClick={onClick}>
            {label}
        </Button>
    );
    const main =
        blocked !== null ? (
            blocked.action?.to !== undefined ? (
                <Button asChild>
                    <Link to={inWorkspace(base, blocked.action.to)}>
                        {blocked.action.label}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            ) : blocked.action?.mode !== undefined ? (
                primary(blocked.action.mode, blocked.action.label, () => run(blocked.action?.mode ?? ''))
            ) : null
        ) : sheet.approve !== null ? (
            primary('approve', sheet.approve.label, approve)
        ) : sheet.request !== null && requested === null ? (
            primary('request', sheet.request.label, () => run('request'))
        ) : null;
    const others = sheet.decline !== null || (edit !== null && !editInline);

    return (
        <>
            <SheetHeader>
                <SheetTitle>{sheet.title}</SheetTitle>
                {sheet.summary === null ? null : <SheetDescription>{sheet.summary}</SheetDescription>}
            </SheetHeader>
            <SheetBody className="igr:space-y-5" aria-busy={switching || undefined}>
                {requested === null ? null : (
                    <Callout tone="neutral">
                        {requested.mine ? t('brief.sheet.requestedMine') : t(sheet.approve === null ? 'brief.sheet.requestedOther' : 'brief.sheet.requested', { name: requested.by ?? t('brief.sheet.someone') })}
                    </Callout>
                )}
                {changed ? <Callout tone="info">{t('brief.sheet.changed')}</Callout> : null}
                {blocked === null ? null : <Callout tone="warning">{blocked.text}</Callout>}
                {question === null ? null : (
                    <FixQuestion
                        question={question}
                        value={text}
                        error={answerError}
                        onChange={(next) => {
                            setAnswer(next);
                            setUnanswered(false);
                            if (apply.isError) apply.reset();
                        }}
                    />
                )}
                {sheet.changes.length > 0 ? (
                    <Block title={t('brief.sheet.changes')}>
                        <Changes changes={sheet.changes} />
                    </Block>
                ) : null}
                {sheet.choices.map((choice) => (
                    <div key={choice.name} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <span aria-hidden className="igr:text-support igr:font-semibold igr:text-foreground">
                            {choice.label}
                        </span>
                        <SegmentedControl label={choice.label} value={picks[choice.name] ?? choice.value} onChange={(next) => setPicks({ ...picks, [choice.name]: next })} options={choice.options} />
                    </div>
                ))}
                {sheet.figures.length > 0 ? (
                    <FigureStrip label={t('brief.sheet.facts')}>
                        {sheet.figures.map((figure) => (
                            <FigureItem key={figure.key} label={figure.label} value={figure.value} hint={figure.hint} />
                        ))}
                    </FigureStrip>
                ) : null}
                {sheet.notes.length > 0 || editInline ? (
                    <div className="igr:space-y-1.5 igr:text-support igr:text-muted-foreground">
                        {sheet.notes.map((note) => (
                            <p key={note}>{note}</p>
                        ))}
                        {editInline ? (
                            <Button asChild variant="link" size="sm" className="igr:h-auto igr:p-0">
                                <Link to={inWorkspace(base, edit.to ?? '')}>{edit.label}</Link>
                            </Button>
                        ) : null}
                    </div>
                ) : null}
                {sheet.discount === null ? null : (
                    <Block title={t('discount.title')}>
                        <DiscountLine
                            discount={sheet.discount}
                            name={sheet.title}
                            choice={coupon ?? keptDiscount(sheet.discount.chosen)}
                            onChoice={sheet.approve === null && sheet.request === null ? undefined : setCoupon}
                            base={base}
                        />
                    </Block>
                )}
                {sheet.steps.length > 0 ? (
                    <Block title={t('brief.sheet.steps')}>
                        <Steps steps={sheet.steps} />
                    </Block>
                ) : null}
                {sheet.preview === null ? null : <Block title={t(previewTitle(sheet.preview))}>{writing ? <WritingPreview /> : <FixPreview preview={sheet.preview} business={workspace.name} base={base} />}</Block>}
            </SheetBody>
            {main === null && !others ? null : (
                <Actions error={apply.error === null || answerError !== undefined ? null : errorMessage(apply.error, t)}>
                    {sheet.decline === null ? null : (
                        <Button variant="outline" loading={pending === 'decline'} disabled={pending !== null && pending !== 'decline'} onClick={() => run('decline')}>
                            {sheet.decline.label}
                        </Button>
                    )}
                    {edit === null || editInline ? null : edit.to !== undefined ? (
                        <Button asChild variant="outline">
                            <Link to={inWorkspace(base, edit.to)}>{edit.label}</Link>
                        </Button>
                    ) : (
                        <Button variant="outline" loading={pending === 'edit' || switching} disabled={wrong || (pending !== null && pending !== 'edit')} onClick={() => run('edit')}>
                            {edit.label}
                        </Button>
                    )}
                    {main}
                </Actions>
            )}
            {conflicts.dialog}
        </>
    );
}

export function FixSheet({ pointKey }: { pointKey: string | null }) {
    const navigate = useNavigate();
    const { pathname, search, state } = useLocation() as { pathname: string; search: string; state: unknown };
    // «Contestar la siguiente» prepara el mismo punto otra vez, de cero.
    const [round, setRound] = useState(0);
    const [dirty, setDirty] = useState(false);
    const from = fixState(state);
    const close = () => {
        dropUnsaved();
        // Desde el Inicio, cerrarla es volver atrás: no queda una hoja escondida en el historial.
        if (from !== null) return void navigate(-1);
        const rest = new URLSearchParams(search);
        rest.delete('punto');
        void navigate({ pathname, search: rest.toString() }, { replace: true });
    };
    return (
        <Sheet open={pointKey !== null} onOpenChange={(open) => (open ? undefined : close())}>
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
                {pointKey === null ? null : <Fix key={`${pointKey}:${round}`} pointKey={pointKey} title={from?.title ?? null} onClose={close} onAgain={() => setRound(round + 1)} onDirty={setDirty} />}
            </SheetContent>
        </Sheet>
    );
}
