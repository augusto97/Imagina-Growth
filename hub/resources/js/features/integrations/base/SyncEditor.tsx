import { ArrowLeftRight, ArrowRight, Check, Info, ListPlus, Plus, Rows3, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { IconTile } from '@/components/ui/icon-tile';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type BaseField, type BaseOverview, type BaseSource, type BaseSyncRow, type CatalogField, useBaseFields, useBaseLists, useSaveBaseSync } from './api';
import { SOURCE_LOOK } from './look';
import {
    addableFields,
    draftBody,
    draftFrom,
    type FieldRow,
    type OptionsProblem,
    type RowsProblem,
    fieldChoices,
    newDraft,
    newRow,
    optionsProblem,
    removeRow,
    rowError,
    rowsFromSuggestions,
    rowsProblem,
    setRow,
    stepOfError,
    type SyncDraft,
    twoWayCount,
} from './logic';

/**
 * El asistente de una sincronización (0.64.0): 1) la lista (nueva o una que ya existe), 2) qué dato va a qué campo y en
 * qué sentido, 3) quiénes van y si lo nuevo en Base se crea en Growth. Guarda todo junto; el servidor crea la lista y
 * los campos que falten.
 */

type Step = 0 | 1 | 2;
const STEPS = ['list', 'fields', 'options'] as const;

export function SyncEditor({ ws, source, overview, sync, onClose }: { ws: string; source: BaseSource; overview: BaseOverview; sync: BaseSyncRow | null; onClose: () => void }) {
    const { t } = useTranslation();
    const catalog = overview.catalog[source];
    const hasContactsSync = overview.sources.some((s) => s.source === 'contacts' && s.sync !== null);
    const [draft, setDraft] = useState<SyncDraft>(() => (sync ? draftFrom(sync) : newDraft(source, catalog, t(`imaginaBase.sources.${source}.title`), hasContactsSync)));
    const [opened] = useState(draft);
    const [step, setStep] = useState<Step>(0);
    const stepBox = useStepFocus(step);
    const [tried, setTried] = useState<Record<Step, boolean>>({ 0: false, 1: false, 2: false });
    const [serverErrors, setServerErrors] = useState<Record<string, string>>({});
    // La lista cuyos campos ya se emparejaron solos: al elegir otra se vuelve a sugerir.
    const [suggestedFor, setSuggestedFor] = useState<number | null>(sync?.list.id ?? null);
    const save = useSaveBaseSync(ws);

    const existingId = draft.list.mode === 'existing' ? draft.list.id : null;
    const lists = useBaseLists(ws, draft.list.mode === 'existing');
    const fields = useBaseFields(ws, existingId, source);
    const baseFields = fields.data?.data ?? [];
    const contactsListId = fields.data?.contacts_list_id ?? null;

    // Al llegar los campos de otra lista, se emparejan solos una vez (se ajusta el estado al renderizar, sin efecto).
    if (existingId !== null && existingId !== suggestedFor && fields.data) {
        const reply = fields.data;
        setSuggestedFor(existingId);
        setDraft((d) => ({
            ...d,
            rows: reply.suggested.length > 0 ? rowsFromSuggestions(catalog, reply.suggested) : newDraft(source, catalog, '', hasContactsSync).rows.map((r) => ({ ...r, target: 'create' as const })),
        }));
    }

    const listIssue = draft.list.mode === 'create' ? (draft.list.name.trim() === '' ? 'listName' : null) : draft.list.id === null ? 'listPick' : null;
    const rowsIssue = rowsProblem(draft);
    const optionsIssue = optionsProblem(draft);
    const issueOf = (s: Step) => (s === 0 ? listIssue : s === 1 ? rowsIssue : optionsIssue);
    const waiting = draft.list.mode === 'existing' && existingId !== null && fields.isPending;

    const goNext = () => {
        setTried((x) => ({ ...x, [step]: true }));
        if (issueOf(step) !== null || (step === 0 && waiting)) return;
        setStep((s) => Math.min(2, s + 1) as Step);
    };

    const submit = () => {
        setTried({ 0: true, 1: true, 2: true });
        const first = ([0, 1, 2] as Step[]).find((s) => issueOf(s) !== null);
        if (first !== undefined) {
            setStep(first);
            return;
        }
        setServerErrors({});
        save.mutate(
            { source, body: draftBody(draft) },
            {
                onSuccess: () => {
                    toast.success(t('imaginaBase.editor.saved'));
                    onClose();
                },
                onError: (e) => {
                    if (isApiError(e) && Object.keys(e.fieldErrors).length > 0) {
                        setServerErrors(e.fieldErrors);
                        const at = stepOfError(e.fieldErrors);
                        if (at !== null) setStep(at);
                        if (e.fieldErrors.connection) toast.error(e.fieldErrors.connection);
                        return;
                    }
                    toast.error(errorMessage(e, t));
                },
            },
        );
    };

    const look = SOURCE_LOOK[source];
    const title = t(`imaginaBase.sources.${source}.title`);

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" dirty={draft !== opened || undefined} className="igr:sm:max-w-2xl">
                <SheetHeader>
                    <div className="igr:flex igr:items-center igr:gap-3 igr:pr-8">
                        <IconTile icon={look.icon} tone={look.tone} />
                        <div className="igr:min-w-0">
                            <SheetTitle>{t('imaginaBase.editor.title', { what: title })}</SheetTitle>
                            <SheetDescription>{t('imaginaBase.editor.stepOf', { n: step + 1 })}</SheetDescription>
                        </div>
                    </div>
                    <StepBar step={step} onPick={(s) => s < step && setStep(s)} />
                </SheetHeader>
                <SheetBody ref={stepBox} className="igr:space-y-5">
                    <h3 className="igr:sr-only">{t(`imaginaBase.editor.steps.${STEPS[step]}`)}</h3>
                    {step === 0 && (
                        <ListStep
                            source={source}
                            draft={draft}
                            setDraft={setDraft}
                            lists={lists.data?.data ?? null}
                            listsLoading={lists.isPending && draft.list.mode === 'existing'}
                            listsError={blockedByError(lists) ? errorMessage(lists.error, t) : null}
                            originalListId={sync?.list.id ?? null}
                            problem={tried[0] ? listIssue : null}
                            server={serverErrors.list}
                        />
                    )}
                    {step === 1 && (
                        <FieldsStep
                            draft={draft}
                            setDraft={setDraft}
                            catalog={catalog}
                            baseFields={baseFields}
                            contactsListId={contactsListId}
                            hasContactsSync={hasContactsSync}
                            loading={waiting}
                            suggested={draft.list.mode === 'existing' && sync?.list.id !== existingId ? (fields.data?.suggested.length ?? 0) : 0}
                            problem={tried[1] ? rowsIssue : null}
                            serverErrors={serverErrors}
                        />
                    )}
                    {step === 2 && <OptionsStep source={source} draft={draft} setDraft={setDraft} overview={overview} problem={tried[2] ? optionsIssue : null} server={serverErrors.create_from_base} />}
                </SheetBody>
                <SheetFooter className="igr:justify-between">
                    {step > 0 ? (
                        <Button variant="ghost" onClick={() => setStep((s) => (s - 1) as Step)}>
                            {t('imaginaBase.editor.back')}
                        </Button>
                    ) : (
                        <span />
                    )}
                    {step < 2 ? (
                        <Button onClick={goNext} disabled={step === 0 && waiting}>
                            {t('imaginaBase.editor.next')}
                            <ArrowRight aria-hidden />
                        </Button>
                    ) : (
                        <Button onClick={submit} loading={save.isPending}>
                            <Check aria-hidden />
                            {t('imaginaBase.editor.save')}
                        </Button>
                    )}
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

function StepBar({ step, onPick }: { step: Step; onPick: (s: Step) => void }) {
    const { t } = useTranslation();
    return (
        <ol className="igr:mt-4 igr:grid igr:grid-cols-3 igr:gap-2">
            {STEPS.map((key, i) => {
                const done = i < step;
                const current = i === step;
                return (
                    <li key={key}>
                        <button
                            type="button"
                            onClick={() => onPick(i as Step)}
                            disabled={!done}
                            aria-current={current ? 'step' : undefined}
                            className={cn(
                                'igr:flex igr:w-full igr:flex-col igr:gap-1.5 igr:rounded-md igr:text-left igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                done ? 'igr:cursor-pointer' : 'igr:cursor-default',
                            )}
                        >
                            <span className={cn('igr:h-1 igr:rounded-full', done || current ? 'igr:bg-primary' : 'igr:bg-muted')} />
                            <span className={cn('igr:text-caption', current ? 'igr:font-semibold igr:text-foreground' : 'igr:text-muted-foreground')}>{t(`imaginaBase.editor.steps.${key}`)}</span>
                        </button>
                    </li>
                );
            })}
        </ol>
    );
}

function ListStep({
    source,
    draft,
    setDraft,
    lists,
    listsLoading,
    listsError,
    originalListId,
    problem,
    server,
}: {
    source: BaseSource;
    draft: SyncDraft;
    setDraft: (fn: (d: SyncDraft) => SyncDraft) => void;
    lists: { id: number; name: string; used_by: BaseSource | null }[] | null;
    listsLoading: boolean;
    listsError: string | null;
    originalListId: number | null;
    problem: 'listName' | 'listPick' | null;
    server?: string;
}) {
    const { t } = useTranslation();
    const choose = (mode: string) =>
        setDraft((d) => {
            if (mode === 'create') {
                // Una lista nueva no tiene campos: todo lo elegido se crea.
                return { ...d, list: { mode: 'create', name: d.list.mode === 'create' ? d.list.name : t(`imaginaBase.sources.${source}.title`) }, rows: d.rows.map((r) => ({ ...r, target: 'create' as const })) };
            }
            return { ...d, list: { mode: 'existing', id: d.list.mode === 'existing' ? d.list.id : originalListId } };
        });
    return (
        <fieldset className="igr:space-y-3">
            <legend className="igr:mb-3 igr:text-body igr:font-semibold">{t('imaginaBase.editor.list.legend')}</legend>
            <ChoiceCard
                name="ib-list"
                value="create"
                checked={draft.list.mode === 'create'}
                onChange={choose}
                icon={ListPlus}
                tone="emerald"
                title={t('imaginaBase.editor.list.createTitle')}
                description={t('imaginaBase.editor.list.createBody')}
            />
            {draft.list.mode === 'create' && (
                <div className="igr:space-y-1.5 igr:pl-1">
                    <Label htmlFor="ib-list-name">{t('imaginaBase.editor.list.name')}</Label>
                    <Input
                        id="ib-list-name"
                        value={draft.list.name}
                        maxLength={120}
                        onChange={(e) => {
                            const name = e.target.value;
                            setDraft((d) => ({ ...d, list: { mode: 'create', name } }));
                        }}
                        aria-invalid={problem === 'listName'}
                    />
                    <FieldError message={problem === 'listName' ? t('imaginaBase.editor.list.problem.listName') : undefined} />
                </div>
            )}
            <ChoiceCard
                name="ib-list"
                value="existing"
                checked={draft.list.mode === 'existing'}
                onChange={choose}
                icon={Rows3}
                tone="sky"
                title={t('imaginaBase.editor.list.existingTitle')}
                description={t('imaginaBase.editor.list.existingBody')}
            />
            {draft.list.mode === 'existing' && (
                <div className="igr:space-y-1.5 igr:pl-1">
                    <Label htmlFor="ib-list-pick">{t('imaginaBase.editor.list.pick')}</Label>
                    {listsLoading ? (
                        <Skeleton className="igr:h-9" aria-label={t('imaginaBase.editor.list.loading')} />
                    ) : listsError ? (
                        <Callout tone="danger" title={listsError} />
                    ) : lists !== null && lists.length === 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground">{t('imaginaBase.editor.list.empty')}</p>
                    ) : (
                        <Select
                            id="ib-list-pick"
                            value={draft.list.id === null ? '' : String(draft.list.id)}
                            onChange={(e) => {
                                const id = e.target.value === '' ? null : Number(e.target.value);
                                setDraft((d) => ({ ...d, list: { mode: 'existing', id } }));
                            }}
                            aria-invalid={problem === 'listPick'}
                        >
                            <option value="">{t('imaginaBase.editor.list.pickPlaceholder')}</option>
                            {(lists ?? []).map((l) => {
                                const taken = l.used_by !== null && l.used_by !== source;
                                return (
                                    <option key={l.id} value={l.id} disabled={taken}>
                                        {taken ? `${l.name} · ${t(`imaginaBase.sources.${l.used_by}.usedBy`)}` : l.name}
                                    </option>
                                );
                            })}
                        </Select>
                    )}
                    <FieldError message={problem === 'listPick' ? t('imaginaBase.editor.list.problem.listPick') : undefined} />
                </div>
            )}
            {originalListId !== null && (draft.list.mode === 'create' || draft.list.id !== originalListId) && <Callout tone="warning" title={t('imaginaBase.editor.list.changeWarning')} />}
            <FieldError message={server} />
        </fieldset>
    );
}

function FieldsStep({
    draft,
    setDraft,
    catalog,
    baseFields,
    contactsListId,
    hasContactsSync,
    loading,
    suggested,
    problem,
    serverErrors,
}: {
    draft: SyncDraft;
    setDraft: (fn: (d: SyncDraft) => SyncDraft) => void;
    catalog: CatalogField[];
    baseFields: BaseField[];
    contactsListId: number | null;
    hasContactsSync: boolean;
    loading: boolean;
    suggested: number;
    problem: RowsProblem | null;
    serverErrors: Record<string, string>;
}) {
    const { t } = useTranslation();
    const existing = draft.list.mode === 'existing';
    const addable = addableFields(catalog, draft.rows, hasContactsSync);
    const update = (i: number, patch: Partial<FieldRow>) => setDraft((d) => ({ ...d, rows: setRow(d.rows, i, patch) }));

    if (loading) {
        return (
            <div aria-busy className="igr:space-y-2">
                <p className="igr:text-support igr:text-muted-foreground">{t('imaginaBase.editor.fields.loading')}</p>
                {[0, 1, 2, 3].map((i) => (
                    <Skeleton key={i} className="igr:h-12 igr:rounded-lg" />
                ))}
            </div>
        );
    }

    return (
        <div className="igr:space-y-3">
            <p className="igr:text-support igr:text-muted-foreground">{t('imaginaBase.editor.fields.intro')}</p>
            {suggested > 0 && <Callout tone="info" title={t('imaginaBase.editor.fields.suggested', { count: suggested })} />}
            <div className="igr:hidden igr:grid-cols-[minmax(0,1fr)_2.5rem_minmax(0,1fr)_2rem] igr:gap-2 igr:px-3 igr:text-caption igr:font-medium igr:text-muted-foreground igr:sm:grid">
                <span>{t('imaginaBase.editor.fields.growth')}</span>
                <span />
                <span>{t('imaginaBase.editor.fields.base')}</span>
                <span />
            </div>
            <ul className="igr:space-y-2">
                {draft.rows.map((row, i) => {
                    const field = catalog.find((c) => c.key === row.growth);
                    if (!field) return null;
                    return (
                        <FieldRowItem
                            key={row.growth}
                            index={i}
                            row={row}
                            field={field}
                            existing={existing}
                            choices={existing ? fieldChoices(field, baseFields, draft.rows, i, contactsListId) : []}
                            error={rowError(serverErrors, i)}
                            onChange={(patch) => update(i, patch)}
                            onRemove={() => setDraft((d) => ({ ...d, rows: removeRow(d.rows, i) }))}
                        />
                    );
                })}
            </ul>
            {addable.length > 0 && (
                <div className="igr:flex igr:items-center igr:gap-2">
                    <Plus aria-hidden className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                    <Select
                        aria-label={t('imaginaBase.editor.fields.add')}
                        value=""
                        className="igr:max-w-xs"
                        onChange={(e) => {
                            const f = catalog.find((c) => c.key === e.target.value);
                            if (!f) return;
                            setDraft((d) => ({ ...d, rows: [...d.rows, newRow(f, existing ? null : 'create')] }));
                        }}
                    >
                        <option value="">{t('imaginaBase.editor.fields.add')}</option>
                        {addable.map((f) => (
                            <option key={f.key} value={f.key}>
                                {f.label}
                            </option>
                        ))}
                    </Select>
                </div>
            )}
            {problem && <Callout tone="danger" title={t(`imaginaBase.editor.fields.problem.${problem}`)} />}
            <FieldError message={serverErrors.fields} />
        </div>
    );
}

function FieldRowItem({
    index,
    row,
    field,
    existing,
    choices,
    error,
    onChange,
    onRemove,
}: {
    index: number;
    row: FieldRow;
    field: CatalogField;
    existing: boolean;
    choices: BaseField[];
    error?: string;
    onChange: (patch: Partial<FieldRow>) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const both = row.direction === 'both';
    const id = `ib-row-${index}`;
    return (
        <li className={cn('igr:rounded-lg igr:border igr:bg-card igr:p-2.5 igr:sm:p-2', error && 'igr:border-destructive-line')}>
            <div className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-2 igr:sm:grid-cols-[minmax(0,1fr)_2.5rem_minmax(0,1fr)_2rem]">
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:px-1">
                    <span className="igr:truncate igr:text-support igr:font-medium">{field.label}</span>
                    {field.match && (
                        <Badge variant="outline" title={t('imaginaBase.editor.fields.matchHelp')} className="igr:shrink-0">
                            {t('imaginaBase.editor.fields.match')}
                        </Badge>
                    )}
                </span>
                <span className="igr:sm:order-none igr:order-last igr:flex igr:justify-center igr:max-sm:col-start-2 igr:max-sm:row-start-1">
                    {field.both ? (
                        <button
                            type="button"
                            onClick={() => onChange({ direction: both ? 'out' : 'both' })}
                            aria-pressed={both}
                            aria-label={both ? t('imaginaBase.editor.fields.both') : t('imaginaBase.editor.fields.out')}
                            title={both ? t('imaginaBase.editor.fields.both') : t('imaginaBase.editor.fields.out')}
                            className={cn(
                                'igr:grid igr:size-8 igr:place-items-center igr:rounded-md igr:border igr:transition-colors igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                both ? 'igr:border-primary/40 igr:bg-brand-soft igr:text-primary' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                            )}
                        >
                            {both ? <ArrowLeftRight className="igr:size-4" aria-hidden /> : <ArrowRight className="igr:size-4" aria-hidden />}
                        </button>
                    ) : (
                        <span title={t('imaginaBase.editor.fields.onlyOut')} className="igr:grid igr:size-8 igr:place-items-center igr:text-muted-foreground/70">
                            <ArrowRight className="igr:size-4" aria-hidden />
                            <span className="igr:sr-only">{t('imaginaBase.editor.fields.onlyOut')}</span>
                        </span>
                    )}
                </span>
                <span className="igr:col-span-2 igr:min-w-0 igr:sm:col-span-1">
                    {existing ? (
                        <Select
                            id={id}
                            aria-label={`${field.label}: ${t('imaginaBase.editor.fields.base')}`}
                            value={row.target === null ? '' : String(row.target)}
                            onChange={(e) => onChange({ target: e.target.value === '' ? null : e.target.value === 'create' ? 'create' : Number(e.target.value) })}
                            aria-invalid={row.target === null || error !== undefined}
                        >
                            <option value="">{t('imaginaBase.editor.fields.pick')}</option>
                            <option value="create">＋ {t('imaginaBase.editor.fields.create')}</option>
                            {choices.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.label}
                                </option>
                            ))}
                        </Select>
                    ) : (
                        <span className="igr:flex igr:h-9 igr:items-center igr:gap-1.5 igr:rounded-md igr:bg-muted/50 igr:px-2.5 igr:text-support igr:text-muted-foreground">
                            <Plus aria-hidden className="igr:size-3.5" />
                            {t('imaginaBase.editor.fields.createdHere')}
                        </span>
                    )}
                </span>
                <Button
                    variant="ghost"
                    size="icon"
                    onClick={onRemove}
                    aria-label={t('imaginaBase.editor.fields.remove', { name: field.label })}
                    title={t('imaginaBase.editor.fields.remove', { name: field.label })}
                    className="igr:size-8 igr:max-sm:hidden"
                >
                    <X aria-hidden />
                </Button>
            </div>
            {existing && row.target === null && choices.length === 0 && <p className="igr:mt-1.5 igr:px-1 igr:text-caption igr:text-muted-foreground">{t('imaginaBase.editor.fields.noneFits')}</p>}
            {error && <p className="igr:mt-1.5 igr:px-1 igr:text-caption igr:text-destructive">{error}</p>}
            <button type="button" onClick={onRemove} className="igr:mt-1.5 igr:px-1 igr:text-caption igr:text-muted-foreground igr:underline-offset-2 igr:hover:underline igr:sm:hidden">
                {t('imaginaBase.editor.fields.remove', { name: field.label })}
            </button>
        </li>
    );
}

function OptionsStep({
    source,
    draft,
    setDraft,
    overview,
    problem,
    server,
}: {
    source: BaseSource;
    draft: SyncDraft;
    setDraft: (fn: (d: SyncDraft) => SyncDraft) => void;
    overview: BaseOverview;
    problem: OptionsProblem | null;
    server?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const both = twoWayCount(draft.rows);
    const listLine = draft.list.mode === 'create' ? t('imaginaBase.editor.options.summaryNewList', { name: draft.list.name.trim() }) : null;
    const problemText =
        problem === 'fromBaseId'
            ? t('imaginaBase.editor.options.problem.fromBaseId')
            : problem === 'fromBaseWho'
              ? t(`imaginaBase.editor.options.problem.fromBaseWho.${source === 'contacts' ? 'contacts' : 'leads'}`)
              : null;
    const segments = useMemo(() => overview.choices.segments, [overview.choices.segments]);

    return (
        <div className="igr:space-y-5">
            {source === 'contacts' && (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="ib-segment">{t('imaginaBase.editor.options.segment')}</Label>
                    <Select id="ib-segment" value={draft.segmentId} onChange={(e) => setDraft((d) => ({ ...d, segmentId: e.target.value }))}>
                        <option value="">{t('imaginaBase.editor.options.segmentAll')}</option>
                        {segments.map((s) => (
                            <option key={s.id} value={s.id}>
                                {t('imaginaBase.editor.options.segmentOne', { name: s.name, count: formatNumber(s.members, workspace.locale) })}
                            </option>
                        ))}
                    </Select>
                </div>
            )}
            {source === 'leads' && (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="ib-pipeline">{t('imaginaBase.editor.options.pipeline')}</Label>
                    <Select id="ib-pipeline" value={draft.pipelineId} onChange={(e) => setDraft((d) => ({ ...d, pipelineId: e.target.value }))}>
                        <option value="">{t('imaginaBase.editor.options.pipelineAll')}</option>
                        {overview.choices.pipelines.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                            </option>
                        ))}
                    </Select>
                </div>
            )}
            {source === 'orders' && (
                <Switch checked={draft.onlyPaid} onCheckedChange={(v) => setDraft((d) => ({ ...d, onlyPaid: v }))} label={t('imaginaBase.editor.options.onlyPaid')} description={t('imaginaBase.editor.options.onlyPaidHint')} />
            )}
            {source !== 'orders' && (
                <div className="igr:space-y-2">
                    <Switch
                        checked={draft.createFromBase}
                        onCheckedChange={(v) => setDraft((d) => ({ ...d, createFromBase: v }))}
                        label={t('imaginaBase.editor.options.fromBase')}
                        description={t(`imaginaBase.editor.options.fromBaseHint.${source}`)}
                    />
                    {problemText && <Callout tone="danger" title={problemText} />}
                    <FieldError message={server} />
                </div>
            )}
            <div className="igr:rounded-lg igr:border igr:bg-muted/30 igr:p-3.5">
                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('imaginaBase.editor.options.summary')}</p>
                <ul className="igr:mt-2 igr:space-y-1 igr:text-support">
                    {listLine && <li>{listLine}</li>}
                    <li>
                        {t('imaginaBase.card.fields', { count: draft.rows.length })}
                        {both > 0 && <> · {t('imaginaBase.card.twoWay', { count: both })}</>}
                    </li>
                </ul>
                <p className="igr:mt-2 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    <Info aria-hidden className="igr:mt-px igr:size-3.5 igr:shrink-0" />
                    {t('imaginaBase.editor.options.note')}
                </p>
            </div>
        </div>
    );
}
