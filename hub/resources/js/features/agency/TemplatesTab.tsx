import { Copy, Library, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input, Select, Textarea } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCarry, useSaveImprovement } from '@/features/agency-rollout/api';
import { CarryLink, Standing } from '@/features/agency-rollout/Library';
import { rolloutPath } from '@/features/agency-rollout/path';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast, useToasts } from '@/stores/toast';
import {
    type AgencyTemplate,
    type ApplyResult,
    PORTABLE_KINDS,
    type PortableKind,
    useAgencyOverview,
    useAgencyTemplates,
    useClientItems,
    useCopyBetweenClients,
    useDeleteTemplate,
    useSaveTemplate,
} from './api';
import { Warnings } from './Warnings';

/* «Plantillas de la agencia» (M22): biblioteca portable entre clientes. */
export function TemplatesTab() {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const templates = useAgencyTemplates(workspace.id);
    const remove = useDeleteTemplate(workspace.id);
    const [kind, setKind] = useState<PortableKind | 'all'>('all');
    const [dialog, setDialog] = useState<'save' | 'copy' | null>(null);
    const [deleting, setDeleting] = useState<AgencyTemplate | null>(null);

    if (blockedByError(templates)) {
        return <ErrorState error={templates.error} onRetry={() => void templates.refetch()} />;
    }
    const all = templates.data?.templates ?? [];
    const list = all.filter((x) => kind === 'all' || x.kind === kind);

    return (
        <div className="igr:space-y-4">
            <StaleLine query={templates} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:max-w-2xl igr:text-support igr:text-muted-foreground">{t('agency.templates.intro')}</p>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button variant="outline" onClick={() => setDialog('copy')}>
                        <Copy aria-hidden />
                        {t('agency.templates.copy')}
                    </Button>
                    <Button onClick={() => setDialog('save')}>
                        <Plus aria-hidden />
                        {t('agency.templates.save')}
                    </Button>
                </div>
            </div>
            {all.length > 0 ? (
                <Select value={kind} onChange={(e) => setKind(e.target.value as PortableKind | 'all')} className="igr:w-56" aria-label={t('agency.templates.kind_filter')}>
                    <option value="all">{t('agency.templates.all_kinds')}</option>
                    {PORTABLE_KINDS.map((k) => (
                        <option key={k} value={k}>
                            {t(`agency.templates.kinds.${k}`)}
                        </option>
                    ))}
                </Select>
            ) : null}
            {templates.isPending ? (
                <Skeleton className="igr:h-40 igr:w-full" />
            ) : list.length === 0 ? (
                <EmptyState
                    icon={Library}
                    title={t(all.length === 0 ? 'agency.templates.empty' : 'agency.templates.emptyKind')}
                    description={all.length === 0 ? t('agency.templates.emptyHelp') : undefined}
                />
            ) : (
                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                    {list.map((tpl) => (
                        <Card key={tpl.id} className="igr:flex igr:flex-col igr:p-4">
                            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                                <div className="igr:min-w-0">
                                    <h3 className="igr:text-body igr:font-semibold igr:break-words">{tpl.name}</h3>
                                    <div className="igr:text-caption igr:text-muted-foreground">
                                        {tpl.source_workspace ? t('agency.templates.from', { client: tpl.source_workspace }) : null}
                                        {tpl.updated_at ? ` · ${formatDate(tpl.updated_at, i18n.language)}` : null}
                                    </div>
                                </div>
                                <Badge variant="secondary">{t(`agency.templates.kinds.${tpl.kind}`)}</Badge>
                            </div>
                            {tpl.description ? <p className="igr:mt-2 igr:text-support">{tpl.description}</p> : null}
                            {tpl.includes.templates + tpl.includes.segments > 0 ? (
                                <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">
                                    {t('agency.templates.includes', {
                                        what: [
                                            tpl.includes.templates > 0 ? t('agency.templates.withTemplates', { count: tpl.includes.templates }) : null,
                                            tpl.includes.segments > 0 ? t('agency.templates.withSegments', { count: tpl.includes.segments }) : null,
                                        ]
                                            .filter(Boolean)
                                            .join(t('agency.templates.and')),
                                    })}
                                </p>
                            ) : null}
                            <Warnings className="igr:mt-2" label={t('agency.templates.warnings', { count: tpl.warnings.length })} items={tpl.warnings} />
                            <Standing template={tpl} className="igr:mt-2" />
                            <div className="igr:mt-auto igr:flex igr:justify-end igr:gap-2 igr:pt-3">
                                <Button size="icon" variant="ghost" className="igr:size-8" aria-label={t('agency.templates.delete')} onClick={() => setDeleting(tpl)}>
                                    <Trash2 aria-hidden />
                                </Button>
                                <CarryLink template={tpl} />
                            </div>
                        </Card>
                    ))}
                </div>
            )}
            <SaveDialog mode={dialog} onClose={() => setDialog(null)} />
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                tone="danger"
                title={t('agency.templates.deleteTitle', { name: deleting?.name })}
                description={t('agency.templates.deleteHelp')}
                confirmLabel={t('agency.templates.delete')}
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined), onSettled: () => setDeleting(null) })
                }
            />
        </div>
    );
}

function useClients() {
    const { workspace } = useWorkspace();
    const overview = useAgencyOverview(workspace.id);
    return overview.data?.clients ?? [];
}

/** Guardar en la biblioteca o copiar directo: origen → tipo → elemento (→ destinos). */
function SaveDialog({ mode, onClose }: { mode: 'save' | 'copy' | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clients = useClients();
    const [source, setSource] = useState('');
    const [kind, setKind] = useState<PortableKind>('flow');
    const [item, setItem] = useState('');
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [targets, setTargets] = useState<string[]>([]);
    const [results, setResults] = useState<ApplyResult[] | null>(null);
    const items = useClientItems(workspace.id, source, kind);
    const save = useSaveTemplate(workspace.id);
    const copy = useCopyBetweenClients(workspace.id);
    // ¿Ya está en la biblioteca? Entonces se guarda como una mejora de esa plantilla y no como otra (0.94.0).
    const known = useCarry(workspace.id, { workspace: source, kind, id: item }, '', mode === 'save').data?.templates[0];
    const [other, setOther] = useState(false);
    const same = other ? undefined : known;
    const improve = useSaveImprovement(workspace.id, known?.id ?? '');
    const navigate = useNavigate();
    const sourceAccount = clients.find((c) => c.id === source)?.account?.id;
    const reset = () => {
        setSource('');
        setItem('');
        setName('');
        setDescription('');
        setTargets([]);
        setResults(null);
        setOther(false);
        onClose();
    };
    const onError = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    const carry = (template: string) => void navigate(rolloutPath(workspace.id, template));

    return (
        <Dialog open={mode !== null} onOpenChange={(open) => (open ? null : reset())}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{mode === 'copy' ? t('agency.templates.copy_title') : t('agency.templates.save')}</DialogTitle>
                    <DialogDescription>{t(mode === 'copy' ? 'agency.templates.copy_help' : 'agency.templates.save_help')}</DialogDescription>
                </DialogHeader>
                {results ? (
                    <ResultsList results={results} />
                ) : (
                    <div className="igr:space-y-3">
                        <Field label={t('agency.templates.source')}>
                            {(field) => (
                                <Select {...field} value={source} onChange={(e) => (setSource(e.target.value), setItem(''), setTargets([]))}>
                                    <option value="">{t('agency.templates.pick_item')}</option>
                                    {clients.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                        <Field label={t('agency.templates.kind_filter')}>
                            {(field) => (
                                <Select {...field} value={kind} onChange={(e) => (setKind(e.target.value as PortableKind), setItem(''))}>
                                    {PORTABLE_KINDS.map((k) => (
                                        <option key={k} value={k}>
                                            {t(`agency.templates.kinds.${k}`)}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                        <Field label={t('agency.templates.item')}>
                            {(field) => (
                                <Select {...field} value={item} onChange={(e) => (setItem(e.target.value), setOther(false))} disabled={source === ''}>
                                    <option value="">{t('agency.templates.pick_item')}</option>
                                    {(items.data?.items ?? []).map((x) => (
                                        <option key={x.id} value={x.id}>
                                            {x.name}
                                            {x.detail ? ` · ${x.detail}` : ''}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                        {mode === 'save' && same ? (
                            <Callout tone="info" title={t('agencyRollout.library.already', { name: same.name })}>
                                {t(same.news ? 'agencyRollout.library.alreadyNews' : 'agencyRollout.library.alreadySame')}
                            </Callout>
                        ) : mode === 'save' ? (
                            <>
                                <Field label={t('agency.templates.name')}>{(field) => <Input {...field} value={name} onChange={(e) => setName(e.target.value)} maxLength={160} />}</Field>
                                <Field label={t('agency.templates.description')}>
                                    {(field) => <Textarea {...field} value={description} onChange={(e) => setDescription(e.target.value)} rows={2} maxLength={1000} />}
                                </Field>
                            </>
                        ) : (
                            <TargetPicker
                                clients={clients.filter((c) => c.id !== source && c.account?.id === sourceAccount)}
                                value={targets}
                                onChange={setTargets}
                            />
                        )}
                    </div>
                )}
                <DialogFooter>
                    {results ? (
                        <Button onClick={reset}>{t('common.close')}</Button>
                    ) : mode === 'save' && same ? (
                        <>
                            <Button variant="ghost" onClick={() => setOther(true)}>
                                {t('agencyRollout.library.saveOther')}
                            </Button>
                            <Button
                                loading={improve.isPending}
                                onClick={() => (same.news ? improve.mutate({ source_workspace: source, id: item }, { onSuccess: ({ template }) => (reset(), carry(template.id)), onError }) : (reset(), carry(same.id)))}
                            >
                                {t(same.news ? 'agencyRollout.library.saveImprovement' : 'agencyRollout.library.carry')}
                            </Button>
                        </>
                    ) : mode === 'save' ? (
                        <Button
                            disabled={source === '' || item === ''}
                            loading={save.isPending}
                            onClick={() =>
                                save.mutate(
                                    { source_workspace: source, kind, id: item, name: name || undefined, description: description || undefined },
                                    {
                                        onSuccess: ({ template }) => {
                                            useToasts.getState().push({ title: t('agency.templates.saved'), tone: 'success', action: { label: t('agencyRollout.library.carry'), onClick: () => carry(template.id) } });
                                            reset();
                                        },
                                        onError,
                                    },
                                )
                            }
                        >
                            {t('agency.templates.save')}
                        </Button>
                    ) : (
                        <Button
                            disabled={source === '' || item === '' || targets.length === 0}
                            loading={copy.isPending}
                            onClick={() => copy.mutate({ source_workspace: source, kind, id: item, workspaces: targets }, { onSuccess: (r) => setResults(r.results), onError })}
                        >
                            {t('agency.templates.copy')}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function TargetPicker({ clients, value, onChange }: { clients: { id: string; name: string }[]; value: string[]; onChange: (v: string[]) => void }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:space-y-1.5">
            <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('agency.templates.targets')}</legend>
            <div className="igr:max-h-56 igr:space-y-1 igr:overflow-y-auto igr:rounded-md igr:border igr:p-2">
                {clients.map((c) => (
                    <label key={c.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                        <input
                            type="checkbox"
                            checked={value.includes(c.id)}
                            onChange={(e) => onChange(e.target.checked ? [...value, c.id] : value.filter((x) => x !== c.id))}
                        />
                        {c.name}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

function ResultsList({ results }: { results: ApplyResult[] }) {
    const { t } = useTranslation();
    return (
        <ul className="igr:space-y-2 igr:text-support">
            {results.map((r) => (
                <li key={r.workspace_id} className="igr:rounded-md igr:border igr:p-2">
                    <div className="igr:font-medium">{r.workspace}</div>
                    <div className={r.ok ? 'igr:text-muted-foreground' : 'igr:text-destructive'}>
                        {r.ok ? t('agency.templates.result_ok', { name: r.name ?? '' }) : t('agency.templates.result_error', { error: r.error ?? '' })}
                    </div>
                    {(r.warnings ?? []).length > 0 ? (
                        <ul className="igr:mt-1 igr:list-disc igr:pl-4 igr:text-caption igr:text-muted-foreground">
                            {(r.warnings ?? []).map((w) => (
                                <li key={w}>{w}</li>
                            ))}
                        </ul>
                    ) : null}
                </li>
            ))}
        </ul>
    );
}
