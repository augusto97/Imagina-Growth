import { BookOpen, Eye, FileText, Globe, HelpCircle, MessageCircleQuestion, NotebookPen, Pencil, PiggyBank, Plus, RefreshCw, Sparkles, Trash2, Upload } from 'lucide-react';
import { type SyntheticEvent, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton, SkeletonCard } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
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

/** Orden en pantalla: lo largo a todo el ancho y lo corto en pares (el agente lo lee en el orden de PROFILE_KEYS). */
const FORM_ORDER: readonly ProfileKey[] = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'other', 'faq'];
const WIDE: readonly ProfileKey[] = ['about', 'offer', 'faq'];

const KIND_ICON: Record<SourceKind, { icon: typeof BookOpen; tone: IconTone }> = {
    faq: { icon: HelpCircle, tone: 'indigo' },
    text: { icon: NotebookPen, tone: 'violet' },
    file: { icon: FileText, tone: 'orange' },
    web: { icon: Globe, tone: 'sky' },
};

/**
 * «Lo que sabe» el agente (0.5.0, M11): la ficha del negocio (siempre en sus instrucciones, con el medidor de
 * palabras), la biblioteca que busca solo cuando hace falta y las preguntas que no supo responder.
 */
export function KnowledgeTab({ store }: { store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const knowledge = useKnowledge(workspace.id);

    if (knowledge.isError) return <ErrorState error={knowledge.error} onRetry={() => void knowledge.refetch()} />;
    if (!knowledge.data) {
        return (
            <div className="igr:space-y-4">
                <Skeleton className="igr:h-16 igr:rounded-xl" />
                <SkeletonCard />
            </div>
        );
    }
    const data = knowledge.data;
    return (
        <div className="igr:space-y-5 igr:pb-10">
            <Callout tone="brand" icon={PiggyBank} title={t('agent.knowledge.cheap.title')}>
                {t('agent.knowledge.cheap.body')}
            </Callout>
            <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
                <ProfileCard key={workspace.id} data={data} store={store} />
                <div className="igr:min-w-0 igr:space-y-5">
                    <LibraryCard data={data} />
                </div>
            </div>
        </div>
    );
}

function ProfileCard({ data, store }: { data: KnowledgeResponse; store: boolean }) {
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

    return (
        <Card>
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
            <form
                onSubmit={(e: SyntheticEvent) => {
                    e.preventDefault();
                    submit();
                }}
            >
                <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                    <IconTile icon={BookOpen} tone="indigo" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <CardTitle>{t('agent.knowledge.profile.title')}</CardTitle>
                        <CardDescription className="igr:mt-0.5">{t('agent.knowledge.profile.description')}</CardDescription>
                    </div>
                </CardHeader>
                <CardContent className="igr:space-y-4 igr:pt-3">
                    <div aria-live="polite">
                        <div className="igr:mb-1.5 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-support">
                            <span className={cn(meter.tone === 'over' && 'igr:font-medium igr:text-destructive')}>
                                {t('agent.knowledge.profile.meter', { words: formatNumber(words), max: formatNumber(max) })}
                            </span>
                            {meter.tone !== 'ok' ? (
                                <Badge variant={meter.tone === 'over' ? 'destructive' : 'warning'}>{t(`agent.knowledge.profile.meterTone.${meter.tone}`)}</Badge>
                            ) : null}
                        </div>
                        <Progress value={meter.pct / 100} tone={meter.tone === 'ok' ? 'brand' : 'warning'} label={t('agent.knowledge.profile.meterLabel')} />
                    </div>
                    <div>
                        <Label htmlFor="kb-scope">{t('agent.page.knows.scope')}</Label>
                        <Textarea
                            id="kb-scope"
                            className="igr:mt-1.5"
                            rows={2}
                            maxLength={500}
                            disabled={!data.can_manage}
                            placeholder={t(store ? 'agent.settings.scopePlaceholder' : 'agent.page.knows.scopePlaceholderServices')}
                            value={form.scope ?? ''}
                            onChange={(e) => draft.change((f) => ({ ...f, scope: e.target.value }))}
                        />
                    </div>
                    <div className="igr:grid igr:gap-3 igr:md:grid-cols-2">
                        {FORM_ORDER.map((key) => (
                            <div key={key} className={WIDE.includes(key) ? 'igr:md:col-span-2' : undefined}>
                                <Label htmlFor={`kb-${key}`}>{t(`agent.knowledge.profile.labels.${variant}.${key}`)}</Label>
                                <Textarea
                                    id={`kb-${key}`}
                                    className="igr:mt-1.5"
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
                </CardContent>
                {data.can_manage ? (
                    <CardFooter className="igr:justify-between igr:gap-3 igr:border-t igr:pt-4">
                        <p className="igr:text-xs igr:text-muted-foreground">{t('agent.knowledge.profile.hint')}</p>
                        <Button type="submit" loading={save.isPending} disabled={!dirty || meter.tone === 'over'}>
                            {t('agent.knowledge.profile.save')}
                        </Button>
                    </CardFooter>
                ) : null}
            </form>
        </Card>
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
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={FileText} tone="orange" />
                <div className="igr:min-w-0 igr:flex-1">
                    <CardTitle>{t('agent.knowledge.library.title')}</CardTitle>
                    <CardDescription className="igr:mt-0.5">{t('agent.knowledge.library.description')}</CardDescription>
                    <p className="igr:mt-1.5 igr:text-xs igr:text-muted-foreground">
                        {t('agent.knowledge.library.usage', {
                            sources: formatNumber(data.usage.sources),
                            max: formatNumber(data.usage.max_sources),
                            words: formatNumber(data.usage.words),
                        })}
                    </p>
                    {semantic ? (
                        <p
                            className={cn(
                                'igr:mt-1 igr:flex igr:items-center igr:gap-1.5 igr:text-xs',
                                semantic.tone === 'success' ? 'igr:text-success' : semantic.tone === 'warning' ? 'igr:text-warning' : 'igr:text-muted-foreground',
                            )}
                        >
                            <Sparkles className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            {t(semantic.key, { ready: formatNumber(semantic.ready), total: formatNumber(semantic.total) })}
                        </p>
                    ) : null}
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-4 igr:pt-3">
                {data.can_manage ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {(['faq', 'text', 'file', 'web'] as const).map((kind) => (
                            <Button key={kind} type="button" size="sm" variant="outline" disabled={full} onClick={() => setEditing({ kind })}>
                                <Plus aria-hidden />
                                {t(`agent.knowledge.kinds.${kind}`)}
                            </Button>
                        ))}
                        {data.site_url ? (
                            <Button type="button" size="sm" variant="outline" disabled={full} onClick={() => setImporting(true)}>
                                <Upload aria-hidden />
                                {t('agent.knowledge.library.importWeb')}
                            </Button>
                        ) : null}
                    </div>
                ) : null}
                {full ? <p className="igr:text-xs igr:text-warning">{t('agent.knowledge.library.full')}</p> : null}
                {data.sources.length === 0 ? (
                    <p className="igr:rounded-lg igr:border igr:border-dashed igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.knowledge.library.empty')}</p>
                ) : (
                    <ul className="igr:divide-y igr:rounded-lg igr:border" aria-label={t('agent.knowledge.library.title')}>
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
                )}
            </CardContent>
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
    const kind = KIND_ICON[s.kind];
    const detail = s.kind === 'web' ? s.url : s.kind === 'file' && s.file_name ? `${s.file_name} · ${formatBytes(s.bytes)}` : null;
    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:gap-3 igr:p-3">
            <IconTile icon={kind.icon} tone={kind.tone} size="sm" />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-support igr:font-medium" title={s.title}>
                    {s.title}
                </p>
                <p className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-1 igr:text-xs igr:text-muted-foreground">
                    <span>{t(`agent.knowledge.kinds.${s.kind}`)}</span>
                    <Badge variant={s.status === 'ready' ? 'success' : s.status === 'failed' ? 'destructive' : 'info'}>{t(`agent.knowledge.status.${s.status}`)}</Badge>
                    {s.status === 'ready' || s.chunks > 0 ? <span>{t('agent.knowledge.library.chunks', { count: s.chunks })}</span> : null}
                    {s.synced_at ? <span>· {t('agent.knowledge.library.synced', { date: formatDateTime(s.synced_at, workspace.locale, workspace.timezone) })}</span> : null}
                </p>
                {detail ? <p className="igr:mt-0.5 igr:truncate igr:text-xs igr:text-muted-foreground">{detail}</p> : null}
                {s.status === 'failed' && s.error_message ? <p className="igr:mt-1 igr:text-xs igr:text-destructive">{s.error_message}</p> : null}
            </div>
            <div className="igr:flex igr:shrink-0 igr:gap-1">
                <Button type="button" size="icon" variant="ghost" onClick={onView} aria-label={t('agent.knowledge.library.view', { title: s.title })} disabled={s.chunks === 0}>
                    <Eye aria-hidden />
                </Button>
                {canManage ? (
                    <>
                        <Button type="button" size="icon" variant="ghost" onClick={onEdit} aria-label={t('agent.knowledge.library.edit', { title: s.title })}>
                            <Pencil aria-hidden />
                        </Button>
                        {s.can_resync ? (
                            <Button type="button" size="icon" variant="ghost" onClick={onResync} disabled={s.status === 'processing'} aria-label={t('agent.knowledge.library.resync', { title: s.title })}>
                                <RefreshCw aria-hidden />
                            </Button>
                        ) : null}
                        <Button type="button" size="icon" variant="ghost" onClick={onDelete} aria-label={t('agent.knowledge.library.deleteLabel', { title: s.title })}>
                            <Trash2 aria-hidden />
                        </Button>
                    </>
                ) : null}
            </div>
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
                            <Textarea id="kb-body" className="igr:mt-1.5 igr:font-mono igr:text-[13px]" rows={12} maxLength={200000} required value={body} placeholder={t('agent.knowledge.dialog.bodyPlaceholder')} onChange={(e) => setBody(e.target.value)} />
                            <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.knowledge.dialog.bodyWords', { count: countWords(body) })}</p>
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
                            <Input
                                id="kb-file"
                                type="file"
                                className="igr:mt-1.5"
                                accept={limits.file_types.map((x) => `.${x}`).join(',')}
                                onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                            />
                            {source?.file_name ? <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.knowledge.dialog.currentFile', { name: source.file_name })}</p> : null}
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
                            <li key={c.position} className="igr:rounded-lg igr:border igr:bg-muted/30 igr:p-3">
                                {c.heading ? <p className="igr:text-xs igr:font-semibold igr:text-muted-foreground">{c.heading}</p> : null}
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
                {pages.isError ? <ErrorState error={pages.error} onRetry={() => void pages.refetch()} /> : null}
                {pages.data && pages.data.pages.length === 0 ? (
                    <Callout tone="warning">{pages.data.error_message ?? t('agent.knowledge.import.noSitemap')}</Callout>
                ) : null}
                {pages.data && pages.data.pages.length > 0 ? (
                    <>
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-xs igr:text-muted-foreground">
                            <span>{t('agent.knowledge.import.selected', { count: selected.length, max })}</span>
                            <Button type="button" size="sm" variant="ghost" onClick={() => setSelected(selected.length > 0 ? [] : available.slice(0, max).map((p) => p.url))}>
                                {selected.length > 0 ? t('agent.knowledge.import.none') : t('agent.knowledge.import.firstN', { count: Math.min(max, available.length) })}
                            </Button>
                        </div>
                        <ul className="igr:max-h-[50vh] igr:divide-y igr:overflow-y-auto igr:rounded-lg igr:border">
                            {pages.data.pages.map((p) => (
                                <li key={p.url}>
                                    <label className={cn('igr:flex igr:items-start igr:gap-2.5 igr:p-2.5', p.imported ? 'igr:opacity-60' : 'igr:cursor-pointer igr:hover:bg-accent/40')}>
                                        <Checkbox
                                            className="igr:mt-0.5"
                                            checked={p.imported || selected.includes(p.url)}
                                            disabled={p.imported || (!selected.includes(p.url) && selected.length >= max)}
                                            onChange={() => setSelected((prev) => togglePage(prev, p.url, max))}
                                        />
                                        <span className="igr:min-w-0">
                                            <span className="igr:block igr:text-support igr:font-medium">{p.title}</span>
                                            <span className="igr:block igr:truncate igr:text-xs igr:text-muted-foreground">{p.url}</span>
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
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={MessageCircleQuestion} tone="amber" />
                <div className="igr:min-w-0 igr:flex-1">
                    <CardTitle className="igr:flex igr:items-center igr:gap-2">
                        {t('agent.knowledge.gaps.title')}
                        {open > 0 ? <Badge variant="warning">{formatNumber(open)}</Badge> : null}
                    </CardTitle>
                    <CardDescription className="igr:mt-0.5">{t('agent.knowledge.gaps.description')}</CardDescription>
                </div>
            </CardHeader>
            <CardContent className="igr:pt-3">
                {open === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.knowledge.gaps.empty')}</p> : null}
                {open > 0 && gaps.isPending ? <Skeleton className="igr:h-20 igr:rounded-lg" /> : null}
                {gaps.data && gaps.data.data.length > 0 ? (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {gaps.data.data.map((g) => (
                            <li key={g.id} className="igr:flex igr:flex-wrap igr:items-start igr:gap-3 igr:p-3">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-support">«{g.question}»</p>
                                    <p className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">
                                        {t('agent.knowledge.gaps.times', { count: g.times })} · {t('agent.knowledge.gaps.last', { date: formatDateTime(g.last_asked_at, workspace.locale, workspace.timezone) })}
                                    </p>
                                </div>
                                {canManage ? (
                                    <div className="igr:flex igr:shrink-0 igr:gap-1.5">
                                        <Button type="button" size="sm" onClick={() => setAnswering(g)}>
                                            {t('agent.knowledge.gaps.answer')}
                                        </Button>
                                        <Button type="button" size="sm" variant="ghost" loading={dismiss.isPending && dismiss.variables === g.id} onClick={() => dismiss.mutate(g.id, { onError: (err) => toast.error(errorMessage(err, t)) })}>
                                            {t('agent.knowledge.gaps.dismiss')}
                                        </Button>
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                ) : null}
            </CardContent>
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
