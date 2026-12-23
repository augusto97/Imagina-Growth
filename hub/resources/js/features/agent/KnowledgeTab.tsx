import { ChevronDown, Eye, FileText, Globe, HelpCircle, type LucideIcon, NotebookPen, Pencil, Plus, RefreshCw, Trash2, Upload } from 'lucide-react';
import { type SyntheticEvent, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FileField } from '@/components/ui/file-field';
import { HelpTip } from '@/components/ui/help-tip';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Progress } from '@/components/ui/progress';
import { Skeleton, SkeletonCard } from '@/components/ui/skeleton';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatNumber, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import {
    countWords,
    fileProblem,
    formatBytes,
    type KnowledgeGap,
    type KnowledgeProfile,
    type KnowledgeResponse,
    type KnowledgeSource,
    PROFILE_PARTS,
    type ProfileForm,
    profileForm,
    type ProfileKey,
    profileMeter,
    profilePayload,
    profileWords,
    semanticLine,
    type SourceKind,
    togglePage,
} from './knowledge';
import { useAnswerGap, useDeleteSource, useDismissGap, useGaps, useImportWeb, useKnowledge, useResyncSource, useSaveProfile, useSaveSource, useSourceDetail, useWebPages } from './knowledgeApi';
import { ConflictDialog } from './ConflictDialog';
import { useConflictGuard } from './Conflicts';
import { type DraftConflict, draftConflict, useDraftForm } from './draftForm';
import { SaveBar } from './SaveBar';

/** Orden en pantalla: lo largo a todo el ancho y lo corto en pares (el agente lo lee en el orden de PROFILE_KEYS). */
const FORM_ORDER: readonly ProfileKey[] = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'other', 'faq'];
const WIDE: readonly ProfileKey[] = ['about', 'offer', 'faq'];

const KIND_ICON: Record<SourceKind, LucideIcon> = { faq: HelpCircle, text: NotebookPen, file: FileText, web: Globe };

/** La caja crece con lo que se escribe: antes cortaba el final del horario o de la dirección. */
const GROWS = 'igr:max-h-96 igr:scroll-mb-32 igr:[field-sizing:content]';

/**
 * «Lo que sabe» el agente (0.5.0, M11): la ficha del negocio (siempre en sus instrucciones, con el medidor de
 * palabras), la biblioteca que busca solo cuando hace falta y las preguntas que no supo responder.
 */
export function KnowledgeTab({ store, raised = false }: { store: boolean; raised?: boolean }) {
    const { workspace } = useWorkspace();
    const knowledge = useKnowledge(workspace.id);

    if (blockedByError(knowledge)) return <ErrorState error={knowledge.error} onRetry={() => void knowledge.refetch()} />;
    if (!knowledge.data) {
        return (
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
                <SkeletonCard />
                <SkeletonCard />
            </div>
        );
    }
    const data = knowledge.data;
    return (
        <>
            <StaleLine query={knowledge} />
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
                <ProfileCard key={workspace.id} data={data} store={store} raised={raised} />
                <LibraryCard data={data} />
            </div>
        </>
    );
}

/** `raised`: la barra de guardar de la página también está a la vista; la de la ficha sube para no taparla. */
function ProfileCard({ data, store, raised }: { data: KnowledgeResponse; store: boolean; raised: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveProfile(workspace.id);
    const server = useMemo(() => profileForm(data.profile), [data.profile]);
    const draft = useDraftForm(server, profilePayload, PROFILE_PARTS);
    const { form, dirty } = draft;
    const sections = form.profile;
    const [error, setError] = useState<string | null>(null);
    const [conflict, setConflict] = useState<DraftConflict<ProfileForm> | null>(null);
    const max = data.profile.max_words;
    const words = profileWords(sections);
    const meter = profileMeter(words, max);
    const variant = store ? 'store' : 'services';

    const submit = (overwrite = false) => {
        setError(null);
        save.mutate(
            { patch: draft.patch, overwrite },
            {
                onSuccess: (r) => {
                    setConflict(null);
                    draft.saved(form, profileForm(r.profile));
                    toast.success(t('agent.knowledge.profile.saved'));
                },
                onError: (err) => {
                    const other = draftConflict<ProfileForm>(err, (body) => profileForm(body.profile as KnowledgeProfile));
                    if (other) return setConflict(other);
                    setConflict(null);
                    if (isApiError(err, 'validation')) setError(err.fieldErrors.profile ?? Object.values(err.fieldErrors)[0] ?? null);
                    toast.error(errorMessage(err, t));
                },
            },
        );
    };

    // La ficha se guarda aparte y vive en esta parte de la sección: cambiar de parte la cerraba y se perdía lo escrito (0.84.0).
    const over = meter.tone === 'over';
    useUnsaved(dirty, over ? undefined : () => submit(), { within: ['seccion', 'parte'] });

    return (
        <form
            className="igr:min-w-0 igr:space-y-3"
            onSubmit={(e: SyntheticEvent) => {
                e.preventDefault();
                submit();
            }}
        >
            <ConflictDialog
                fields={conflict?.fields.map((f) => (f === 'scope' ? t('agent.page.knows.scope') : t(`agent.knowledge.profile.labels.${variant}.${f.replace('profile.', '')}`))) ?? null}
                saving={save.isPending}
                onClose={() => setConflict(null)}
                onKeepMine={() => submit(true)}
                onTakeTheirs={() => {
                    if (conflict) draft.take(conflict.current, conflict.fields);
                    setConflict(null);
                }}
            />
            <Card>
                <CardHeading
                    as="h3"
                    title={t('agent.knowledge.profile.title')}
                    description={t('agent.knowledge.profile.description')}
                    help={<HelpTip label={t('agent.knowledge.cheap.title')} content={t('agent.knowledge.cheap.body')} />}
                />
                <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <div aria-live="polite">
                        <div className="igr:mb-1.5 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <span className={cn(over && 'igr:font-medium igr:text-destructive')}>
                                {t('agent.knowledge.profile.meter', { words: formatNumber(words), max: formatNumber(max) })}
                            </span>
                            {meter.tone !== 'ok' ? <Badge variant={over ? 'destructive' : 'warning'}>{t(`agent.knowledge.profile.meterTone.${meter.tone}`)}</Badge> : null}
                        </div>
                        <Progress value={meter.pct / 100} tone={meter.tone === 'ok' ? 'brand' : 'warning'} label={t('agent.knowledge.profile.meterLabel')} />
                    </div>
                    <div>
                        <Label htmlFor="kb-scope">{t('agent.page.knows.scope')}</Label>
                        <Textarea
                            id="kb-scope"
                            className={cn('igr:mt-1.5', GROWS)}
                            rows={2}
                            maxLength={500}
                            disabled={!data.can_manage}
                            placeholder={t(store ? 'agent.settings.scopePlaceholder' : 'agent.page.knows.scopePlaceholderServices')}
                            value={form.scope ?? ''}
                            onChange={(e) => draft.change((f) => ({ ...f, scope: e.target.value }))}
                        />
                    </div>
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                        {FORM_ORDER.map((key) => (
                            // Dos renglones de la rejilla por campo: si un nombre ocupa dos líneas, las cajas vecinas siguen parejas.
                            <div key={key} className={cn('igr:md:row-span-2 igr:md:grid igr:md:grid-rows-subgrid igr:md:gap-y-1.5', WIDE.includes(key) && 'igr:md:col-span-2')}>
                                <Label htmlFor={`kb-${key}`} className="igr:md:self-end">
                                    {t(`agent.knowledge.profile.labels.${variant}.${key}`)}
                                </Label>
                                <Textarea
                                    id={`kb-${key}`}
                                    className={cn('igr:mt-1.5 igr:md:mt-0', GROWS, (key === 'offer' || key === 'faq') && 'igr:min-h-28')}
                                    rows={key === 'offer' || key === 'faq' ? 4 : 2}
                                    disabled={!data.can_manage}
                                    placeholder={t(`agent.knowledge.profile.placeholders.${variant}.${key}`)}
                                    value={sections[key]}
                                    onChange={(e) => draft.change((f) => ({ ...f, profile: { ...f.profile, [key]: e.target.value } }))}
                                />
                            </div>
                        ))}
                    </div>
                    <FieldError message={error ?? undefined} />
                </div>
            </Card>
            {dirty && data.can_manage ? (
                <SaveBar
                    label={t('agent.knowledge.profile.save')}
                    saving={save.isPending}
                    blocked={over}
                    onSave={() => submit()}
                    onDiscard={() => {
                        setError(null);
                        draft.reset();
                    }}
                    raised={raised}
                />
            ) : null}
        </form>
    );
}

function LibraryCard({ data }: { data: KnowledgeResponse }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const resync = useResyncSource(workspace.id);
    const remove = useDeleteSource(workspace.id);
    const [editing, setEditing] = useState<{ kind: SourceKind; source?: KnowledgeSource } | null>(null);
    const [viewing, setViewing] = useState<string | null>(null);
    const [deleting, setDeleting] = useState<KnowledgeSource | null>(null);
    const [importing, setImporting] = useState(false);
    const full = data.usage.sources >= data.usage.max_sources;
    const semantic = semanticLine(data.semantic);

    return (
        <Card className="igr:min-w-0 igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('agent.knowledge.library.title')}
                description={t('agent.knowledge.library.description')}
                help={<HelpTip label={t('agent.knowledge.library.helpLabel')} content={t(data.semantic?.state === 'off' ? 'agent.knowledge.library.helpWords' : 'agent.knowledge.library.help')} />}
                action={
                    data.can_manage ? (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button type="button" size="sm" variant="outline" disabled={full}>
                                    <Plus aria-hidden />
                                    {t('agent.knowledge.library.add')}
                                    <ChevronDown className="igr:text-muted-foreground" aria-hidden />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                {(['faq', 'text', 'file', 'web'] as const).map((kind) => {
                                    const Icon = KIND_ICON[kind];
                                    return (
                                        <DropdownMenuItem key={kind} onSelect={() => setEditing({ kind })}>
                                            <Icon aria-hidden />
                                            {t(`agent.knowledge.kinds.${kind}`)}
                                        </DropdownMenuItem>
                                    );
                                })}
                                {data.site_url ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem onSelect={() => setImporting(true)}>
                                            <Upload aria-hidden />
                                            {t('agent.knowledge.library.importWeb')}
                                        </DropdownMenuItem>
                                    </>
                                ) : null}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    ) : undefined
                }
            />
            {full || semantic ? (
                <div className="igr:-mt-2 igr:space-y-1 igr:px-4 igr:pb-4 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                    {full ? <p className="igr:text-warning">{t('agent.knowledge.library.full')}</p> : null}
                    {semantic ? <p>{t(semantic.key, { ready: formatNumber(semantic.ready), total: formatNumber(semantic.total) })}</p> : null}
                </div>
            ) : null}
            {data.sources.length === 0 ? (
                <p className="igr:border-t igr:px-4 igr:py-8 igr:text-center igr:text-support igr:text-pretty igr:text-muted-foreground igr:sm:px-5">{t('agent.knowledge.library.empty')}</p>
            ) : (
                <>
                    <ul className={CARD_ROWS} aria-label={t('agent.knowledge.library.title')}>
                        {data.sources.map((s) => (
                            <SourceRow
                                key={s.id}
                                source={s}
                                canManage={data.can_manage}
                                onView={() => setViewing(s.id)}
                                onEdit={() => setEditing({ kind: s.kind, source: s })}
                                onResync={() => resync.mutate(s.id, { onError: (err) => toast.error(errorMessage(err, t)) })}
                                onDelete={() => setDeleting(s)}
                            />
                        ))}
                    </ul>
                    <p className="igr:border-t igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                        {t('agent.knowledge.library.usage', {
                            sources: formatNumber(data.usage.sources),
                            max: formatNumber(data.usage.max_sources),
                            words: formatNumber(data.usage.words),
                        })}
                    </p>
                </>
            )}
            {editing ? <SourceDialog kind={editing.kind} source={editing.source} limits={data.limits} onClose={() => setEditing(null)} /> : null}
            <SourceDetailDialog id={viewing} onClose={() => setViewing(null)} />
            {importing ? <ImportWebDialog max={data.limits.web_import_pages} onClose={() => setImporting(false)} /> : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => (open ? null : setDeleting(null))}
                tone="danger"
                title={t('agent.knowledge.library.deleteTitle', { title: deleting?.title ?? '' })}
                description={t('agent.knowledge.library.deleteBody')}
                confirmLabel={t('agent.knowledge.library.delete')}
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, {
                        onSuccess: () => {
                            setDeleting(null);
                            toast.success(t('agent.knowledge.library.deleted'));
                        },
                        onError: (err) => toast.error(errorMessage(err, t)),
                    })
                }
            />
        </Card>
    );
}

function SourceRow({ source: s, canManage, onView, onEdit, onResync, onDelete }: { source: KnowledgeSource; canManage: boolean; onView: () => void; onEdit: () => void; onResync: () => void; onDelete: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const Icon = KIND_ICON[s.kind];
    const detail = s.kind === 'web' ? s.url : s.kind === 'file' && s.file_name ? `${s.file_name} · ${formatBytes(s.bytes)}` : null;
    // Un archivo y una página se leen (y se vuelven a leer); lo que se escribió aquí no necesita fecha.
    const read = s.synced_at && (s.kind === 'web' || s.kind === 'file') ? t(`agent.knowledge.library.synced_${s.kind}`, { when: formatRelative(s.synced_at, workspace.locale) }) : null;
    return (
        <li className={cn(CARD_ROW, 'igr:items-start')}>
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-support igr:font-medium" title={s.title}>
                    {s.title}
                </p>
                <p className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                    <span>{[t(`agent.knowledge.kinds.${s.kind}`), read].filter(Boolean).join(' · ')}</span>
                    {s.status !== 'ready' ? <Badge variant={s.status === 'failed' ? 'destructive' : 'info'}>{t(`agent.knowledge.status.${s.status}`)}</Badge> : null}
                </p>
                {detail && detail !== s.title ? <p className="igr:mt-0.5 igr:truncate igr:text-caption igr:text-muted-foreground">{detail}</p> : null}
                {s.status === 'failed' && s.error_message ? <p className="igr:mt-1 igr:text-caption igr:text-destructive">{s.error_message}</p> : null}
            </div>
            <MoreMenu size="sm" label={t('agent.knowledge.library.options', { title: s.title })}>
                <DropdownMenuItem onSelect={onView} disabled={s.chunks === 0}>
                    <Eye aria-hidden />
                    {t('agent.knowledge.library.view')}
                </DropdownMenuItem>
                {canManage ? (
                    <>
                        <DropdownMenuItem onSelect={onEdit}>
                            <Pencil aria-hidden />
                            {t('agent.knowledge.library.edit')}
                        </DropdownMenuItem>
                        {s.can_resync ? (
                            <DropdownMenuItem onSelect={onResync} disabled={s.status === 'processing'}>
                                <RefreshCw aria-hidden />
                                {t('agent.knowledge.library.resync')}
                            </DropdownMenuItem>
                        ) : null}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem className="igr:text-destructive" onSelect={onDelete}>
                            <Trash2 aria-hidden />
                            {t('agent.knowledge.library.deleteLabel')}
                        </DropdownMenuItem>
                    </>
                ) : null}
            </MoreMenu>
        </li>
    );
}

function SourceDialog({ kind, source, limits, onClose }: { kind: SourceKind; source?: KnowledgeSource; limits: KnowledgeResponse['limits']; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveSource(workspace.id);
    const conflicts = useConflictGuard();
    const [title, setTitle] = useState(source && kind !== 'faq' ? source.title : '');
    const [question, setQuestion] = useState(source?.question ?? '');
    const [body, setBody] = useState(source?.body ?? '');
    const [url, setUrl] = useState(source?.url ?? '');
    const [file, setFile] = useState<File | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const detail = useSourceDetail(workspace.id, source && kind === 'text' ? source.id : null);
    // El texto largo no viene en la lista: se completa con el detalle al editar.
    const [loadedBody, setLoadedBody] = useState(false);
    if (!loadedBody && detail.data?.source.body != null && body === '') {
        setLoadedBody(true);
        setBody(detail.data.source.body);
    }

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        setErrors({});
        if (file) {
            const problem = fileProblem(file, limits.file_mb, limits.file_types);
            if (problem) {
                setErrors({ file: t(`agent.knowledge.dialog.fileProblem.${problem}`, { mb: limits.file_mb }) });
                return;
            }
        }
        // Una pregunta frecuente o un texto se revisan antes de guardar: ¿chocan o repiten algo que ya sabe? (0.14.0)
        if (kind === 'faq' || kind === 'text') {
            conflicts.guard({ text: body, question: kind === 'faq' ? question : title, ref: source?.id ?? null }, (replaces) => send(replaces));
            return;
        }
        send([]);
    };
    const send = (replaces: string[]) => {
        const base =
            kind === 'faq'
                ? { kind, question, body }
                : kind === 'text'
                  ? { kind, title, body }
                  : kind === 'web'
                    ? { kind, title, url }
                    : { kind, title, file };
        const input = replaces.length > 0 ? { ...base, replaces } : base;
        save.mutate(
            { id: source?.id, input },
            {
                onSuccess: () => {
                    toast.success(t('agent.knowledge.dialog.saved'));
                    onClose();
                },
                onError: (err) => {
                    if (isApiError(err, 'validation')) setErrors(err.fieldErrors);
                    toast.error(errorMessage(err, t));
                },
            },
        );
    };
    const needsFile = kind === 'file' && !source && file === null;

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-xl">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t(source ? 'agent.knowledge.dialog.editTitle' : `agent.knowledge.dialog.add.${kind}`)}</DialogTitle>
                        <DialogDescription>{t(`agent.knowledge.dialog.help.${kind}`, { mb: limits.file_mb })}</DialogDescription>
                    </DialogHeader>
                    {kind === 'faq' ? (
                        <>
                            <div>
                                <Label htmlFor="kb-question">{t('agent.knowledge.dialog.question')}</Label>
                                <Input id="kb-question" className="igr:mt-1.5" maxLength={500} required value={question} placeholder={t('agent.knowledge.dialog.questionPlaceholder')} onChange={(e) => setQuestion(e.target.value)} />
                                <FieldError message={errors.question} />
                            </div>
                            <div>
                                <Label htmlFor="kb-answer">{t('agent.knowledge.dialog.answer')}</Label>
                                <Textarea id="kb-answer" className="igr:mt-1.5" rows={5} maxLength={5000} required value={body} placeholder={t('agent.knowledge.dialog.answerPlaceholder')} onChange={(e) => setBody(e.target.value)} />
                                <FieldError message={errors.body} />
                            </div>
                        </>
                    ) : (
                        <div>
                            <Label htmlFor="kb-title">{t('agent.knowledge.dialog.title')}</Label>
                            <Input id="kb-title" className="igr:mt-1.5" maxLength={200} value={title} placeholder={t('agent.knowledge.dialog.titlePlaceholder')} onChange={(e) => setTitle(e.target.value)} />
                            <FieldError message={errors.title} />
                        </div>
                    )}
                    {kind === 'text' ? (
                        <div>
                            <Label htmlFor="kb-body">{t('agent.knowledge.dialog.body')}</Label>
                            <Textarea id="kb-body" className="igr:mt-1.5 igr:font-mono" rows={12} maxLength={200000} required value={body} placeholder={t('agent.knowledge.dialog.bodyPlaceholder')} onChange={(e) => setBody(e.target.value)} />
                            <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('agent.knowledge.dialog.bodyWords', { count: countWords(body) })}</p>
                            <FieldError message={errors.body} />
                        </div>
                    ) : null}
                    {kind === 'web' ? (
                        <div>
                            <Label htmlFor="kb-url">{t('agent.knowledge.dialog.url')}</Label>
                            <Input id="kb-url" type="url" className="igr:mt-1.5" maxLength={1000} required value={url} placeholder={t('agent.knowledge.dialog.urlPlaceholder')} onChange={(e) => setUrl(e.target.value)} />
                            <FieldError message={errors.url} />
                        </div>
                    ) : null}
                    {kind === 'file' ? (
                        <div>
                            <Label htmlFor="kb-file">{t(source ? 'agent.knowledge.dialog.replaceFile' : 'agent.knowledge.dialog.file')}</Label>
                            <FileField id="kb-file" className="igr:mt-1.5" accept={limits.file_types.map((x) => `.${x}`).join(',')} file={file} onChange={setFile} />
                            {source?.file_name ? <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('agent.knowledge.dialog.currentFile', { name: source.file_name })}</p> : null}
                            <FieldError message={errors.file} />
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('agent.knowledge.dialog.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending || conflicts.checking} disabled={needsFile}>
                            {t(source ? 'agent.knowledge.dialog.saveChanges' : 'agent.knowledge.dialog.add.button')}
                        </Button>
                    </DialogFooter>
                </form>
                {conflicts.dialog}
            </DialogContent>
        </Dialog>
    );
}

function SourceDetailDialog({ id, onClose }: { id: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const detail = useSourceDetail(workspace.id, id);
    return (
        <Dialog open={id !== null} onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{detail.data?.source.title ?? t('agent.knowledge.detail.title')}</DialogTitle>
                    <DialogDescription>{t('agent.knowledge.detail.description')}</DialogDescription>
                </DialogHeader>
                {detail.isPending ? <SkeletonCard /> : null}
                {detail.data ? (
                    <ol className="igr:max-h-[60vh] igr:space-y-3 igr:overflow-y-auto">
                        {detail.data.chunks.map((c) => (
                            <li key={c.position} className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                                {c.heading ? <p className="igr:text-caption igr:font-semibold igr:text-muted-foreground">{c.heading}</p> : null}
                                <p className="igr:mt-1 igr:text-support igr:whitespace-pre-wrap">{c.text}</p>
                            </li>
                        ))}
                    </ol>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

function ImportWebDialog({ max, onClose }: { max: number; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const pages = useWebPages(workspace.id, true);
    const importWeb = useImportWeb(workspace.id);
    const [selected, setSelected] = useState<string[]>([]);
    const available = (pages.data?.pages ?? []).filter((p) => !p.imported);

    const submit = () => {
        const chosen = available.filter((p) => selected.includes(p.url)).map((p) => ({ url: p.url, title: p.title }));
        importWeb.mutate(chosen, {
            onSuccess: (r) => {
                toast.success(t('agent.knowledge.import.done', { count: r.sources.length }));
                onClose();
            },
            onError: (err) => toast.error(errorMessage(err, t)),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('agent.knowledge.import.title')}</DialogTitle>
                    <DialogDescription>{t('agent.knowledge.import.description', { max })}</DialogDescription>
                </DialogHeader>
                {pages.isPending ? <SkeletonCard /> : null}
                <StaleLine query={pages} />
                {blockedByError(pages) ? <ErrorState error={pages.error} onRetry={() => void pages.refetch()} /> : null}
                {pages.data && pages.data.pages.length === 0 ? (
                    <Callout tone="warning">{pages.data.error_message ?? t('agent.knowledge.import.noSitemap')}</Callout>
                ) : null}
                {pages.data && pages.data.pages.length > 0 ? (
                    <>
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <span>{t('agent.knowledge.import.selected', { count: selected.length, max })}</span>
                            <Button type="button" size="sm" variant="ghost" onClick={() => setSelected(selected.length > 0 ? [] : available.slice(0, max).map((p) => p.url))}>
                                {selected.length > 0 ? t('agent.knowledge.import.none') : t('agent.knowledge.import.firstN', { count: Math.min(max, available.length) })}
                            </Button>
                        </div>
                        <ul className="igr:max-h-[50vh] igr:divide-y igr:overflow-y-auto igr:rounded-lg igr:border">
                            {pages.data.pages.map((p) => (
                                <li key={p.url}>
                                    <label className={cn('igr:flex igr:items-start igr:gap-2.5 igr:p-2.5', p.imported ? 'igr:text-muted-foreground' : 'igr:cursor-pointer igr:hover:bg-accent/60')}>
                                        <Checkbox
                                            className="igr:mt-0.5"
                                            checked={p.imported || selected.includes(p.url)}
                                            disabled={p.imported || (!selected.includes(p.url) && selected.length >= max)}
                                            onChange={() => setSelected((prev) => togglePage(prev, p.url, max))}
                                        />
                                        <span className="igr:min-w-0">
                                            <span className="igr:block igr:text-support igr:font-medium">{p.title}</span>
                                            <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{p.url}</span>
                                        </span>
                                        {p.imported ? <Badge variant="secondary" className="igr:ml-auto">{t('agent.knowledge.import.already')}</Badge> : null}
                                    </label>
                                </li>
                            ))}
                        </ul>
                    </>
                ) : null}
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('agent.knowledge.dialog.cancel')}
                    </Button>
                    <Button type="button" loading={importWeb.isPending} disabled={selected.length === 0} onClick={submit}>
                        {t('agent.knowledge.import.submit', { count: selected.length })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Las preguntas de clientes que no supo responder (en «Por revisar» desde la 0.14.0). */
export function GapsCard({ open, canManage }: { open: number; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const gaps = useGaps(workspace.id, 'open', open > 0);
    const dismiss = useDismissGap(workspace.id);
    const [answering, setAnswering] = useState<KnowledgeGap | null>(null);

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('agent.knowledge.gaps.title')}
                description={open === 0 ? t('agent.knowledge.gaps.empty') : t('agent.knowledge.gaps.description')}
                help={open > 0 ? <Badge variant="secondary">{formatNumber(open)}</Badge> : undefined}
            />
            {open > 0 && gaps.isPending ? <Skeleton className="igr:mx-4 igr:mb-4 igr:h-20 igr:rounded-lg igr:sm:mx-5" /> : null}
            {gaps.data && gaps.data.data.length > 0 ? (
                <ul className={CARD_ROWS} aria-label={t('agent.knowledge.gaps.title')}>
                    {gaps.data.data.map((g) => (
                        <li key={g.id} className={cn(CARD_ROW, 'igr:flex-wrap')}>
                            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                                <p className="igr:text-support">«{g.question}»</p>
                                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">
                                    {t('agent.knowledge.gaps.times', { count: g.times })} · {t('agent.knowledge.gaps.last', { date: formatDate(g.last_asked_at, workspace.locale, workspace.timezone) })}
                                </p>
                            </div>
                            {canManage ? (
                                <div className="igr:flex igr:shrink-0 igr:gap-1.5">
                                    <Button type="button" size="sm" variant="ghost" loading={dismiss.isPending && dismiss.variables === g.id} onClick={() => dismiss.mutate(g.id, { onError: (err) => toast.error(errorMessage(err, t)) })}>
                                        {t('agent.knowledge.gaps.dismiss')}
                                    </Button>
                                    <Button type="button" size="sm" variant="outline" onClick={() => setAnswering(g)}>
                                        {t('agent.knowledge.gaps.answer')}
                                    </Button>
                                </div>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}
            {answering ? <AnswerGapDialog gap={answering} onClose={() => setAnswering(null)} /> : null}
        </Card>
    );
}

function AnswerGapDialog({ gap, onClose }: { gap: KnowledgeGap; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const answer = useAnswerGap(workspace.id);
    const conflicts = useConflictGuard();
    const [question, setQuestion] = useState(gap.question);
    const [text, setText] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        conflicts.guard({ text, question }, (replaces) => save(replaces));
    };
    const save = (replaces: string[]) => {
        answer.mutate(
            { id: gap.id, question, answer: text, replaces },
            {
                onSuccess: () => {
                    toast.success(t('agent.knowledge.gaps.answered'));
                    onClose();
                },
                onError: (err) => {
                    if (isApiError(err, 'validation')) setErrors(err.fieldErrors);
                    toast.error(errorMessage(err, t));
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-xl">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('agent.knowledge.gaps.answerTitle')}</DialogTitle>
                        <DialogDescription>{t('agent.knowledge.gaps.answerHelp')}</DialogDescription>
                    </DialogHeader>
                    <div>
                        <Label htmlFor="gap-question">{t('agent.knowledge.dialog.question')}</Label>
                        <Input id="gap-question" className="igr:mt-1.5" maxLength={500} required value={question} onChange={(e) => setQuestion(e.target.value)} />
                        <FieldError message={errors.question} />
                    </div>
                    <div>
                        <Label htmlFor="gap-answer">{t('agent.knowledge.dialog.answer')}</Label>
                        <Textarea id="gap-answer" className="igr:mt-1.5" rows={5} maxLength={5000} required value={text} placeholder={t('agent.knowledge.dialog.answerPlaceholder')} onChange={(e) => setText(e.target.value)} />
                        <FieldError message={errors.answer} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('agent.knowledge.dialog.cancel')}
                        </Button>
                        <Button type="submit" loading={answer.isPending || conflicts.checking} disabled={text.trim() === ''}>
                            {t('agent.knowledge.gaps.save')}
                        </Button>
                    </DialogFooter>
                </form>
                {conflicts.dialog}
            </DialogContent>
        </Dialog>
    );
}
