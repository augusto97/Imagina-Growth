import { Save } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useParams } from 'react-router';
import { isMacPlatform } from '@/components/layout/Sidebar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Field } from '@/components/ui/field';
import { Input, Textarea } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useDebounced } from '@/hooks/useDebounced';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { affected, type DescribedGroup, type SegmentChange, useSaveSegment, useSegment, useSegmentChange, useSegmentOptions, useSegmentPreview, useSegments } from './api';
import { countConditions, defaultCondition, emptyGroup, prune } from './ast';
import { BuilderContext, type BuilderContextValue } from './builder/context';
import { AddConditionMenu, GroupEditor, conditionTypesFor } from './builder/GroupEditor';
import { DescribeGroup, DescribedNotice } from './DescribeGroup';
import { EnterNowDialog } from './EnterNowDialog';
import { IdeaPicker } from './GroupIdeas';
import { PreviewPanel } from './PreviewPanel';
import type { Condition, Group, SegmentDetail } from './types';
import { businessText, useBusiness } from '@/features/contacts/business';
import { useCopilotStatus } from '@/features/copilot/api';
import { useAutoCrumbs } from '@/components/ui/page-header';
import { blockedByError } from '@/lib/staleQuery';

interface Draft {
    name: string;
    description: string;
    folder: string;
    definition: Group;
}

/** Estado que deja «Duplicar» (o una idea para empezar, 0.61.0) en la navegación. */
export interface DuplicateState {
    duplicate?: { name: string; description: string | null; folder: string | null; definition: Group };
    idea?: { name: string; description: string; definition: Group };
}

export function SegmentBuilderPage() {
    const { segmentId } = useParams();
    const { workspace } = useWorkspace();
    const segment = useSegment(workspace.id, segmentId);
    const options = useSegmentOptions(workspace.id);

    if ((segmentId !== undefined && segment.isPending) || options.isPending) {
        return (
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_380px]">
                <Skeleton className="igr:h-96" />
                <Skeleton className="igr:h-72" />
            </div>
        );
    }
    if (blockedByError(segment) || blockedByError(options)) {
        return <ErrorState error={segment.error ?? options.error} onRetry={() => void (blockedByError(segment) ? segment.refetch() : options.refetch())} />;
    }
    return (
        <>
            <StaleLine query={segmentId === undefined ? options : [segment, options]} />
            <Builder key={segmentId ?? 'new'} segment={segmentId === undefined ? null : (segment.data ?? null)} options={options.data} />
        </>
    );
}

function Builder({ segment, options }: { segment: SegmentDetail | null; options: BuilderContextValue['options'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const location = useLocation();
    const canManage = useCan('manageMarketing');
    const segments = useSegments(workspace.id);
    const save = useSaveSegment(workspace.id, segment?.id);
    const check = useSegmentChange(workspace.id, segment?.id ?? '');
    /** El grupo arranca una automatización: a cuántas personas mete o saca este cambio (0.84.0). */
    const [change, setChange] = useState<SegmentChange | null>(null);
    const duplicate = (location.state as DuplicateState | null)?.duplicate;
    const idea = (location.state as DuplicateState | null)?.idea;
    const editable = canManage && (segment === null || (segment.kind === 'dynamic' && !segment.is_system));

    const [initial] = useState<Draft>(() => {
        const source = segment ?? duplicate;
        if (source === undefined && idea) {
            return { name: idea.name, description: idea.description, folder: '', definition: idea.definition };
        }
        return {
            name: segment ? segment.name : duplicate ? t('segments.form.copyOf', { name: duplicate.name }) : '',
            description: source?.description ?? '',
            folder: source?.folder ?? '',
            definition: source?.definition ?? { ...emptyGroup(), conditions: [] },
        };
    });
    const [draft, setDraft] = useState(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    /** Lo que no se pudo armar cuando las condiciones salieron de «Descríbelo con tus palabras». */
    const [described, setDescribed] = useState<string[] | null>(null);

    const pruned = useMemo(() => prune(draft.definition), [draft.definition]);
    const debounced = useDebounced(pruned, 600);
    const pending = JSON.stringify(debounced) !== JSON.stringify(pruned);
    const preview = useSegmentPreview(workspace.id, countConditions(debounced) > 0 ? debounced : null);
    const folders = useMemo(() => [...new Set((segments.data ?? []).map((s) => s.folder).filter((f): f is string => f !== null))], [segments.data]);

    const invalid = (fieldErrors: Record<string, string>) => {
        setErrors(fieldErrors);
        toast.error(t('segments.form.invalid'));
    };
    const store = (enterNow: boolean) =>
        save.mutate(
            {
                name: draft.name.trim(),
                description: draft.description.trim() === '' ? null : draft.description.trim(),
                folder: draft.folder.trim() === '' ? null : draft.folder.trim(),
                definition: draft.definition,
                ...(enterNow ? { enter_now: true } : {}),
            },
            {
                onSuccess: (saved) => {
                    toast.success(segment ? t('segments.form.saved') : t('segments.form.created'));
                    dropUnsaved();
                    void navigate(`/w/${workspace.id}/segmentos/${saved.id}`);
                },
                onError: (error) => {
                    setChange(null);
                    if (isApiError(error, 'validation')) {
                        invalid(error.fieldErrors);
                    } else {
                        toast.error(t('segments.form.failed'), isApiError(error) ? error.message : undefined);
                    }
                },
            },
        );
    const submit = () => {
        if (!editable || save.isPending || check.isPending || change !== null) {
            return;
        }
        setErrors({});
        if (segment === null || JSON.stringify(draft.definition) === JSON.stringify(segment.definition)) {
            store(false);
            return;
        }
        check.mutate(draft.definition, {
            onSuccess: (result) => {
                const { entering, leaving } = affected(result);
                if (entering + leaving > 0) {
                    setChange(result);
                } else {
                    store(false);
                }
            },
            // No se pudo contar (tardó demasiado): se guarda sin arrancar nada, que es lo seguro.
            onError: (error) => (isApiError(error, 'validation') ? invalid(error.fieldErrors) : store(false)),
        });
    };

    useUnsaved(editable && JSON.stringify(draft) !== JSON.stringify(initial), submit);

    // ⌘S / Ctrl+S guarda (con la versión más reciente del borrador).
    const submitRef = useRef(submit);
    useEffect(() => {
        submitRef.current = submit;
    });
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                submitRef.current();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const business = useBusiness();
    const ctx: BuilderContextValue = {
        ws: workspace.id,
        options,
        readOnly: !editable,
        errors,
        selfId: segment?.id,
        currency: workspace.currency,
        locale: workspace.locale,
        types: conditionTypesFor(business.store, business.services),
    };
    const setDefinition = (definition: Group) => setDraft((d) => ({ ...d, definition }));
    const applyDescribed = (group: DescribedGroup) => {
        setDraft((d) => ({ ...d, name: d.name.trim() === '' ? group.name : d.name, definition: group.definition }));
        setDescribed(group.left_out);
    };
    const back = segment ? `/w/${workspace.id}/segmentos/${segment.id}` : `/w/${workspace.id}/segmentos`;
    const crumbs = useAutoCrumbs();
    const saving = check.isPending || save.isPending;

    return (
        <div>
            <EnterNowDialog change={change} group={segment?.name ?? ''} busy={save.isPending} onClose={() => setChange(null)} onSave={store} />
            <PageHeader
                breadcrumb={segment ? [...crumbs, { label: segment.name, to: back }] : crumbs}
                title={segment ? (editable ? t('segments.form.editTitle') : segment.name) : t('segments.form.newTitle')}
                description={editable ? t('segments.form.help') : t('segments.form.readOnly')}
                actions={
                    editable ? (
                        <Button onClick={submit} loading={saving}>
                            <Save />
                            {segment ? t('segments.form.saveShort') : t('segments.form.create')}
                            <Kbd className="igr:ml-1 igr:border-primary-foreground/30 igr:bg-primary-foreground/10 igr:text-primary-foreground igr:max-sm:hidden igr:pointer-coarse:hidden" aria-hidden>
                                {isMacPlatform() ? '⌘S' : 'Ctrl S'}
                            </Kbd>
                        </Button>
                    ) : null
                }
            />

            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_380px]">
                <div className="igr:space-y-4">
                    <BuilderContext.Provider value={ctx}>
                        <Card>
                            <CardContent className="igr:pt-4 igr:sm:pt-5">
                                {draft.definition.conditions.length === 0 ? (
                                    <StartHere
                                        onPick={(c) => {
                                            setDescribed(null);
                                            setDefinition({ ...draft.definition, conditions: [c] });
                                        }}
                                        onDescribed={segment === null ? applyDescribed : undefined}
                                        editable={editable}
                                    />
                                ) : (
                                    <>
                                        {described !== null ? <DescribedNotice leftOut={described} /> : null}
                                        <GroupEditor group={draft.definition} path={[]} root={draft.definition} setRoot={setDefinition} />
                                    </>
                                )}
                                {errors.definition ? <p className="igr:mt-2 igr:text-caption igr:text-destructive">{errors.definition}</p> : null}
                            </CardContent>
                        </Card>
                    </BuilderContext.Provider>

                    {/* El nombre va después (0.84.0): primero a quién se busca; una idea o la IA ya lo proponen. */}
                    <Card>
                        <CardContent className="igr:grid igr:gap-4 igr:pt-4 igr:sm:pt-5 igr:md:grid-cols-2">
                            <Field id="segment-name" label={t('segments.form.name')} error={errors.name}>
                                {(field) => (
                                    <Input
                                        {...field}
                                        value={draft.name}
                                        disabled={!editable}
                                        maxLength={160}
                                        placeholder={t(business.servicesOnly ? `segments.form.namePlaceholder${businessText(business)}` : 'segments.form.namePlaceholder')}
                                        onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                                    />
                                )}
                            </Field>
                            <Field label={t('segments.form.folder')} optional>
                                {(field) => (
                                    <>
                                        <Input
                                            {...field}
                                            list="segment-folders"
                                            value={draft.folder}
                                            disabled={!editable}
                                            maxLength={80}
                                            placeholder={t('segments.form.folderPlaceholder')}
                                            onChange={(e) => setDraft({ ...draft, folder: e.target.value })}
                                        />
                                        <datalist id="segment-folders">
                                            {folders.map((f) => (
                                                <option key={f} value={f} />
                                            ))}
                                        </datalist>
                                    </>
                                )}
                            </Field>
                            <Field label={t('segments.form.description')} optional className="igr:md:col-span-2">
                                {(field) => (
                                    <Textarea
                                        {...field}
                                        rows={2}
                                        className="igr:min-h-14"
                                        value={draft.description}
                                        disabled={!editable}
                                        maxLength={1000}
                                        onChange={(e) => setDraft({ ...draft, description: e.target.value })}
                                    />
                                )}
                            </Field>
                        </CardContent>
                    </Card>
                </div>

                <div className="igr:lg:sticky igr:lg:top-4" id="segment-preview">
                    <PreviewPanel
                        data={preview.data}
                        error={preview.error}
                        loading={preview.isFetching}
                        stale={pending}
                        empty={countConditions(pruned) === 0}
                        commerce={business.store}
                        emptyContent={
                            segment === null && editable ? (
                                <IdeaPicker
                                    store={business.store}
                                    services={business.services}
                                    onPick={(idea) => {
                                        setDescribed(null);
                                        setDraft({
                                            ...draft,
                                            name: draft.name.trim() === '' ? idea.name : draft.name,
                                            description: draft.description.trim() === '' ? idea.description : draft.description,
                                            definition: idea.definition,
                                        });
                                    }}
                                />
                            ) : undefined
                        }
                    />
                </div>
            </div>

            {countConditions(pruned) > 0 ? (
                <div className="igr:sticky igr:bottom-3 igr:z-10 igr:mt-4 igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:bg-popover igr:px-3 igr:py-2 igr:shadow-lg igr:lg:hidden">
                    <a href="#segment-preview" className="igr:min-w-0 igr:flex-1 igr:outline-none igr:focus-visible:underline">
                        <span className="igr:block igr:text-section igr:leading-6 igr:font-semibold igr:tabular-nums" aria-live="polite">
                            {preview.data ? formatNumber(preview.data.count, workspace.locale) : '…'}
                        </span>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('segments.builder.liveCount')}</span>
                    </a>
                    {editable ? (
                        <Button onClick={submit} loading={saving}>
                            <Save />
                            {segment ? t('segments.form.saveShort') : t('segments.form.create')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

/** Las primeras condiciones que se ofrecen, según el negocio: compras y carritos en una tienda; leads y citas sin ella; y lo que miró quien compra en el chat. */
export function quickStarts(store: boolean, services: boolean, byChat = false): { key: string; make: () => Condition }[] {
    const city = { key: 'city', make: () => defaultCondition('attribute') };
    const whatsapp = { key: 'whatsapp', make: (): Condition => ({ type: 'consent', channel: 'whatsapp', purpose: 'marketing', status: 'granted' }) };
    const servicesQuick = [
        { key: 'leadHot', make: (): Condition => ({ type: 'lead', field: 'temperature', operator: 'in', value: ['hot'] }) },
        { key: 'leadOpen', make: () => defaultCondition('lead') },
        byChat ? { key: 'viewed', make: () => defaultCondition('event') } : { key: 'upcoming', make: () => defaultCondition('service') },
    ];
    if (services && !store) {
        return [...servicesQuick, city, whatsapp];
    }
    return [
        city,
        { key: 'bought', make: () => defaultCondition('purchase') },
        { key: 'viewed', make: () => defaultCondition('event') },
        { key: 'cart', make: () => defaultCondition('cart') },
        { key: 'rfm', make: () => defaultCondition('prediction') },
        ...(services ? servicesQuick.slice(0, 1) : []),
    ];
}

function StartHere({
    onPick,
    onDescribed,
    editable,
}: {
    onPick: (c: ReturnType<typeof defaultCondition>) => void;
    /** Solo en un grupo nuevo: «Descríbelo con tus palabras» (0.33.0, K15). */
    onDescribed?: (group: DescribedGroup) => void;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const business = useBusiness();
    const canAi = useCan('useAi');
    // Sin la IA disponible no se deja el separador de «Descríbelo con tus palabras» vacío arriba (0.61.0).
    const ai = useCopilotStatus(workspace.id, canAi && onDescribed !== undefined);
    const quick = quickStarts(business.store, business.services, business.byChat);
    return (
        <div className="igr:py-6 igr:text-center">
            {editable && onDescribed && canAi && ai.data?.available === true ? (
                <div className="igr:mb-5 igr:border-b igr:pb-5">
                    <DescribeGroup onDone={onDescribed} />
                </div>
            ) : null}
            <h2 className="igr:text-body igr:font-semibold">{t('segments.form.startTitle')}</h2>
            <p className="igr:mx-auto igr:mt-1 igr:max-w-md igr:text-support igr:text-muted-foreground">{t('segments.form.startHelp')}</p>
            {editable ? (
                <div className="igr:mt-4 igr:flex igr:flex-wrap igr:justify-center igr:gap-1.5">
                    {quick.map((q) => (
                        <Button key={q.key} type="button" variant="outline" size="sm" onClick={() => onPick(q.make())}>
                            {t(`segments.form.quick.${q.key}`)}
                        </Button>
                    ))}
                    <AddConditionMenu variant="soft" onAdd={(type) => onPick(defaultCondition(type))} />
                </div>
            ) : null}
        </div>
    );
}
