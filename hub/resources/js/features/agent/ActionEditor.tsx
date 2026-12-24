import { ArrowLeft, ArrowRight, FlaskConical, KeyRound, Pause, Play, Plus, ShieldAlert, Trash2, X } from 'lucide-react';
import { type ReactNode, useId, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { FieldGroup } from '@/components/ui/field-group';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { GuideHelpContext, useGuideHelp } from '@/features/guides/help';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { ActionStatusBadge, DownCallout } from './ActionDown';
import {
    ACTION_LIMITS,
    type ActionDraft,
    type ActionProblem,
    type ActionTestResponse,
    type AgentAction,
    actionPayload,
    actionProblems,
    activationBlock,
    allowedNames,
    AUTH_TYPES,
    CHAT_VARIABLES,
    draftOf,
    EDITOR_STEPS,
    type EditorStep,
    emptyField,
    emptySecret,
    errorKey,
    FIELD_TYPES,
    type FieldDraft,
    hasBody,
    HTTP_METHODS,
    insertText,
    missingSamples,
    outgoingData,
    parseOptions,
    sampleValues,
    secretMovesTo,
    slugKey,
    stepOfPath,
    stepsWithProblems,
    uniqueKey,
    valueText,
} from './actions';
import { useActionStatus, useDeleteAction, useSaveAction, useTestAction } from './actionsApi';

/*
 * El editor de una acción (0.22.0, docs/diseno/acciones-revisor.md §2): una hoja lateral con cinco pasos cortos — qué
 * hace y cuándo, los datos que necesita, la llamada, la respuesta y probar. Lo que no se puede guardar se dice en
 * palabras antes de mandarlo (la misma validación que el hub, en `actions.ts`); el secreto nunca vuelve a mostrarse.
 */

/** Lo que el hub manda en un 422 o lo que vimos aquí, en palabras; los de «falta» se callan hasta intentar guardar. */
const QUIET = new Set(['required', 'secretRequired', 'optionsRequired']);

export function ActionEditor({
    action,
    initialStep = 'what',
    variables,
    canManage,
    onClose,
}: {
    action: AgentAction | null;
    initialStep?: EditorStep;
    variables: string[];
    canManage: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAction(workspace.id);
    const status = useActionStatus(workspace.id);
    const remove = useDeleteAction(workspace.id);
    const [current, setCurrent] = useState<AgentAction | null>(action);
    const [draft, setDraft] = useState<ActionDraft>(() => draftOf(action));
    const [step, setStep] = useState<EditorStep>(initialStep);
    const stepBox = useStepFocus<HTMLFieldSetElement>(step);
    const [showAll, setShowAll] = useState(false);
    const [serverErrors, setServerErrors] = useState<Record<string, string>>({});
    const [confirmDelete, setConfirmDelete] = useState(false);
    const reasonId = useId();
    const vars: readonly string[] = variables.length > 0 ? variables : CHAT_VARIABLES;
    const problems = useMemo(() => actionProblems(draft, vars, current), [draft, vars, current]);
    const baseline = useMemo(() => JSON.stringify(actionPayload(draftOf(current))), [current]);
    const dirty = current === null || JSON.stringify(actionPayload(draft)) !== baseline;
    const block = activationBlock(current, dirty);
    const readOnly = !canManage;
    const withProblems = stepsWithProblems(problems);

    const set = (patch: Partial<ActionDraft>) => setDraft((d) => ({ ...d, ...patch }));
    /** El problema de un campo en palabras (el del hub primero), o nada. */
    const problemAt = (path: string): string | undefined => {
        if (serverErrors[path]) return serverErrors[path];
        const p: ActionProblem | undefined = problems[path];
        if (!p) return undefined;
        if (!showAll && QUIET.has(p.key)) return undefined;
        return t(`agent.actions.problems.${p.key}`, p.values ?? {});
    };

    const submit = (then?: (a: AgentAction) => void) => {
        if (Object.keys(problems).length > 0) {
            setShowAll(true);
            const first = withProblems[0];
            if (first) setStep(first);
            toast.error(t('agent.actions.fixFirst'));
            return;
        }
        setServerErrors({});
        save.mutate(
            { id: current?.id, payload: actionPayload(draft) },
            {
                onSuccess: (saved) => {
                    setCurrent(saved);
                    setDraft(draftOf(saved));
                    setShowAll(false);
                    toast.success(t(saved.status === 'draft' && current?.status === 'active' ? 'agent.actions.savedBackToDraft' : 'agent.actions.saved'));
                    then?.(saved);
                },
                onError: (e) => {
                    if (isApiError(e, 'validation')) {
                        setServerErrors(e.fieldErrors);
                        const first = Object.keys(e.fieldErrors)[0];
                        if (first) setStep(stepOfPath(first));
                    }
                    toast.error(errorMessage(e, t));
                },
            },
        );
    };

    const changeStatus = (to: 'activate' | 'pause') => {
        if (!current) return;
        status.mutate(
            { id: current.id, to },
            {
                onSuccess: (a) => {
                    setCurrent(a);
                    toast.success(t(to === 'activate' ? 'agent.actions.activated' : 'agent.actions.paused'));
                },
                onError: (e) => toast.error(isApiError(e) && e.code === 'untested' ? t('agent.actions.block.untested') : errorMessage(e, t)),
            },
        );
    };

    /** La prueba queda en la acción: con una correcta de esta versión ya se puede activar y, si estaba fallando, vuelve (0.87.0). */
    const onTested = (r: ActionTestResponse) => {
        const down = r.action ? (r.action.down ?? null) : (current?.down ?? null);
        if (current?.down && down === null) toast.success(t('agent.actions.down.back', { name: current.name }));
        setCurrent((c) =>
            c ? { ...c, down, tested_at: new Date().toISOString(), tested_current: true, test_result: { ok: r.ok, http_status: r.http_status, ms: r.ms, error: r.error, preview: r.preview ?? null } } : c,
        );
    };

    const index = EDITOR_STEPS.indexOf(step);
    const prev = EDITOR_STEPS[index - 1];
    const next = EDITOR_STEPS[index + 1];

    return (
        <Sheet open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <SheetContent side="right" dirty={(current !== null && dirty) || undefined} className="igr:w-full igr:sm:max-w-2xl">
                <SheetHeader>
                    <SheetTitle className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <span className="igr:min-w-0 igr:break-words">{current ? current.name : t('agent.actions.newTitle')}</span>
                        {current ? <ActionStatusBadge a={current} /> : null}
                        {dirty && current ? <Badge variant="warning">{t('agent.actions.unsaved')}</Badge> : null}
                    </SheetTitle>
                    <SheetDescription>{t('agent.actions.sheetHelp')}</SheetDescription>
                </SheetHeader>
                <nav aria-label={t('agent.actions.steps.label')} className="igr:border-b igr:px-5 igr:py-2">
                    <ol className="igr:flex igr:gap-1 igr:overflow-x-auto igr:scrollbar-none">
                        {EDITOR_STEPS.map((s, i) => {
                            const flagged = showAll && withProblems.includes(s);
                            return (
                                <li key={s} className="igr:shrink-0">
                                    <button
                                        type="button"
                                        aria-current={s === step ? 'step' : undefined}
                                        onClick={() => setStep(s)}
                                        className={cn(
                                            'igr:inline-flex igr:h-8 igr:items-center igr:gap-1.5 igr:rounded-full igr:px-2.5 igr:text-caption igr:font-medium igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                            s === step ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                                        )}
                                    >
                                        <span
                                            className={cn(
                                                'igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded-full igr:text-caption igr:tabular-nums',
                                                flagged ? 'igr:bg-destructive igr:text-destructive-foreground' : s === step ? 'igr:bg-primary igr:text-primary-foreground' : 'igr:bg-muted',
                                            )}
                                        >
                                            {i + 1}
                                        </span>
                                        {t(`agent.actions.steps.${s}`)}
                                        {flagged ? <span className="igr:sr-only">{t('agent.actions.steps.hasProblems')}</span> : null}
                                    </button>
                                </li>
                            );
                        })}
                    </ol>
                </nav>
                <SheetBody className="igr:space-y-4">
                    {current?.down ? <DownCallout down={current.down} /> : null}
                    <fieldset ref={stepBox} disabled={readOnly} className="igr:min-w-0 igr:space-y-4">
                        <legend className="igr:sr-only">{t(`agent.actions.steps.${step}`)}</legend>
                        {step === 'what' ? <WhatStep draft={draft} set={set} isNew={current === null} vars={vars} problemAt={problemAt} /> : null}
                        {step === 'data' ? <DataStep draft={draft} set={set} problemAt={problemAt} /> : null}
                        {step === 'call' ? <CallStep draft={draft} set={set} saved={current} vars={vars} problemAt={problemAt} /> : null}
                        {step === 'response' ? <ResponseStep draft={draft} set={set} vars={vars} problemAt={problemAt} /> : null}
                    </fieldset>
                    {step === 'test' ? (
                        <TestStep draft={draft} set={set} saved={current} dirty={dirty} readOnly={readOnly} problemAt={problemAt} onSaveFirst={(then) => submit(then)} onTested={onTested} />
                    ) : null}
                    <div className="igr:flex igr:justify-between igr:gap-2 igr:pt-2">
                        {prev ? (
                            <Button type="button" variant="ghost" size="sm" onClick={() => setStep(prev)}>
                                <ArrowLeft aria-hidden />
                                {t(`agent.actions.steps.${prev}`)}
                            </Button>
                        ) : (
                            <span />
                        )}
                        {next ? (
                            <Button type="button" variant="outline" size="sm" onClick={() => setStep(next)}>
                                {t(`agent.actions.steps.${next}`)}
                                <ArrowRight aria-hidden />
                            </Button>
                        ) : null}
                    </div>
                </SheetBody>
                {canManage ? (
                    <SheetFooter className="igr:items-center">
                        {current ? (
                            <Button type="button" variant="ghost" className="igr:mr-auto igr:text-destructive" onClick={() => setConfirmDelete(true)}>
                                <Trash2 aria-hidden />
                                {t('agent.actions.delete')}
                            </Button>
                        ) : null}
                        {current?.status === 'active' ? (
                            <Button type="button" variant="outline" loading={status.isPending} onClick={() => changeStatus('pause')}>
                                <Pause aria-hidden />
                                {t('agent.actions.pause')}
                            </Button>
                        ) : current ? (
                            <Button type="button" variant="outline" disabled={block !== null} loading={status.isPending} aria-describedby={block ? reasonId : undefined} onClick={() => changeStatus('activate')}>
                                <Play aria-hidden />
                                {t('agent.actions.activate')}
                            </Button>
                        ) : null}
                        <Button type="button" loading={save.isPending} disabled={!dirty} onClick={() => submit()}>
                            {t(current ? 'agent.actions.save' : 'agent.actions.create')}
                        </Button>
                        {block !== null && current?.status !== 'active' ? (
                            <p id={reasonId} className="igr:w-full igr:text-right igr:text-caption igr:text-muted-foreground">
                                {t(`agent.actions.block.${block}`)}
                            </p>
                        ) : null}
                    </SheetFooter>
                ) : null}
            </SheetContent>
            {current ? (
                <ConfirmDialog
                    open={confirmDelete}
                    onOpenChange={setConfirmDelete}
                    tone="danger"
                    title={t('agent.actions.deleteTitle', { name: current.name })}
                    description={t('agent.actions.deleteBody')}
                    confirmLabel={t('agent.actions.delete')}
                    loading={remove.isPending}
                    onConfirm={() =>
                        remove.mutate(current.id, {
                            onSuccess: () => {
                                setConfirmDelete(false);
                                toast.success(t('agent.actions.deleted'));
                                onClose();
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                />
            ) : null}
        </Sheet>
    );
}

type ProblemAt = (path: string) => string | undefined;
type SetDraft = (patch: Partial<ActionDraft>) => void;

/** Una de la lista (Slack, Zapier) cuya dirección es la clave: aquí se ve su dominio y la completa está guardada (0.90.0). */
const addressKept = (a: AgentAction | null): boolean => a?.type === 'http' && (a.detail as { address_kept?: unknown }).address_kept === true;

/* ---- Piezas ---- */

function Counter({ value, max }: { value: string; max: number }) {
    const { t } = useTranslation();
    return <span className={cn('igr:text-caption igr:tabular-nums', value.length > max ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>{t('agent.actions.count', { count: value.length, max })}</span>;
}

function Problem({ id, message }: { id: string; message: string | undefined }) {
    if (!message) return null;
    return (
        <p id={id} className="igr:mt-1 igr:text-caption igr:text-destructive">
            {message}
        </p>
    );
}

/** Un campo con su etiqueta, el contador, la ayuda y el problema (con `aria-invalid` y `aria-describedby`). */
function Field({
    id,
    label,
    max,
    value,
    help,
    problem,
    children,
}: {
    id: string;
    label: ReactNode;
    max?: number;
    value?: string;
    help?: ReactNode;
    problem?: string;
    children: (a11y: { id: string; 'aria-invalid': boolean | undefined; 'aria-describedby': string | undefined }) => ReactNode;
}) {
    const describedBy = [help ? `${id}-help` : null, problem ? `${id}-problem` : null].filter(Boolean).join(' ') || undefined;
    return (
        <div className="igr:min-w-0">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <Label htmlFor={id}>{label}</Label>
                {max !== undefined ? <Counter value={value ?? ''} max={max} /> : null}
            </div>
            <div className="igr:mt-1.5">{children({ id, 'aria-invalid': problem ? true : undefined, 'aria-describedby': describedBy })}</div>
            {help ? (
                <p id={`${id}-help`} className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                    {help}
                </p>
            ) : null}
            <Problem id={`${id}-problem`} message={problem} />
        </div>
    );
}

/** Los datos que se pueden poner en un texto (`{{campo}}`): se insertan donde está el cursor. */
function VariableChips({ target, names, value, onChange, quote = false }: { target: string; names: readonly string[]; value: string; onChange: (v: string) => void; quote?: boolean }) {
    const { t } = useTranslation();
    if (names.length === 0) return null;
    const pick = (name: string) => {
        const el = document.getElementById(target) as HTMLInputElement | HTMLTextAreaElement | null;
        const token = quote ? `"{{${name}}}"` : `{{${name}}}`;
        const { text, cursor } = insertText(value, token, el?.selectionStart ?? null, el?.selectionEnd ?? null);
        onChange(text);
        window.requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(cursor, cursor);
        });
    };
    return (
        <div role="group" aria-label={t('agent.actions.insert')} className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1">
            {names.map((n) => (
                <button
                    key={n}
                    type="button"
                    onClick={() => pick(n)}
                    className="igr:max-w-full igr:truncate igr:rounded-md igr:border igr:bg-muted/40 igr:px-1.5 igr:py-0.5 igr:font-mono igr:text-caption igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-50"
                    aria-label={t('agent.actions.insertOne', { name: n })}
                >
                    {`{{${n}}}`}
                </button>
            ))}
        </div>
    );
}

/* ---- 1. Qué hace y cuándo usarla ---- */

function WhatStep({ draft, set, isNew, vars, problemAt }: { draft: ActionDraft; set: SetDraft; isNew: boolean; vars: readonly string[]; problemAt: ProblemAt }) {
    const { t } = useTranslation();
    const write = draft.kind === 'write';
    return (
        <>
            <Field id="act-name" label={t('agent.actions.fields.name')} max={ACTION_LIMITS.name} value={draft.name} problem={problemAt('name')}>
                {(a) => <Input {...a} value={draft.name} placeholder={t('agent.actions.placeholders.name')} onChange={(e) => set({ name: e.target.value, ...(isNew && !draft.keyTouched ? { key: slugKey(e.target.value) } : {}) })} />}
            </Field>
            <Field id="act-key" label={t('agent.actions.fields.key')} help={t(isNew ? 'agent.actions.help.key' : 'agent.actions.help.keyFixed')} problem={draft.key !== '' || !isNew ? problemAt('key') : undefined}>
                {(a) => (
                    <Input
                        {...a}
                        className="igr:font-mono"
                        value={draft.key}
                        readOnly={!isNew}
                        maxLength={32}
                        onChange={(e) => set({ key: e.target.value.toLowerCase(), keyTouched: true })}
                    />
                )}
            </Field>
            <div>
                <p className="igr:text-support igr:font-medium" aria-hidden>
                    {t('agent.actions.fields.kind')}
                </p>
                <SegmentedControl
                    className="igr:mt-1.5"
                    label={t('agent.actions.fields.kind')}
                    value={draft.kind}
                    onChange={(kind) => set({ kind, method: kind === 'write' && draft.method === 'GET' ? 'POST' : draft.method })}
                    options={[
                        { value: 'read', label: t('agent.actions.kinds.read') },
                        { value: 'write', label: t('agent.actions.kinds.write') },
                    ]}
                />
                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t(`agent.actions.help.kind_${draft.kind}`)}</p>
            </div>
            <Field id="act-when" label={t('agent.actions.fields.when')} max={ACTION_LIMITS.when} value={draft.when} help={t('agent.actions.help.when')} problem={problemAt('when')}>
                {(a) => <Textarea {...a} rows={3} value={draft.when} placeholder={t('agent.actions.placeholders.when')} onChange={(e) => set({ when: e.target.value })} />}
            </Field>
            {write ? (
                <Field id="act-confirm" label={t('agent.actions.fields.confirm')} max={ACTION_LIMITS.confirm} value={draft.confirm_template} help={t('agent.actions.help.confirm', { example: '{{campo}}' })} problem={problemAt('confirm_template')}>
                    {(a) => (
                        <>
                            <Textarea {...a} rows={2} value={draft.confirm_template} placeholder={t('agent.actions.placeholders.confirm', { pedido: '{{pedido}}', motivo: '{{motivo}}' })} onChange={(e) => set({ confirm_template: e.target.value })} />
                            <VariableChips target="act-confirm" names={allowedNames(draft, vars, 'confirm')} value={draft.confirm_template} onChange={(v) => set({ confirm_template: v })} />
                        </>
                    )}
                </Field>
            ) : null}
        </>
    );
}

/* ---- 2. Datos que necesita ---- */

function DataStep({ draft, set, problemAt }: { draft: ActionDraft; set: SetDraft; problemAt: ProblemAt }) {
    const { t } = useTranslation();
    const setField = (i: number, patch: Partial<FieldDraft>) =>
        set({
            fields: draft.fields.map((f, j) => {
                if (j !== i) return f;
                const nextField = { ...f, ...patch };
                // La clave sale de la etiqueta mientras nadie la cambie a mano (sin repetir otra).
                if (patch.label !== undefined && !f.keyTouched) {
                    nextField.key = uniqueKey(
                        slugKey(patch.label),
                        draft.fields.filter((_, k) => k !== i).map((x) => x.key),
                    );
                }
                return nextField;
            }),
        });
    const add = () => set({ fields: [...draft.fields, emptyField(draft.fields.map((f) => f.key))] });
    const full = draft.fields.length >= ACTION_LIMITS.fields;
    return (
        <>
            <p className="igr:text-support igr:text-muted-foreground">{t('agent.actions.help.fields')}</p>
            {draft.fields.length === 0 ? <p className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-caption igr:text-muted-foreground">{t('agent.actions.noFields')}</p> : null}
            <ol className="igr:space-y-3">
                {draft.fields.map((f, i) => {
                    const id = `act-field-${String(i)}`;
                    return (
                        <li key={i} className="igr:space-y-3 igr:rounded-xl igr:border igr:p-3">
                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                <p className="igr:text-caption igr:font-semibold igr:text-muted-foreground">{t('agent.actions.fieldN', { n: i + 1 })}</p>
                                <Button type="button" size="sm" variant="ghost" onClick={() => set({ fields: draft.fields.filter((_, j) => j !== i) })} aria-label={t('agent.actions.removeField', { name: f.label || f.key })}>
                                    <X aria-hidden />
                                </Button>
                            </div>
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,1fr)_10rem]">
                                <Field id={`${id}-label`} label={t('agent.actions.fields.fieldLabel')} problem={problemAt(`fields.${String(i)}.label`)}>
                                    {(a) => <Input {...a} value={f.label} maxLength={ACTION_LIMITS.fieldLabel} placeholder={t('agent.actions.placeholders.fieldLabel')} onChange={(e) => setField(i, { label: e.target.value })} />}
                                </Field>
                                <Field id={`${id}-type`} label={t('agent.actions.fields.fieldType')}>
                                    {(a) => (
                                        <Select {...a} value={f.type} onChange={(e) => setField(i, { type: e.target.value as FieldDraft['type'] })}>
                                            {FIELD_TYPES.map((type) => (
                                                <option key={type} value={type}>
                                                    {t(`agent.actions.types.${type}`)}
                                                </option>
                                            ))}
                                        </Select>
                                    )}
                                </Field>
                            </div>
                            {f.type === 'enum' ? (
                                <Field id={`${id}-options`} label={t('agent.actions.fields.options')} help={t('agent.actions.help.options', { max: ACTION_LIMITS.options })} problem={problemAt(`fields.${String(i)}.options`)}>
                                    {(a) => <Input {...a} value={f.options} placeholder={t('agent.actions.placeholders.options')} onChange={(e) => setField(i, { options: e.target.value })} />}
                                </Field>
                            ) : null}
                            <Field id={`${id}-desc`} label={t('agent.actions.fields.fieldHelp')} max={ACTION_LIMITS.fieldDescription} value={f.description} problem={problemAt(`fields.${String(i)}.description`)}>
                                {(a) => <Input {...a} value={f.description} placeholder={t('agent.actions.placeholders.fieldHelp')} onChange={(e) => setField(i, { description: e.target.value })} />}
                            </Field>
                            <div className="igr:flex igr:flex-wrap igr:gap-x-5 igr:gap-y-2 igr:text-support">
                                <label className="igr:inline-flex igr:items-center igr:gap-2">
                                    <Checkbox checked={f.required} onChange={(e) => setField(i, { required: e.target.checked })} />
                                    {t('agent.actions.fields.required')}
                                </label>
                                {f.type !== 'boolean' ? (
                                    <label className="igr:inline-flex igr:items-center igr:gap-2">
                                        <Checkbox checked={f.from_customer} onChange={(e) => setField(i, { from_customer: e.target.checked })} aria-describedby={`${id}-customer-help`} />
                                        {t('agent.actions.fields.fromCustomer')}
                                    </label>
                                ) : null}
                            </div>
                            {f.type !== 'boolean' ? (
                                <p id={`${id}-customer-help`} className="igr:-mt-1 igr:text-caption igr:text-muted-foreground">
                                    {t('agent.actions.help.fromCustomer')}
                                </p>
                            ) : null}
                            <Field id={`${id}-key`} label={t('agent.actions.fields.fieldKey')} problem={problemAt(`fields.${String(i)}.key`)}>
                                {(a) => <Input {...a} className="igr:font-mono" value={f.key} maxLength={32} onChange={(e) => setField(i, { key: e.target.value.toLowerCase(), keyTouched: true })} />}
                            </Field>
                            {f.type === 'enum' && parseOptions(f.options).length > 0 ? (
                                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.optionsPreview', { list: parseOptions(f.options).join(' · ') })}</p>
                            ) : null}
                        </li>
                    );
                })}
            </ol>
            <Problem id="act-fields-problem" message={problemAt('fields')} />
            <Button type="button" variant="outline" size="sm" onClick={add} disabled={full}>
                <Plus aria-hidden />
                {t('agent.actions.addField')}
            </Button>
            {full ? <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.fieldsFull', { max: ACTION_LIMITS.fields })}</p> : null}
        </>
    );
}

/* ---- 3. La llamada ---- */

function CallStep({ draft, set, saved, vars, problemAt }: { draft: ActionDraft; set: SetDraft; saved: AgentAction | null; vars: readonly string[]; problemAt: ProblemAt }) {
    const { t } = useTranslation();
    const names = allowedNames(draft, vars, 'request');
    const out = outgoingData(draft);
    const setHeader = (i: number, patch: Partial<ActionDraft['headers'][number]>) => set({ headers: draft.headers.map((h, j) => (j === i ? { ...h, ...patch } : h)) });
    return (
        <>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[8rem_minmax(0,1fr)]">
                <Field id="act-method" label={t('agent.actions.fields.method')}>
                    {(a) => (
                        <Select {...a} value={draft.method} onChange={(e) => set({ method: e.target.value as ActionDraft['method'] })}>
                            {HTTP_METHODS.map((m) => (
                                <option key={m} value={m}>
                                    {m}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
                <Field id="act-url" label={t('agent.actions.fields.url')} problem={problemAt('request.url')}>
                    {(a) => <Input {...a} className="igr:font-mono" inputMode="url" value={draft.url} placeholder={t('agent.actions.placeholders.url')} onChange={(e) => set({ url: e.target.value })} />}
                </Field>
            </div>
            <div className="igr:-mt-1">
                {addressKept(saved) ? <p className="igr:text-support igr:text-foreground">{t('actionGallery.addressKept')}</p> : null}
                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.help.url', { example: '{{guia}}' })}</p>
                <VariableChips target="act-url" names={names} value={draft.url} onChange={(v) => set({ url: v })} />
            </div>

            <fieldset className="igr:space-y-2">
                <legend className="igr:text-support igr:font-medium">{t('agent.actions.fields.headers')}</legend>
                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.help.headers')}</p>
                {draft.headers.map((h, i) => (
                    <div key={i} className="igr:grid igr:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] igr:items-start igr:gap-2">
                        <div className="igr:min-w-0">
                            <Input
                                aria-label={t('agent.actions.headerName', { n: i + 1 })}
                                aria-invalid={problemAt(`request.headers.${String(i)}.name`) ? true : undefined}
                                className="igr:font-mono"
                                value={h.name}
                                placeholder="Accept-Language"
                                onChange={(e) => setHeader(i, { name: e.target.value })}
                            />
                            <Problem id={`act-header-${String(i)}-name`} message={problemAt(`request.headers.${String(i)}.name`)} />
                        </div>
                        <div className="igr:min-w-0">
                            <Input
                                id={`act-header-${String(i)}-value`}
                                aria-label={t('agent.actions.headerValue', { n: i + 1 })}
                                aria-invalid={problemAt(`request.headers.${String(i)}.value`) ? true : undefined}
                                className="igr:font-mono"
                                value={h.value}
                                maxLength={ACTION_LIMITS.headerValue}
                                onChange={(e) => setHeader(i, { value: e.target.value })}
                            />
                            <Problem id={`act-header-${String(i)}-value-problem`} message={problemAt(`request.headers.${String(i)}.value`)} />
                        </div>
                        <Button type="button" size="icon" variant="ghost" onClick={() => set({ headers: draft.headers.filter((_, j) => j !== i) })} aria-label={t('agent.actions.removeHeader', { name: h.name || String(i + 1) })}>
                            <X aria-hidden />
                        </Button>
                    </div>
                ))}
                <Problem id="act-headers-problem" message={problemAt('request.headers')} />
                <Button type="button" variant="outline" size="sm" disabled={draft.headers.length >= ACTION_LIMITS.headers} onClick={() => set({ headers: [...draft.headers, { name: '', value: '' }] })}>
                    <Plus aria-hidden />
                    {t('agent.actions.addHeader')}
                </Button>
            </fieldset>

            <AuthFields draft={draft} set={set} saved={saved} problemAt={problemAt} />

            {hasBody(draft.method) ? (
                <Field id="act-body" label={t('agent.actions.fields.body')} help={t('agent.actions.help.body', { example: '{{guia}}' })} problem={problemAt('request.body')}>
                    {(a) => (
                        <>
                            <Textarea {...a} rows={6} className="igr:font-mono igr:text-caption" value={draft.body} placeholder={'{\n  "guia": "{{guia}}"\n}'} onChange={(e) => set({ body: e.target.value })} />
                            <VariableChips target="act-body" names={names} value={draft.body} onChange={(v) => set({ body: v })} quote />
                        </>
                    )}
                </Field>
            ) : null}

            {out.host !== '' ? (
                <Callout tone="neutral" icon={ShieldAlert} title={t('agent.actions.outgoing.title', { host: out.host })}>
                    <ul className="igr:list-disc igr:space-y-0.5 igr:pl-4">
                        {out.customer.length > 0 ? <li>{t('agent.actions.outgoing.customer', { list: out.customer.join(', ') })}</li> : null}
                        {out.fields.length > 0 ? <li>{t('agent.actions.outgoing.fields', { list: out.fields.join(', ') })}</li> : null}
                        {out.variables.length > 0 ? <li>{t('agent.actions.outgoing.variables', { list: out.variables.map((v) => t(`agent.actions.variables.${v.replace('.', '_')}`, { defaultValue: v })).join(', ') })}</li> : null}
                        {out.customer.length + out.fields.length + out.variables.length === 0 ? <li>{t('agent.actions.outgoing.nothing')}</li> : null}
                    </ul>
                </Callout>
            ) : null}
        </>
    );
}

function AuthFields({ draft, set, saved, problemAt }: { draft: ActionDraft; set: SetDraft; saved: AgentAction | null; problemAt: ProblemAt }) {
    const { t } = useTranslation();
    const configured = saved?.auth_configured === true;
    const secret = draft.secret;
    // La guardada es de otro sitio: no se manda a este, se pide la suya.
    const moved = secretMovesTo(draft, saved);
    const asking = secret.mode === 'set' || (secret.mode === 'keep' && moved !== null);
    const setSecret = (patch: Partial<ActionDraft['secret']>) => set({ secret: { ...secret, ...patch } });
    const changeType = (auth_type: ActionDraft['auth_type']) =>
        set({
            auth_type,
            // Sin autenticación, el secreto guardado se quita; con otra, se pide uno nuevo si no había.
            secret: auth_type === 'none' ? emptySecret(configured ? 'remove' : 'set') : secret.mode === 'remove' || !configured ? emptySecret(configured ? 'keep' : 'set') : secret,
        });
    return (
        <FieldGroup title={t('agent.actions.fields.auth')}>
            <Field id="act-auth" label={t('agent.actions.fields.authType')} help={t('agent.actions.help.auth')}>
                {(a) => (
                    <Select {...a} value={draft.auth_type} onChange={(e) => changeType(e.target.value as ActionDraft['auth_type'])}>
                        {AUTH_TYPES.map((type) => (
                            <option key={type} value={type}>
                                {t(`agent.actions.auth.${type}`)}
                            </option>
                        ))}
                    </Select>
                )}
            </Field>
            {draft.auth_type === 'header' ? (
                <Field id="act-auth-header" label={t('agent.actions.fields.authHeader')} problem={problemAt('auth_header')}>
                    {(a) => <Input {...a} className="igr:font-mono" value={draft.auth_header} placeholder="X-Api-Key" onChange={(e) => set({ auth_header: e.target.value })} />}
                </Field>
            ) : null}
            {draft.auth_type !== 'none' ? (
                secret.mode === 'keep' && !asking ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-support">
                        <KeyRound className="igr:size-4 igr:text-success-icon" aria-hidden />
                        <span className="igr:font-medium">{t('agent.actions.secret.configured', { hint: saved?.auth_hint ?? '····' })}</span>
                        <span className="igr:ml-auto igr:flex igr:gap-1">
                            <Button type="button" size="sm" variant="outline" onClick={() => setSecret({ mode: 'set' })}>
                                {t('agent.actions.secret.change')}
                            </Button>
                            <Button type="button" size="sm" variant="ghost" className="igr:text-destructive" onClick={() => setSecret({ mode: 'remove' })}>
                                {t('agent.actions.secret.remove')}
                            </Button>
                        </span>
                    </div>
                ) : secret.mode === 'remove' ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:bg-destructive-soft igr:px-3 igr:py-2 igr:text-support">
                        <span>{t('agent.actions.secret.removing')}</span>
                        <Button type="button" size="sm" variant="ghost" className="igr:ml-auto" onClick={() => setSecret({ mode: 'keep' })}>
                            {t('agent.actions.secret.undo')}
                        </Button>
                        <Problem id="act-secret-problem" message={problemAt('auth_secret')} />
                    </div>
                ) : (
                    <div className="igr:space-y-2">
                        {draft.auth_type === 'basic' ? (
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                                <Field id="act-secret-user" label={t('agent.actions.secret.user')}>
                                    {(a) => <Input {...a} autoComplete="off" value={secret.user} onChange={(e) => setSecret({ mode: 'set', user: e.target.value })} />}
                                </Field>
                                <Field id="act-secret-password" label={t('agent.actions.secret.password')}>
                                    {(a) => <Input {...a} type="password" autoComplete="new-password" value={secret.password} onChange={(e) => setSecret({ mode: 'set', password: e.target.value })} />}
                                </Field>
                            </div>
                        ) : (
                            <Field id="act-secret" label={t(draft.auth_type === 'bearer' ? 'agent.actions.secret.token' : 'agent.actions.secret.key')}>
                                {(a) => <Input {...a} type="password" autoComplete="new-password" className="igr:font-mono" value={secret.value} onChange={(e) => setSecret({ mode: 'set', value: e.target.value })} />}
                            </Field>
                        )}
                        <Problem id="act-secret-problem" message={problemAt('auth_secret')} />
                        <p className="igr:text-caption igr:text-muted-foreground">{moved !== null ? t('agent.actions.secret.moved', { host: moved }) : t('agent.actions.secret.help')}</p>
                        {configured && moved === null ? (
                            <Button type="button" size="sm" variant="ghost" onClick={() => setSecret({ mode: 'keep', value: '', user: '', password: '' })}>
                                {t('agent.actions.secret.keep')}
                            </Button>
                        ) : null}
                    </div>
                )
            ) : null}
        </FieldGroup>
    );
}

/* ---- 4. La respuesta ---- */

function ResponseStep({ draft, set, vars, problemAt }: { draft: ActionDraft; set: SetDraft; vars: readonly string[]; problemAt: ProblemAt }) {
    const { t } = useTranslation();
    const setRow = (i: number, patch: Partial<ActionDraft['response_fields'][number]>) => set({ response_fields: draft.response_fields.map((r, j) => (j === i ? { ...r, ...patch } : r)) });
    return (
        <>
            <fieldset className="igr:space-y-2">
                <legend className="igr:text-support igr:font-medium">{t('agent.actions.fields.response')}</legend>
                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.help.response')}</p>
                {draft.response_fields.map((r, i) => (
                    <div key={i} className="igr:grid igr:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] igr:items-start igr:gap-2">
                        <div className="igr:min-w-0">
                            <Input
                                aria-label={t('agent.actions.responsePath', { n: i + 1 })}
                                aria-invalid={problemAt(`response_fields.${String(i)}.path`) ? true : undefined}
                                className="igr:font-mono"
                                value={r.path}
                                maxLength={ACTION_LIMITS.responsePath}
                                placeholder="data.estado"
                                onChange={(e) => setRow(i, { path: e.target.value })}
                            />
                            <Problem id={`act-resp-${String(i)}-path`} message={problemAt(`response_fields.${String(i)}.path`)} />
                        </div>
                        <div className="igr:min-w-0">
                            <Input
                                aria-label={t('agent.actions.responseLabel', { n: i + 1 })}
                                aria-invalid={problemAt(`response_fields.${String(i)}.label`) ? true : undefined}
                                value={r.label}
                                maxLength={ACTION_LIMITS.responseLabel}
                                placeholder={t('agent.actions.placeholders.responseLabel')}
                                onChange={(e) => setRow(i, { label: e.target.value })}
                            />
                            <Problem id={`act-resp-${String(i)}-label`} message={problemAt(`response_fields.${String(i)}.label`)} />
                        </div>
                        <Button type="button" size="icon" variant="ghost" onClick={() => set({ response_fields: draft.response_fields.filter((_, j) => j !== i) })} aria-label={t('agent.actions.removeResponse', { name: r.label || r.path || String(i + 1) })}>
                            <X aria-hidden />
                        </Button>
                    </div>
                ))}
                {draft.response_fields.length === 0 ? <p className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-caption igr:text-muted-foreground">{t('agent.actions.noResponse')}</p> : null}
                <Problem id="act-response-problem" message={problemAt('response_fields')} />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={draft.response_fields.length >= ACTION_LIMITS.responseFields}
                    onClick={() => set({ response_fields: [...draft.response_fields, { path: '', label: '' }] })}
                >
                    <Plus aria-hidden />
                    {t('agent.actions.addResponse')}
                </Button>
            </fieldset>
            {draft.kind === 'write' ? (
                <Field id="act-done" label={t('agent.actions.fields.done')} max={ACTION_LIMITS.done} value={draft.done_template} help={t('agent.actions.help.done', { example: '{{respuesta.estado}}' })} problem={problemAt('done_template')}>
                    {(a) => (
                        <>
                            <Textarea {...a} rows={2} value={draft.done_template} placeholder={t('agent.actions.placeholders.done')} onChange={(e) => set({ done_template: e.target.value })} />
                            <VariableChips target="act-done" names={allowedNames(draft, vars, 'done')} value={draft.done_template} onChange={(v) => set({ done_template: v })} />
                        </>
                    )}
                </Field>
            ) : null}
        </>
    );
}

/* ---- 5. Probar ---- */

function TestStep({
    draft,
    set,
    saved,
    dirty,
    readOnly,
    problemAt,
    onSaveFirst,
    onTested,
}: {
    draft: ActionDraft;
    set: SetDraft;
    saved: AgentAction | null;
    dirty: boolean;
    readOnly: boolean;
    problemAt: ProblemAt;
    onSaveFirst: (then: (a: AgentAction) => void) => void;
    onTested: (r: ActionTestResponse) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTestAction(workspace.id);
    const [samples, setSamples] = useState<Record<string, string>>({});
    const [useTestUrl, setUseTestUrl] = useState(draft.test_url.trim() !== '');
    const [result, setResult] = useState<ActionTestResponse | null>(null);
    // 0.81.0: qué revisar en el otro sistema según cómo falló la prueba.
    const guide = useGuideHelp('guides.connections.actions');
    const write = draft.kind === 'write';
    // Los campos que valen para la prueba son los guardados (la prueba es de la versión guardada).
    const fields = saved?.fields ?? [];
    const missing = missingSamples(fields, samples);

    const run = (a: AgentAction) =>
        test.mutate(
            { id: a.id, values: sampleValues(a.fields, samples), useTestUrl: write && useTestUrl && (a.request.test_url ?? '') !== '' },
            {
                onSuccess: (r) => {
                    setResult(r);
                    onTested(r);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    if (readOnly) {
        return <p className="igr:text-support igr:text-muted-foreground">{t('agent.actions.test.onlyAdmins')}</p>;
    }

    return (
        <GuideHelpContext.Provider value={guide.help}>
            <div className="igr:space-y-4">
                <p className="igr:text-support igr:text-muted-foreground">{t('agent.actions.test.help')}</p>
                {write ? (
                    <>
                        <Callout tone="warning" title={t('agent.actions.test.realTitle')}>
                            {t('agent.actions.test.realBody')}
                        </Callout>
                        <Field id="act-test-url" label={t('agent.actions.fields.testUrl')} help={t('agent.actions.help.testUrl')} problem={problemAt('request.test_url')}>
                            {(a) => <Input {...a} className="igr:font-mono" inputMode="url" value={draft.test_url} placeholder={t('agent.actions.placeholders.testUrl')} onChange={(e) => set({ test_url: e.target.value })} />}
                        </Field>
                        <label className="igr:inline-flex igr:items-center igr:gap-2 igr:text-support">
                            <Checkbox checked={useTestUrl} disabled={draft.test_url.trim() === ''} onChange={(e) => setUseTestUrl(e.target.checked)} />
                            {t('agent.actions.test.useTestUrl')}
                        </label>
                        {saved?.down && useTestUrl && draft.test_url.trim() !== '' ? <p className="igr:-mt-2 igr:text-caption igr:text-muted-foreground">{t('agent.actions.down.testUrl')}</p> : null}
                    </>
                ) : null}
                {saved === null || dirty ? (
                    <Callout tone="info" title={t('agent.actions.test.saveFirstTitle')}>
                        {t('agent.actions.test.saveFirstBody')}
                    </Callout>
                ) : null}
                {fields.length > 0 ? (
                    <fieldset className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.actions.test.samples')}</legend>
                        {fields.map((f) => {
                            const id = `act-sample-${f.key}`;
                            const value = samples[f.key] ?? '';
                            const change = (v: string) => setSamples((s) => ({ ...s, [f.key]: v }));
                            return (
                                <Field key={f.key} id={id} label={`${f.label}${f.required ? ' *' : ''}`}>
                                    {(a) =>
                                        f.type === 'boolean' ? (
                                            <Select {...a} value={value} onChange={(e) => change(e.target.value)}>
                                                <option value="">—</option>
                                                <option value="true">{t('agent.actions.test.yes')}</option>
                                                <option value="false">{t('agent.actions.test.no')}</option>
                                            </Select>
                                        ) : f.type === 'enum' ? (
                                            <Select {...a} value={value} onChange={(e) => change(e.target.value)}>
                                                <option value="">—</option>
                                                {(f.options ?? []).map((o) => (
                                                    <option key={o} value={o}>
                                                        {o}
                                                    </option>
                                                ))}
                                            </Select>
                                        ) : (
                                            <Input {...a} type={f.type === 'date' ? 'date' : f.type === 'string' ? 'text' : 'number'} value={value} onChange={(e) => change(e.target.value)} />
                                        )
                                    }
                                </Field>
                            );
                        })}
                    </fieldset>
                ) : saved !== null ? (
                    <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.test.noFields')}</p>
                ) : null}
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    <Button
                        type="button"
                        loading={test.isPending}
                        disabled={!(saved === null || dirty) && missing.length > 0}
                        onClick={() => (saved === null || dirty ? onSaveFirst(run) : run(saved))}
                    >
                        <FlaskConical aria-hidden />
                        {saved === null || dirty ? t('agent.actions.test.saveAndRun') : t('agent.actions.test.run')}
                    </Button>
                    {missing.length > 0 && saved !== null && !dirty ? <span className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.test.missing', { list: missing.join(', ') })}</span> : null}
                </div>
                {result ? <TestResult result={result} /> : null}
                <ConnectionGuide card="actions" failing={result !== null && !result.ok} focus={guide.focus} />
            </div>
        </GuideHelpContext.Provider>
    );
}

function TestResult({ result }: { result: ActionTestResponse }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const values = Object.entries(result.values ?? {});
    return (
        <section
            aria-live="polite"
            aria-label={t('agent.actions.test.resultLabel')}
            className={cn('igr:space-y-3 igr:rounded-xl igr:border igr:p-4', result.ok ? 'igr:border-success-line igr:bg-success-soft' : 'igr:border-destructive-line igr:bg-destructive-soft')}
        >
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Badge variant={result.ok ? 'success' : 'destructive'}>{t(result.ok ? 'agent.actions.test.ok' : 'agent.actions.test.failed')}</Badge>
                {result.http_status !== null ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('agent.actions.test.status', { code: result.http_status })}</span> : null}
                {result.ms !== null ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('agent.actions.test.ms', { ms: formatNumber(result.ms, workspace.locale) })}</span> : null}
            </div>
            {!result.ok ? (
                <p className="igr:text-support">
                    {t(`agent.actions.errors.${errorKey(result.error)}`)}
                    {result.error_text ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{result.error_text}</span> : null}
                </p>
            ) : null}
            {result.ok ? null : <GuideHelpButton problem={errorKey(result.error)} always />}
            {values.length > 0 ? (
                <div>
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agent.actions.test.values')}</p>
                    <dl className="igr:mt-1 igr:grid igr:gap-x-4 igr:gap-y-1 igr:text-support igr:sm:grid-cols-[auto_minmax(0,1fr)]">
                        {values.map(([k, v]) => (
                            <div key={k} className="igr:contents">
                                <dt className="igr:font-medium igr:break-words">{k}</dt>
                                <dd className="igr:min-w-0 igr:break-words igr:text-muted-foreground">{valueText(v)}</dd>
                            </div>
                        ))}
                    </dl>
                </div>
            ) : result.ok ? (
                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.test.noValues')}</p>
            ) : null}
            {result.preview ? (
                <InlineFold label={<span className="igr:font-medium">{t('agent.actions.test.preview')}</span>}>
                    <pre className="igr:mt-2 igr:max-h-48 igr:overflow-auto igr:rounded-lg igr:bg-card igr:p-2 igr:font-mono igr:text-caption igr:break-words igr:whitespace-pre-wrap">{result.preview}</pre>
                </InlineFold>
            ) : null}
        </section>
    );
}
