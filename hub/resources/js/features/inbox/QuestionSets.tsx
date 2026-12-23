import { ArrowDown, ArrowUp, ListChecks, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ListInput } from '@/components/ui/list-input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { type ContactField, useContactFields } from '@/features/contacts/fields';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useQuestionSetActions, useQuestionSets } from './api';
import { draftCost, draftProblems, fieldsFor, MAX_QUESTIONS, moveQuestion, newQuestion, QUESTION_TYPES, SET_LIMITS, type SetDraft, setDraft, suggestShortcut } from './chatActions';
import type { ChatQuestion, ChatQuestionSet, ChatQuestionType } from './types';

/** Los ejemplos para empezar, para cualquier negocio (el que cotiza, el que atiende con cita, el que envía y el que da soporte): el tipo de cada pregunta y si se puede saltar. Los textos están en `chat-actions.json`. */
const EXAMPLES = {
    quote: [
        ['text', false],
        ['text', false],
        ['text', false],
        ['text', true],
    ],
    visit: [
        ['yes_no', false],
        ['text', false],
        ['text', true],
    ],
    delivery: [
        ['text', false],
        ['text', false],
        ['text', false],
        ['text', true],
    ],
    support: [
        ['text', false],
        ['text', false],
        ['text', true],
    ],
} satisfies Record<string, [ChatQuestionType, boolean][]>;

/**
 * «Preguntas para pedir datos» en Ajustes de Conversaciones (0.79.0, acciones-chat-citas-pago.md §3.4): los juegos que
 * «Pedir datos» le hace a la persona, una pregunta por mensaje.
 */
export function QuestionSetsCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const sets = useQuestionSets(workspace.id);
    const { remove } = useQuestionSetActions(workspace.id);
    const [editing, setEditing] = useState<{ id: string | null; draft: SetDraft } | null>(null);
    const [deleting, setDeleting] = useState<ChatQuestionSet | null>(null);
    const example = (key: keyof typeof EXAMPLES): SetDraft => {
        const text = (part: string) => t(`chatActions.sets.example.${key}.${part}`);
        const questions = EXAMPLES[key].map(([type, optional], i) => newQuestion(text(`q${i + 1}`), type, optional));
        return { name: text('name'), shortcut: text('shortcut'), intro: text('intro'), outro: text('outro'), questions, active: true };
    };

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('chatActions.sets.title')}
                description={t('chatActions.sets.help')}
                action={
                    canManage ? (
                        <Button size="sm" variant="outline" onClick={() => setEditing({ id: null, draft: setDraft() })}>
                            <Plus aria-hidden />
                            {t('chatActions.sets.add')}
                        </Button>
                    ) : null
                }
            />
            {blockedByError(sets) ? (
                <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <ErrorState error={sets.error} onRetry={() => void sets.refetch()} />
                </div>
            ) : null}
            {sets.isPending ? <Skeleton className="igr:mx-4 igr:mb-4 igr:h-14 igr:sm:mx-5" /> : null}
            <div>
                {canManage && sets.data?.length === 0 ? (
                    <div className="igr:space-y-2 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                        <p className="igr:text-support igr:text-muted-foreground">{t('chatActions.sets.examples')}</p>
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            {(Object.keys(EXAMPLES) as (keyof typeof EXAMPLES)[]).map((key) => (
                                <Button key={key} size="sm" variant="outline" className="igr:h-auto igr:min-h-8 igr:max-w-full igr:whitespace-normal" onClick={() => setEditing({ id: null, draft: example(key) })}>
                                    {t('chatActions.sets.useExample', { name: t(`chatActions.sets.example.${key}.name`) })}
                                </Button>
                            ))}
                        </div>
                    </div>
                ) : null}
                <div className={(sets.data ?? []).length > 0 ? CARD_ROWS : undefined}>
                    {(sets.data ?? []).map((set) => (
                        <div key={set.id} className={CARD_ROW} data-testid="question-set">
                            <ListChecks className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:font-medium">
                                    <span className="igr:min-w-0 igr:break-words">{set.name}</span>
                                    {set.active ? null : <Badge variant="secondary">{t('chatActions.sets.off')}</Badge>}
                                </p>
                                <p className="igr:text-caption igr:break-words igr:text-muted-foreground">
                                    /{set.shortcut} · {t('chatActions.sets.count', { count: set.questions.length })}
                                </p>
                            </div>
                            {canManage ? (
                                <>
                                    <Button size="icon" variant="ghost" aria-label={t('chatActions.sets.edit', { name: set.name })} onClick={() => setEditing({ id: set.id, draft: setDraft(set) })}>
                                        <Pencil aria-hidden />
                                    </Button>
                                    <Button size="icon" variant="ghost" aria-label={t('chatActions.sets.remove', { name: set.name })} onClick={() => setDeleting(set)}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                </>
                            ) : null}
                        </div>
                    ))}
                </div>
            </div>
            {editing ? <SetDialog id={editing.id} initial={editing.draft} onClose={() => setEditing(null)} /> : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(o) => (o ? undefined : setDeleting(null))}
                title={t('chatActions.sets.removeTitle', { name: deleting?.name ?? '' })}
                description={t('chatActions.sets.removeHelp')}
                confirmLabel={t('chatActions.sets.removeConfirm')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, {
                        onSuccess: () => {
                            toast.success(t('chatActions.sets.removed'));
                            setDeleting(null);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </Card>
    );
}

function SetDialog({ id, initial, onClose }: { id: string | null; initial: SetDraft; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { save } = useQuestionSetActions(workspace.id);
    const fields = useContactFields(workspace.id).data?.data ?? [];
    const [draft, setDraftState] = useState(initial);
    const [touched, setTouched] = useState(false);
    // Las filas se mueven y se quitan: cada una con su llave, para que lo escrito no salte de una a otra.
    const [keys, setKeys] = useState(() => initial.questions.map((_, i) => i));
    // El atajo sigue al nombre mientras no se escriba uno propio.
    const [ownShortcut, setOwnShortcut] = useState(initial.shortcut !== '');
    const set = (patch: Partial<SetDraft>) => setDraftState((d) => ({ ...d, ...patch }));
    const problems = draftProblems(draft);
    // Lo que dice el hub (una pregunta por la cédula, un atajo repetido) sale junto al campo, como lo de aquí.
    const refused = isApiError(save.error) ? save.error.fieldErrors : {};
    const problem = (field: string) => refused[field] ?? (touched && problems[field] ? t(`chatActions.sets.problems.${problems[field]}`) : undefined);
    const placed = Object.keys(refused).some((k) => /^(name|shortcut|questions\.\d+\.(text|options|field|type))$/.test(k));

    const change = (index: number, patch: Partial<ChatQuestion>) => set({ questions: draft.questions.map((q, i) => (i === index ? { ...q, ...patch } : q)) });
    const submit = () => {
        setTouched(true);
        if (Object.keys(problems).length > 0) return;
        const text = (value: string) => (value.trim() === '' ? null : value.trim());
        save.mutate(
            {
                id,
                name: draft.name.trim(),
                shortcut: draft.shortcut,
                intro: text(draft.intro),
                outro: text(draft.outro),
                active: draft.active,
                questions: draft.questions.map((q) => ({ ...q, text: q.text.trim(), options: q.type === 'choice' ? q.options : [] })),
            },
            {
                onSuccess: () => {
                    toast.success(t('chatActions.sets.saved'));
                    onClose();
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => (o ? undefined : onClose())}>
            <DialogContent className="igr:max-w-xl igr:max-sm:p-4">
                <DialogHeader>
                    <DialogTitle>{t(id ? 'chatActions.sets.editTitle' : 'chatActions.sets.newTitle')}</DialogTitle>
                    <DialogDescription>{t('chatActions.sets.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    noValidate
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!save.isPending) submit();
                    }}
                >
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1">
                            <Label htmlFor="qs-name">{t('chatActions.sets.name')}</Label>
                            <Input
                                id="qs-name"
                                maxLength={SET_LIMITS.name}
                                placeholder={t('chatActions.sets.namePlaceholder')}
                                value={draft.name}
                                onChange={(e) => set({ name: e.target.value, ...(ownShortcut ? {} : { shortcut: suggestShortcut(e.target.value) }) })}
                            />
                            <FieldError message={problem('name')} />
                        </div>
                        <div className="igr:space-y-1">
                            <Label htmlFor="qs-shortcut">{t('chatActions.sets.shortcut')}</Label>
                            <Input
                                id="qs-shortcut"
                                maxLength={SET_LIMITS.shortcut}
                                autoCapitalize="none"
                                value={draft.shortcut}
                                onChange={(e) => {
                                    setOwnShortcut(true);
                                    set({ shortcut: e.target.value.toLowerCase().replace(/^\//, '') });
                                }}
                            />
                            {draft.shortcut !== '' ? <p className="igr:text-caption igr:break-all igr:text-muted-foreground">{t('chatActions.sets.shortcutHelp', { shortcut: draft.shortcut })}</p> : null}
                            <FieldError message={problem('shortcut')} />
                        </div>
                    </div>
                    <Message id="qs-intro" label={t('chatActions.sets.intro')} value={draft.intro} error={refused.intro} onChange={(intro) => set({ intro })} />
                    <div className="igr:space-y-2">
                        <p className="igr:text-support igr:font-medium">{t('chatActions.sets.questions')}</p>
                        {draft.questions.map((q, i) => (
                            <QuestionRow
                                key={keys[i]}
                                index={i}
                                count={draft.questions.length}
                                question={q}
                                fields={fields}
                                problem={(field) => problem(`questions.${i}.${field}`)}
                                onChange={(patch) => change(i, patch)}
                                onMove={(delta) => {
                                    set({ questions: moveQuestion(draft.questions, i, delta) });
                                    setKeys((k) => k.map((v, at) => (at === i ? (k[i + delta] ?? v) : at === i + delta ? (k[i] ?? v) : v)));
                                }}
                                onRemove={() => {
                                    set({ questions: draft.questions.filter((_, at) => at !== i) });
                                    setKeys((k) => k.filter((_, at) => at !== i));
                                }}
                            />
                        ))}
                        <FieldError message={problem('questions')} />
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={draft.questions.length >= MAX_QUESTIONS}
                            onClick={() => {
                                set({ questions: [...draft.questions, newQuestion()] });
                                setKeys((k) => [...k, Math.max(-1, ...k) + 1]);
                            }}
                        >
                            <Plus aria-hidden />
                            {t('chatActions.sets.addQuestion')}
                        </Button>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('chatActions.sets.safety')}</p>
                    </div>
                    <Message id="qs-outro" label={t('chatActions.sets.outro')} value={draft.outro} error={refused.outro} onChange={(outro) => set({ outro })} />
                    <Switch size="sm" checked={draft.active} onCheckedChange={(active) => set({ active })} label={t('chatActions.sets.active')} />
                    <Callout tone="neutral">{t('chatActions.sets.cost', { count: draftCost(draft) })}</Callout>
                    {save.isError && !placed ? <Callout tone="danger">{errorMessage(save.error, t)}</Callout> : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending}>
                            {t('chatActions.sets.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Message({ id, label, value, error, onChange }: { id: string; label: string; value: string; error: string | undefined; onChange: (value: string) => void }) {
    return (
        <div className="igr:space-y-1">
            <Label htmlFor={id}>{label}</Label>
            <Textarea id={id} rows={2} className="igr:min-h-16" maxLength={SET_LIMITS.message} value={value} onChange={(e) => onChange(e.target.value)} />
            <FieldError message={error} />
        </div>
    );
}

function QuestionRow({
    index,
    count,
    question: q,
    fields,
    problem,
    onChange,
    onMove,
    onRemove,
}: {
    index: number;
    count: number;
    question: ChatQuestion;
    fields: ContactField[];
    problem: (field: string) => string | undefined;
    onChange: (patch: Partial<ChatQuestion>) => void;
    onMove: (delta: -1 | 1) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const n = index + 1;
    const id = `qs-q${index}`;
    const available = fieldsFor(q.type, fields);
    const enumOptions = q.type === 'choice' ? available.find((f) => f.key === q.field)?.options : undefined;
    return (
        <fieldset className="igr:space-y-2 igr:rounded-lg igr:border igr:p-2.5" data-testid="question-row">
            <legend className="igr:sr-only">{t('chatActions.sets.questionN', { n })}</legend>
            <div className="igr:flex igr:items-center igr:gap-1">
                <span className="igr:flex-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('chatActions.sets.questionN', { n })}</span>
                <Button type="button" size="icon" variant="ghost" className="igr:size-7" disabled={index === 0} aria-label={t('chatActions.sets.up', { n })} onClick={() => onMove(-1)}>
                    <ArrowUp aria-hidden />
                </Button>
                <Button type="button" size="icon" variant="ghost" className="igr:size-7" disabled={index === count - 1} aria-label={t('chatActions.sets.down', { n })} onClick={() => onMove(1)}>
                    <ArrowDown aria-hidden />
                </Button>
                <Button type="button" size="icon" variant="ghost" className="igr:size-7" aria-label={t('chatActions.sets.removeQuestion', { n })} onClick={onRemove}>
                    <Trash2 aria-hidden />
                </Button>
            </div>
            <div className="igr:space-y-1">
                <Label htmlFor={`${id}-text`}>{t('chatActions.sets.text')}</Label>
                <Textarea id={`${id}-text`} rows={2} className="igr:min-h-14" maxLength={SET_LIMITS.text} value={q.text} onChange={(e) => onChange({ text: e.target.value })} />
                <FieldError message={problem('text')} />
            </div>
            <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                <div className="igr:space-y-1">
                    <Label htmlFor={`${id}-type`}>{t('chatActions.sets.type')}</Label>
                    {/* Al cambiar el tipo, el campo de antes ya no sirve: cada tipo se guarda en campos del mismo tipo. */}
                    <Select id={`${id}-type`} value={q.type} onChange={(e) => onChange({ type: e.target.value as ChatQuestionType, field: null, options: [] })}>
                        {QUESTION_TYPES.map((type) => (
                            <option key={type} value={type}>
                                {t(`chatActions.sets.types.${type}`)}
                            </option>
                        ))}
                    </Select>
                    <FieldError message={problem('type')} />
                </div>
                {q.type === 'email' ? (
                    <p className="igr:self-end igr:text-caption igr:text-muted-foreground">{t('chatActions.sets.emailHelp')}</p>
                ) : (
                    <div className="igr:space-y-1">
                        <Label htmlFor={`${id}-field`}>{t('chatActions.sets.field')}</Label>
                        <Select
                            id={`${id}-field`}
                            value={q.field ?? ''}
                            onChange={(e) => {
                                const field = available.find((f) => f.key === e.target.value);
                                // Con un campo de lista, solo se puede responder algo que ese campo acepte: llegan puestas las suyas.
                                onChange({ field: field?.key ?? null, ...(q.type === 'choice' && field ? { options: (field.options ?? []).slice(0, SET_LIMITS.options) } : {}) });
                            }}
                        >
                            <option value="">{t('chatActions.sets.onlySummary')}</option>
                            {available.map((f) => (
                                <option key={f.key} value={f.key}>
                                    {f.label}
                                </option>
                            ))}
                        </Select>
                        <FieldError message={problem('field')} />
                    </div>
                )}
            </div>
            {q.type === 'choice' ? (
                <div className="igr:space-y-1">
                    <Label htmlFor={`${id}-options`}>{t('chatActions.sets.options')}</Label>
                    <ListInput id={`${id}-options`} placeholder={t('chatActions.sets.optionsPlaceholder')} value={q.options} onValueChange={(options) => onChange({ options })} />
                    {enumOptions ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{t('chatActions.sets.optionsFromField', { list: enumOptions.join(', ') })}</p> : null}
                    <FieldError message={problem('options')} />
                </div>
            ) : null}
            <label className="igr:inline-flex igr:cursor-pointer igr:items-center igr:gap-2 igr:py-1 igr:text-support">
                <Checkbox checked={q.optional} onChange={(e) => onChange({ optional: e.target.checked })} />
                {t('chatActions.sets.optional')}
            </label>
        </fieldset>
    );
}
