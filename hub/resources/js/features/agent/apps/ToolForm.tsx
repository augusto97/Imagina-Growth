import { ArrowLeft, History, TriangleAlert } from 'lucide-react';
import { type ReactNode, type SyntheticEvent, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Field, type FieldProps } from '@/components/ui/field';
import { BoxFold } from '@/components/ui/fold';
import { Input, Select, Textarea } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { SheetBody, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { isApiError } from '@/lib/api';
import { serverProblems } from '@/lib/forms';
import type { ActionPermission } from '../actions';
import { APP_LIMITS, type AppField, type AppTool, canFill, draftOf, draftProblems, type FieldDraft, FILLS, payloadOf, settle, sourcesOf, type ToolAction, type ToolDraft, type ToolPayload, withKind } from './apps';

/*
 * Prender una de las cosas que sabe hacer una app (0.90.0, docs/diseno/conexiones-abiertas.md §4 y §5), o cambiar cómo la usa el agente. Lo que dice
 * la app se muestra como dicho por ella: es texto ajeno. Lo que decide es lo que escribe y elige la persona, y ya viene propuesto.
 */

/** Lo que se puede hacer antes de usarla, según lo que hace: a la que solo consulta no hay qué confirmarle al cliente. */
const PERMISSIONS: Record<ToolDraft['kind'], readonly ActionPermission[]> = { read: ['alone', 'team'], write: ['alone', 'customer', 'team'] };

export interface FormTarget {
    tool: AppTool;
    /** La que ya estaba, si la app le cambió el nombre: es la misma acción. */
    from: { was: string; action: ToolAction } | null;
}

export function ToolForm({ appName, target, saving, turningOff, onSave, onOff, onReload, onHistory, onDirty, onBack }: {
    appName: string;
    target: FormTarget;
    saving: boolean;
    turningOff: boolean;
    onSave: (payload: ToolPayload) => Promise<unknown>;
    onOff: () => void;
    /** La app la cambió mientras alguien la miraba: cómo es ahora, o null si ya no se puede usar. */
    onReload: () => Promise<AppTool | null>;
    onHistory: (action: ToolAction) => void;
    onDirty: (dirty: boolean) => void;
    onBack: () => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    // La que se está mirando no cambia sola: guardar dice cuál vio la persona, y si ya no es esa el hub contesta `seen`.
    const [tool, setTool] = useState(target.tool);
    const action = target.from?.action ?? tool.action;
    const [start, setStart] = useState(() => draftOf(tool, action));
    const [draft, setDraft] = useState(start);
    const [tried, setTried] = useState(false);
    const [failed, setFailed] = useState<unknown>(null);
    const [moved, setMoved] = useState(false);
    const [asking, setAsking] = useState(false);
    const on = action?.on === true;
    const dirty = JSON.stringify(draft) !== JSON.stringify(start);
    useEffect(() => onDirty(dirty), [dirty, onDirty]);

    const change = (next: ToolDraft) => {
        setDraft(next);
        setFailed(null);
    };
    const set = (patch: Partial<ToolDraft>) => change({ ...draft, ...patch });
    const missing = tried ? draftProblems(draft, tool.fields) : {};
    const names = ['name', 'when', 'kind', 'permission', ...tool.fields.flatMap((f) => [`data.${f.key}.label`, `data.${f.key}.from`, `data.${f.key}.value`])];
    const problems = serverProblems(failed, names, t('errors.generic'));
    const errorOf = (field: string) => (missing[field] !== undefined ? t(`agentApps.form.missing.${missing[field]}`) : problems.field[field]);
    const dataFails = tool.fields.some((f) => ['label', 'from', 'value'].some((part) => errorOf(`data.${f.key}.${part}`) !== undefined));
    // Lo que falta puede estar plegado: se abre para que se vea y el foco llegue. Al corregirlo queda abierto.
    const data = useRef<HTMLDetailsElement>(null);
    useLayoutEffect(() => {
        if (dataFails && data.current) data.current.open = true;
    }, [dataFails]);
    const sources = sourcesOf(draft, tool.fields);

    const submit = async (e: SyntheticEvent) => {
        e.preventDefault();
        setTried(true);
        if (Object.keys(draftProblems(draft, tool.fields)).length > 0) return;
        try {
            await onSave(payloadOf(tool, draft, target.from?.was));
        } catch (error) {
            const now = isApiError(error) && error.fieldErrors.seen !== undefined ? await onReload() : null;
            if (now === null) {
                setFailed(error);
                return;
            }
            setTool(now);
            setStart(draftOf(now, action));
            setDraft(settle(draft, now, action));
            setMoved(true);
        }
    };

    return (
        <form className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col" onSubmit={(e) => void submit(e)} noValidate>
            <SheetHeader>
                <Button type="button" variant="ghost" size="sm" className="igr:-ml-2.5 igr:self-start" onClick={() => (dirty ? setAsking(true) : onBack())}>
                    <ArrowLeft aria-hidden />
                    {t('agentApps.form.back', { name: appName })}
                </Button>
                <SheetTitle className="igr:break-words">{action?.name ?? tool.title}</SheetTitle>
                <SheetDescription>{t('agentApps.form.calledThere', { app: appName, tool: tool.name })}</SheetDescription>
            </SheetHeader>
            <SheetBody className="igr:space-y-6">
                {moved ? <Callout tone="info">{t('agentApps.change.whileLooking', { name: appName })}</Callout> : null}
                <Says appName={appName} tool={tool} />
                <Field label={t('agentApps.form.name')} hint={t('agentApps.form.nameHelp')} error={errorOf('name')}>
                    {(field) => <Input {...field} value={draft.name} onChange={(e) => set({ name: e.target.value })} maxLength={APP_LIMITS.tool} />}
                </Field>
                <Field label={t('agentApps.form.when')} hint={t('agentApps.form.whenHelp')} error={errorOf('when')}>
                    {(field) => <Textarea {...field} value={draft.when} onChange={(e) => set({ when: e.target.value })} rows={3} maxLength={APP_LIMITS.when} placeholder={t('agentApps.form.whenPlaceholder')} />}
                </Field>
                <div className="igr:space-y-1.5">
                    <p className="igr:text-support igr:font-medium">{t('agentApps.form.kind')}</p>
                    <SegmentedControl
                        value={draft.kind}
                        onChange={(kind) => change(withKind(draft, kind))}
                        label={t('agentApps.form.kind')}
                        options={[
                            { value: 'read', label: t('agentApps.tool.read') },
                            { value: 'write', label: t('agentApps.tool.write') },
                        ]}
                    />
                    <p className="igr:text-caption igr:text-muted-foreground">{t(kindHint(tool, draft), { name: appName })}</p>
                </div>
                <fieldset className="igr:space-y-2">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agentApps.form.permission')}</legend>
                    {PERMISSIONS[draft.kind].map((p) => (
                        <ChoiceCard
                            key={p}
                            size="sm"
                            name={`${id}-permission`}
                            value={p}
                            checked={draft.permission === p}
                            onChange={() => set({ permission: p })}
                            title={t(`agentApps.tool.${p}`)}
                            description={t(p === 'alone' ? (draft.kind === 'read' ? 'agentApps.form.aloneRead' : 'agentApps.form.aloneWrite') : p === 'customer' ? 'agentApps.form.customerHelp' : 'agentApps.form.teamHelp')}
                            badge={p === (draft.kind === 'read' ? 'alone' : 'team') ? <Badge variant="secondary">{t('agentApps.form.suggested')}</Badge> : null}
                        />
                    ))}
                    {draft.kind === 'write' && draft.permission === 'alone' ? (
                        <Callout tone="warning" title={t('agentApps.form.aloneTitle')}>
                            {t('agentApps.form.aloneWarning', { name: appName })}
                        </Callout>
                    ) : null}
                    <FieldError message={problems.field.kind ?? problems.field.permission} />
                </fieldset>
                {tool.fields.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('agentApps.form.noData')}</p>
                ) : (
                    <BoxFold
                        ref={data}
                        label={t('agentApps.form.data', { count: tool.fields.length })}
                        hint={(['chat', 'contact', 'always'] as const)
                            .filter((k) => sources[k].length > 0)
                            .map((k) => t(`agentApps.form.where.${k}`, { list: sources[k].join(', ') }))
                            .join(' · ')}
                        bodyClassName="igr:p-0"
                    >
                        <p className="igr:border-b igr:p-3 igr:text-caption igr:text-muted-foreground">{t('agentApps.form.dataHelp')}</p>
                        <ul className="igr:divide-y">
                            {tool.fields.map((f) => (
                                <li key={f.key} className="igr:p-3">
                                    <Datum field={f} draft={draft.data[f.key] ?? { label: f.label, from: 'agent', value: '' }} onChange={(next) => set({ data: { ...draft.data, [f.key]: next } })} errorOf={errorOf} />
                                </li>
                            ))}
                        </ul>
                        {tool.more > 0 ? <p className="igr:border-t igr:p-3 igr:text-caption igr:text-muted-foreground">{t('agentApps.form.more', { count: tool.more })}</p> : null}
                    </BoxFold>
                )}
                {action !== null ? (
                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                        {t('agentApps.tool.uses', { count: action.uses_30d })}
                        <Button type="button" variant="link" size="sm" className="igr:h-auto" onClick={() => onHistory(action)}>
                            <History aria-hidden />
                            {t('agent.actions.history.open')}
                        </Button>
                    </p>
                ) : null}
                <FieldError message={problems.general} />
            </SheetBody>
            <SheetFooter>
                {on ? (
                    <Button type="button" variant="outline" className="igr:mr-auto" loading={turningOff} onClick={onOff}>
                        {t('agentApps.form.turnOff')}
                    </Button>
                ) : null}
                <Button type="submit" loading={saving}>
                    {t(on ? 'agentApps.form.save' : 'agentApps.form.turnOn')}
                </Button>
            </SheetFooter>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('ui.discard.title')}
                description={t('ui.discard.help')}
                cancelLabel={t('ui.discard.stay')}
                confirmLabel={t('ui.discard.discard')}
                onConfirm={onBack}
            />
        </form>
    );
}

/** Qué dice la app de si cambia algo, y qué pasa si la persona dice otra cosa. */
function kindHint(tool: AppTool, draft: ToolDraft): string {
    if (draft.kind === 'read' && tool.reads !== true) return 'agentApps.form.kindCareful';
    return tool.reads === null ? 'agentApps.form.kindSaysNothing' : tool.reads ? 'agentApps.form.kindSaysRead' : 'agentApps.form.kindSaysWrite';
}

function Says({ appName, tool }: { appName: string; tool: AppTool }) {
    const { t } = useTranslation();
    if (tool.about === null && tool.destroys !== true) return null;
    return (
        <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-support">
            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agentApps.form.says', { name: appName })}</p>
            {tool.about !== null ? <blockquote className="igr:mt-1 igr:break-words igr:whitespace-pre-line">{tool.about}</blockquote> : null}
            {tool.destroys === true ? (
                <p className="igr:mt-2 igr:flex igr:gap-2 igr:font-medium">
                    <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    {t('agentApps.form.destroys')}
                </p>
            ) : null}
        </div>
    );
}

/** Uno de los datos que pide: cómo se llama para el cliente y quién lo pone. */
function Datum({ field: f, draft, onChange, errorOf }: { field: AppField; draft: FieldDraft; onChange: (next: FieldDraft) => void; errorOf: (field: string) => string | undefined }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:space-y-2.5">
            <legend className="igr:text-support igr:font-medium">{f.label}</legend>
            <p className="igr:-mt-2 igr:text-caption igr:break-words igr:text-muted-foreground">
                {[f.type_text, f.required ? null : t('agentApps.form.optional'), f.about === null ? null : `«${f.about}»`].filter(Boolean).join(' · ')}
            </p>
            <div className="igr:grid igr:gap-2.5 igr:sm:grid-cols-2">
                <Field label={t('agentApps.form.label')} error={errorOf(`data.${f.key}.label`)}>
                    {(field) => <Input {...field} value={draft.label} onChange={(e) => onChange({ ...draft, label: e.target.value })} maxLength={APP_LIMITS.label} />}
                </Field>
                <Field label={t('agentApps.form.from')} error={errorOf(`data.${f.key}.from`)} hint={draft.from !== 'agent' && draft.from !== 'fixed' ? t('agentApps.form.contactHelp') : undefined}>
                    {(field) => (
                        <Select {...field} value={draft.from} onChange={(e) => onChange({ ...draft, from: e.target.value as FieldDraft['from'] })}>
                            {FILLS.filter((x) => canFill(f, x)).map((x) => (
                                <option key={x} value={x}>
                                    {t(`agentApps.form.sources.${x}`)}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>
            {draft.from === 'fixed' ? (
                <Field label={t('agentApps.form.value')} error={errorOf(`data.${f.key}.value`)}>
                    {(field) => <FixedValue field={f} control={field} value={draft.value} onChange={(value) => onChange({ ...draft, value })} />}
                </Field>
            ) : null}
        </fieldset>
    );
}

/** El valor que va siempre, con el control de su tipo. El hub lo recibe como texto y lo convierte. */
function FixedValue({ field: f, control, value, onChange }: { field: AppField; control: FieldProps; value: string; onChange: (value: string) => void }): ReactNode {
    const { t } = useTranslation();
    if (f.type === 'boolean' || f.type === 'enum') {
        const options = f.type === 'boolean' ? ['true', 'false'] : f.options;
        return (
            <Select {...control} value={value} onChange={(e) => onChange(e.target.value)}>
                <option value="">{t('agentApps.form.pick')}</option>
                {options.map((o) => (
                    <option key={o} value={o}>
                        {f.type === 'boolean' ? t(o === 'true' ? 'agentApps.form.yes' : 'agentApps.form.no') : o}
                    </option>
                ))}
            </Select>
        );
    }
    const type = f.type === 'date' ? 'date' : f.type === 'datetime' ? 'datetime-local' : 'text';
    return <Input {...control} type={type} inputMode={f.type === 'number' || f.type === 'integer' ? 'decimal' : undefined} value={value} onChange={(e) => onChange(e.target.value)} maxLength={type === 'text' ? APP_LIMITS.value : undefined} autoComplete="off" />;
}
