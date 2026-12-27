import { Ban, Check, Mail } from 'lucide-react';
import { type KeyboardEvent, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useIgnoreNotice, useNoticeWords, useTeach, useTeachCheck } from './api';
import { fieldAt, touchWord, without } from './model';
import { type Marks, type NoticeWord, type NoticeWords, TEACH_FIELDS, type TeachField, type WaitingNotice } from './types';

/** Cada dato con su color, que además lleva su nombre: el color nunca va solo. */
const TONE: Record<TeachField, string> = {
    amount: 'igr:bg-success-soft igr:text-foreground igr:ring-1 igr:ring-success-line igr:ring-inset',
    payer: 'igr:bg-brand-soft igr:text-foreground igr:ring-1 igr:ring-primary/30 igr:ring-inset',
    time: 'igr:bg-info-soft igr:text-foreground igr:ring-1 igr:ring-info-line igr:ring-inset',
    reference: 'igr:bg-warning-soft igr:text-foreground igr:ring-1 igr:ring-warning-line igr:ring-inset',
};

/**
 * «Enséñanos este aviso» (0.96.0, docs/diseno/correo-que-entra.md §5): el correo del banco tal cual, en texto; la persona toca el valor y, si está,
 * quién pagó. La app dice lo que entendió y nada se guarda hasta que diga que está bien.
 */
export function TeachSheet({ notice, onClose }: { notice: WaitingNotice; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const words = useNoticeWords(workspace.id, notice.id);
    const [marks, setMarks] = useState<Marks>({});
    const [field, setField] = useState<TeachField>('amount');
    const [value, setValue] = useState<string | null>(null);
    const [name, setName] = useState(notice.bank ?? notice.from_name ?? '');
    const [ignoring, setIgnoring] = useState(false);
    const check = useTeachCheck(workspace.id, notice.id, marks, value);
    const teach = useTeach(workspace.id, notice.id);
    const ignore = useIgnoreNotice(workspace.id);
    // Lo último que se marcó no se pudo leer: no sirve lo que se había entendido antes.
    const refused = marks.amount !== undefined ? check.error : null;
    const said = marks.amount !== undefined && refused === null ? (check.data?.data ?? null) : null;
    const money = (v: string) => formatMoney(v, said?.currency ?? workspace.currency, workspace.locale);
    const all = words.data?.data.lines.flat() ?? [];
    const textOf = (f: TeachField): string => {
        const at = marks[f];
        return at === undefined ? '' : all.slice(at[0], at[1] + 1).map((w, k) => (k > 0 && w.spaced ? ` ${w.text}` : w.text)).join('');
    };
    const touch = (i: number) => {
        setMarks((m) => touchWord(m, field, i));
        if (field !== 'amount') return;
        setValue(null);
        // El valor es una sola palabra: lo que sigue es quién pagó.
        if (marks.amount?.[0] !== i && marks.payer === undefined) setField('payer');
    };
    const read: Record<TeachField, string | null> = {
        amount: said?.amount != null ? money(said.amount) : null,
        payer: said?.payer ?? null,
        time: said?.time != null ? formatDateTime(said.time, workspace.locale) : null,
        reference: said?.reference ?? null,
    };
    const save = () =>
        teach.mutate(
            { fields: marks, ...(value !== null ? { value } : {}), ...(notice.bank === null && name.trim() !== '' ? { name: name.trim() } : {}) },
            {
                onSuccess: ({ read: n }) => {
                    toast.success(t('bankNotices.teach.saved'), n > 0 ? t('bankNotices.teach.read', { count: n }) : undefined);
                    onClose();
                },
            },
        );

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent className="igr:sm:max-w-xl" dirty={marks.amount !== undefined || undefined}>
                <SheetHeader>
                    <SheetTitle>{notice.bank !== null ? t('bankNotices.teach.titleBank', { bank: notice.bank }) : t('bankNotices.teach.title')}</SheetTitle>
                    <SheetDescription>{t('bankNotices.teach.lead')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-5">
                    {blockedByError(words) ? <ErrorState error={words.error} onRetry={() => void words.refetch()} /> : null}
                    {words.isPending ? <Skeleton className="igr:h-64 igr:w-full" /> : null}
                    {words.data ? (
                        <>
                            <div className="igr:space-y-2">
                                <SegmentedControl value={field} onChange={setField} label={t('bankNotices.teach.field')} options={TEACH_FIELDS.map((f) => ({ value: f, label: t(`bankNotices.teach.${f}`) }))} />
                                <p className="igr:text-support igr:text-muted-foreground" aria-live="polite">
                                    {t(`bankNotices.teach.hint.${field}`)}
                                </p>
                            </div>
                            <Letter words={words.data.data} marks={marks} field={field} onTouch={touch} />
                            <section aria-labelledby="aviso-entendido" className="igr:space-y-3">
                                <h3 id="aviso-entendido" className="igr:text-heading igr:font-semibold">
                                    {t('bankNotices.teach.understood')}
                                </h3>
                                {refused !== null ? <Callout tone="warning">{errorMessage(refused, t)}</Callout> : null}
                                {said !== null && said.options.length > 0 ? (
                                    <fieldset className="igr:space-y-2">
                                        <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('bankNotices.teach.twoWays', { text: textOf('amount') })}</legend>
                                        {said.options.map((o) => (
                                            <ChoiceCard key={o} size="sm" name="aviso-valor" value={o} checked={value === o} onChange={setValue} title={money(o)} />
                                        ))}
                                    </fieldset>
                                ) : null}
                                <dl className="igr:divide-y igr:text-support">
                                    {TEACH_FIELDS.map((f) => (
                                        <div key={f} className="igr:flex igr:min-h-10 igr:items-center igr:gap-3 igr:py-1.5">
                                            <dt className="igr:w-28 igr:shrink-0 igr:text-muted-foreground">{t(`bankNotices.teach.${f}`)}</dt>
                                            <dd className={cn('igr:min-w-0 igr:flex-1 igr:break-words', f === 'amount' ? 'igr:font-semibold igr:tabular-nums' : 'igr:font-medium', read[f] === null && 'igr:font-normal igr:text-muted-foreground')}>
                                                {read[f] ?? (marks[f] !== undefined ? textOf(f) : t(f === 'amount' ? 'bankNotices.teach.missing' : 'bankNotices.teach.none'))}
                                            </dd>
                                            {marks[f] !== undefined ? (
                                                <dd>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        aria-label={`${t('bankNotices.teach.clear')}: ${t(`bankNotices.teach.${f}`)}`}
                                                        onClick={() => {
                                                            setMarks((m) => without(m, f));
                                                            setField(f);
                                                        }}
                                                    >
                                                        {t('bankNotices.teach.clear')}
                                                    </Button>
                                                </dd>
                                            ) : null}
                                        </div>
                                    ))}
                                </dl>
                                {said?.doubts ? <Callout tone="warning">{t('bankNotices.teach.doubt')}</Callout> : null}
                                {notice.bank === null ? (
                                    <Field label={t('bankNotices.teach.name')} hint={t('bankNotices.teach.nameHint', { domain: notice.domain })}>
                                        {(f) => <Input {...f} maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />}
                                    </Field>
                                ) : null}
                                {teach.error !== null ? <Callout tone="danger">{errorMessage(teach.error, t)}</Callout> : null}
                            </section>
                        </>
                    ) : null}
                </SheetBody>
                <SheetFooter>
                    <Button type="button" variant="ghost" onClick={() => setIgnoring(true)}>
                        <Ban aria-hidden />
                        {t('bankNotices.teach.ignore')}
                    </Button>
                    <Button type="button" loading={teach.isPending} disabled={said?.amount == null || check.isPlaceholderData || (notice.bank === null && name.trim() === '')} onClick={save}>
                        <Check aria-hidden />
                        {t('bankNotices.teach.save')}
                    </Button>
                </SheetFooter>
                <ConfirmDialog
                    open={ignoring}
                    onOpenChange={setIgnoring}
                    title={t('bankNotices.teach.ignoreTitle')}
                    description={t('bankNotices.teach.ignoreBody')}
                    confirmLabel={t('bankNotices.teach.ignoreConfirm')}
                    loading={ignore.isPending}
                    onConfirm={() =>
                        ignore.mutate(notice.id, {
                            onSuccess: () => {
                                toast.success(t('bankNotices.teach.ignored'));
                                onClose();
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                />
            </SheetContent>
        </Sheet>
    );
}

/**
 * El correo, palabra por palabra. Con el teclado se entra una vez con Tab y se recorre con las flechas (un correo tiene cientos de palabras); los
 * números que parecen un valor van subrayados para encontrarlos rápido.
 */
function Letter({ words, marks, field, onTouch }: { words: NoticeWords; marks: Marks; field: TeachField; onTouch: (i: number) => void }) {
    const { t } = useTranslation();
    const box = useRef<HTMLDivElement>(null);
    const flat = words.lines.flat();
    const [at, setAt] = useState(() => flat.find((w) => w.amount)?.i ?? 0);
    const go = (e: KeyboardEvent) => {
        const step = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 5, ArrowUp: -5 }[e.key];
        const next = step !== undefined ? Math.min(Math.max(at + step, 0), flat.length - 1) : e.key === 'Home' ? 0 : e.key === 'End' ? flat.length - 1 : null;
        if (next === null) return;
        e.preventDefault();
        setAt(next);
        box.current?.querySelector<HTMLElement>(`[data-word="${next}"]`)?.focus();
    };
    const word = (w: NoticeWord, k: number) => {
        const of = fieldAt(marks, w.i);
        return (
            <span key={w.i}>
                {k > 0 && w.spaced ? ' ' : null}
                <button
                    type="button"
                    data-word={w.i}
                    tabIndex={w.i === at ? 0 : -1}
                    aria-pressed={of !== null}
                    aria-label={of !== null ? `${w.text} (${t(`bankNotices.teach.${of}`)})` : undefined}
                    onFocus={() => setAt(w.i)}
                    onClick={() => onTouch(w.i)}
                    className={cn(
                        'igr:cursor-pointer igr:rounded-sm igr:px-0.5 igr:text-left igr:break-all igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:pointer-coarse:py-1.5',
                        of !== null ? TONE[of] : w.amount && field === 'amount' ? 'igr:font-medium igr:underline igr:decoration-dotted igr:underline-offset-4' : null,
                    )}
                >
                    {w.text}
                </button>
            </span>
        );
    };
    return (
        <div className="igr:rounded-xl igr:bg-muted/60 igr:p-4">
            <p className="igr:mb-2 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                <Mail className="igr:size-3.5" aria-hidden />
                {t('bankNotices.teach.mail')}
            </p>
            {/* Las flechas pasan de una palabra (un botón) a otra. */}
            <div ref={box} role="group" aria-label={t('bankNotices.teach.mail')} onKeyDown={go} className="igr:max-h-80 igr:space-y-1 igr:overflow-y-auto igr:text-body igr:leading-7">
                {words.lines.map((line, n) => (
                    <p key={line[0]?.i} className={n === 0 && words.subject !== null ? 'igr:mb-2 igr:border-b igr:pb-2 igr:font-medium' : undefined}>
                        {n === 0 && words.subject !== null ? <span className="igr:font-normal igr:text-muted-foreground">{t('bankNotices.teach.subject')}: </span> : null}
                        {line.map(word)}
                    </p>
                ))}
            </div>
        </div>
    );
}
