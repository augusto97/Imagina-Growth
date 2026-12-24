import { Ban, ChevronDown, ExternalLink, Eye, EyeOff, FileText, Globe, HelpCircle, ImageIcon, LifeBuoy, type LucideIcon, NotebookPen, Pencil, Plus, RefreshCw, Send, Trash2, Upload } from 'lucide-react';
import { type SyntheticEvent, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FileField } from '@/components/ui/file-field';
import { InlineFold } from '@/components/ui/fold';
import { HelpTip } from '@/components/ui/help-tip';
import { Input, Textarea } from '@/components/ui/input';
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
import { useChooseHelp, useHelpItem } from '@/features/help-page/api';
import { HelpBadge, PolicyLine } from '@/features/help-page/HelpBadge';
import { findingsOf, HelpFields } from '@/features/help-page/HelpFields';
import { changeOf, choiceOf } from '@/features/help-page/logic';
import type { HelpFinding } from '@/features/help-page/types';
import { AllowVisits } from '@/features/sites/AllowVisits';
import { blockedByError } from '@/lib/staleQuery';
import {
    countWords,
    fileProblem,
    formatBytes,
    type KnowledgeGap,
    type KnowledgeProfile,
    type KnowledgeResponse,
    type KnowledgeSource,
    policyHelp,
    PROFILE_PARTS,
    type ProfileForm,
    profileForm,
    type ProfileKey,
    profileMeter,
    profilePayload,
    profileWords,
    semanticLine,
    type SourceKind,
} from './knowledge';
import { useAnswerGap, useDeleteSource, useDismissGap, useGaps, useKnowledge, useResyncSource, useSaveProfile, useSaveSource, useSourceDetail } from './knowledgeApi';
import { ConflictDialog } from './ConflictDialog';
import { useConflictGuard } from './Conflicts';
import { type DraftConflict, draftConflict, useDraftForm } from './draftForm';
import { ImportWebDialog } from './ImportWebDialog';
import { SaveBar } from './SaveBar';
import { canBeSent, isPhotoFile, type Sending, sendingOf, sentAs } from './sending';
import { SendingFields, SentBadge } from './SendingFields';

/** Orden en pantalla: lo largo a todo el ancho y lo corto en pares (el agente lo lee en el orden de PROFILE_KEYS). */
const FORM_ORDER: readonly ProfileKey[] = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'other', 'faq'];
const WIDE: readonly ProfileKey[] = ['about', 'offer', 'faq'];

const KIND_ICON: Record<SourceKind, LucideIcon> = { faq: HelpCircle, text: NotebookPen, file: FileText, web: Globe };

/** La caja crece con lo que se escribe: antes cortaba el final del horario o de la dirección. */
const GROWS = 'igr:max-h-96 igr:scroll-mb-32 igr:[field-sizing:content]';

/**
 * «Lo que sabe» el agente (0.5.0, M11): la ficha del negocio (siempre en sus instrucciones, con el medidor de
 * palabras), la biblioteca que busca solo cuando hace falta y las preguntas que no supo responder. Un PDF o una foto de la
 * biblioteca se puede marcar para que le llegue a un cliente (0.87.0, `SendingFields`), y una pregunta o un texto, para que salga en la
 * página de ayuda del negocio (0.91.0, `HelpFields`).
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
    const onPage = FORM_ORDER.some((key) => policyHelp(data, key) !== undefined);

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
                            // Los renglones de la rejilla por campo: si un nombre ocupa dos líneas, las cajas vecinas siguen parejas. El tercero, solo si hay algo en la página de ayuda.
                            <div key={key} className={cn('igr:md:grid igr:md:grid-rows-subgrid igr:md:gap-y-1.5', onPage ? 'igr:md:row-span-3' : 'igr:md:row-span-2', WIDE.includes(key) && 'igr:md:col-span-2')}>
                                <Label htmlFor={`kb-${key}`} className="igr:md:self-end">
                                    {t(`agent.knowledge.profile.labels.${variant}.${key}`)}
                                </Label>
                                <Textarea
                                    id={`kb-${key}`}
                                    className={cn('igr:mt-1.5 igr:scroll-mt-12 igr:md:mt-0', GROWS, (key === 'offer' || key === 'faq') && 'igr:min-h-28')}
                                    rows={key === 'offer' || key === 'faq' ? 4 : 2}
                                    disabled={!data.can_manage}
                                    aria-describedby={policyHelp(data, key) ? `kb-${key}-help` : undefined}
                                    placeholder={t(`agent.knowledge.profile.placeholders.${variant}.${key}`)}
                                    value={sections[key]}
                                    onChange={(e) => draft.change((f) => ({ ...f, profile: { ...f.profile, [key]: e.target.value } }))}
                                />
                                <PolicyLine id={`kb-${key}-help`} help={policyHelp(data, key)} changed={sections[key] !== server.profile[key]} />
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
    const save = useSaveSource(workspace.id);
    const showing = useChooseHelp(workspace.id);
    // `send`: se abrió para dejar que el agente lo mande (0.87.0); `help`: para mostrarla en la página de ayuda (0.91.0).
    const [editing, setEditing] = useState<{ kind: SourceKind; source?: KnowledgeSource; send?: boolean; help?: boolean } | null>(null);
    // `?fuente=kns_…` abre lo que leyó de una fuente: es el enlace de «En qué se basó» y de los avisos (0.87.0).
    const [params, setParams] = useSearchParams();
    const viewing = params.get('fuente');
    const setViewing = (id: string | null) =>
        setParams(
            (now) => {
                const next = new URLSearchParams(now);
                if (id) next.set('fuente', id);
                else next.delete('fuente');
                return next;
            },
            { replace: true, preventScrollReset: true },
        );
    const [deleting, setDeleting] = useState<KnowledgeSource | null>(null);
    const [importing, setImporting] = useState(false);
    const full = data.usage.sources >= data.usage.max_sources;
    const semantic = semanticLine(data.semantic);
    const sent = data.sources.filter((s) => s.sendable).length;
    const stopSending = (id: string) =>
        save.mutate(
            { id, input: { kind: 'file', sendable: false } },
            { onSuccess: () => toast.success(t('agent.knowledge.sending.stopped')), onError: (err) => toast.error(errorMessage(err, t)) },
        );
    const hideHelp = (id: string) =>
        showing.mutate([{ id, show: false }], {
            onSuccess: () => toast.undo(t('helpPage.library.hidden'), t('common.undo'), () => showing.mutate([{ id, show: true }])),
        });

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
                                            {t(kind === 'file' ? 'agent.knowledge.library.addFile' : `agent.knowledge.kinds.${kind}`)}
                                        </DropdownMenuItem>
                                    );
                                })}
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onSelect={() => setImporting(true)}>
                                    <Upload aria-hidden />
                                    {t('agent.knowledge.library.importWeb')}
                                </DropdownMenuItem>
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
                                seenFrom={data.seen_from ?? null}
                                canManage={data.can_manage}
                                onView={() => setViewing(s.id)}
                                onEdit={() => setEditing({ kind: s.kind, source: s })}
                                onSend={() => setEditing({ kind: s.kind, source: s, send: true })}
                                onStopSending={() => stopSending(s.id)}
                                onHelp={() => setEditing({ kind: s.kind, source: s, help: true })}
                                onHideHelp={() => hideHelp(s.id)}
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
                        {sent > 0 ? ` · ${t('agent.knowledge.sending.count', { count: sent })}` : null}
                    </p>
                </>
            )}
            {editing ? <SourceDialog kind={editing.kind} source={editing.source} send={editing.send} help={editing.help} limits={data.limits} onClose={() => setEditing(null)} /> : null}
            <SourceDetailDialog id={viewing} onClose={() => setViewing(null)} />
            {importing ? <ImportWebDialog siteUrl={data.site_url} max={data.limits.web_import_pages} onClose={() => setImporting(false)} /> : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => (open ? null : setDeleting(null))}
                tone="danger"
                title={t('agent.knowledge.library.deleteTitle', { title: deleting?.title ?? '' })}
                description={[
                    t(deleting?.sendable ? 'agent.knowledge.sending.deleteBody' : 'agent.knowledge.library.deleteBody'),
                    deleting?.help && deleting.help.state !== 'off' ? t('helpPage.library.deleteAlso') : null,
                ]
                    .filter(Boolean)
                    .join(' ')}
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

function SourceRow({
    source: s,
    seenFrom,
    canManage,
    onView,
    onEdit,
    onSend,
    onStopSending,
    onHelp,
    onHideHelp,
    onResync,
    onDelete,
}: {
    source: KnowledgeSource;
    seenFrom: string | null;
    canManage: boolean;
    onView: () => void;
    onEdit: () => void;
    onSend: () => void;
    onStopSending: () => void;
    onHelp: () => void;
    onHideHelp: () => void;
    onResync: () => void;
    onDelete: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const Icon = s.photo ? ImageIcon : KIND_ICON[s.kind];
    // Uno que se puede mandar dice con qué nombre le llega al cliente (0.87.0).
    const detail = s.kind === 'web' ? s.url : s.kind === 'file' && s.file_name ? `${(s.sendable && s.sent_as) || s.file_name} · ${formatBytes(s.bytes)}` : null;
    // Un archivo y una página se leen (y se vuelven a leer); una foto y lo que se escribió aquí no necesitan fecha.
    const read = s.synced_at && !s.photo && (s.kind === 'web' || s.kind === 'file') ? t(`agent.knowledge.library.synced_${s.kind}`, { when: formatRelative(s.synced_at, workspace.locale) }) : null;
    return (
        <li className={cn(CARD_ROW, 'igr:items-start')}>
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-support igr:font-medium" title={s.title}>
                    {s.title}
                </p>
                <p className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                    <span>{[t(`agent.knowledge.kinds.${s.photo ? 'photo' : s.kind}`), read].filter(Boolean).join(' · ')}</span>
                    {s.sendable ? <SentBadge /> : null}
                    <HelpBadge help={s.help} />
                    {s.status !== 'ready' ? <Badge variant={s.status === 'failed' ? 'destructive' : 'info'}>{t(`agent.knowledge.status.${s.status}`)}</Badge> : null}
                </p>
                {detail && detail !== s.title ? (
                    <p className="igr:mt-0.5 igr:truncate igr:text-caption igr:text-muted-foreground" title={detail}>
                        {detail}
                    </p>
                ) : null}
                {s.sendable && s.send_when ? <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:break-words igr:text-muted-foreground">{t('agent.knowledge.sending.rowWhen', { when: s.send_when })}</p> : null}
                {s.status === 'failed' && s.error_message ? <p className="igr:mt-1 igr:text-caption igr:text-destructive">{s.error_message}</p> : null}
                {s.hidden_order ? (
                    <p className="igr:mt-1 igr:text-caption igr:text-warning">
                        {t('agent.knowledge.library.hiddenOrder')}{' '}
                        {canManage ? (
                            <Link to="?seccion=revisar&parte=orden" className="igr:font-medium igr:underline igr:underline-offset-2">
                                {t('agent.knowledge.library.hiddenOrderReview')}
                            </Link>
                        ) : null}
                    </p>
                ) : null}
                {s.status === 'failed' && s.error === 'blocked' && canManage ? (
                    <InlineFold label={t('allowVisits.title')} className="igr:mt-1">
                        <AllowVisits ip={seenFrom} className="igr:mt-2 igr:pb-1" />
                    </InlineFold>
                ) : null}
            </div>
            <MoreMenu size="sm" label={t('agent.knowledge.library.options', { title: s.title })}>
                <DropdownMenuItem onSelect={onView} disabled={s.chunks === 0}>
                    <Eye aria-hidden />
                    {t('agent.knowledge.library.view')}
                </DropdownMenuItem>
                {s.sendable && s.sent_url ? (
                    <DropdownMenuItem asChild>
                        <a href={s.sent_url} target="_blank" rel="noopener noreferrer">
                            <ExternalLink aria-hidden />
                            {t('agent.knowledge.sending.preview')}
                        </a>
                    </DropdownMenuItem>
                ) : null}
                {s.help?.url ? (
                    <DropdownMenuItem asChild>
                        <a href={s.help.url} target="_blank" rel="noopener noreferrer">
                            <ExternalLink aria-hidden />
                            {t('helpPage.library.see')}
                        </a>
                    </DropdownMenuItem>
                ) : null}
                {canManage ? (
                    <>
                        <DropdownMenuItem onSelect={onEdit}>
                            <Pencil aria-hidden />
                            {t('agent.knowledge.library.edit')}
                        </DropdownMenuItem>
                        {s.sendable ? (
                            <DropdownMenuItem onSelect={onStopSending}>
                                <Ban aria-hidden />
                                {t('agent.knowledge.sending.turnOff')}
                            </DropdownMenuItem>
                        ) : s.can_send ? (
                            <DropdownMenuItem onSelect={onSend}>
                                <Send aria-hidden />
                                {t('agent.knowledge.sending.turnOn')}
                            </DropdownMenuItem>
                        ) : null}
                        {s.help?.state === 'off' ? (
                            <DropdownMenuItem onSelect={onHelp}>
                                <LifeBuoy aria-hidden />
                                {t('helpPage.library.show')}
                            </DropdownMenuItem>
                        ) : s.help ? (
                            <DropdownMenuItem onSelect={onHideHelp}>
                                <EyeOff aria-hidden />
                                {t('helpPage.library.hide')}
                            </DropdownMenuItem>
                        ) : null}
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

/** Agregar o editar una fuente. La página de ayuda abre esta misma ventana: una respuesta se corrige en un solo lugar (0.91.0). */
export function SourceDialog({
    kind,
    source,
    send: forSending = false,
    help: forHelp = false,
    limits,
    onClose,
}: {
    kind: SourceKind;
    source?: KnowledgeSource;
    send?: boolean;
    help?: boolean;
    limits: KnowledgeResponse['limits'];
    onClose: () => void;
}) {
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
    // Archivos que manda el agente (0.87.0): un PDF o una foto. De una foto, `body` es «Qué trae».
    const [sending, setSending] = useState<Sending>(() => ({ ...sendingOf(source), ...(forSending ? { on: true } : {}) }));
    const photo = kind === 'file' && (file ? isPhotoFile(file.name) : source?.photo === true);
    const canSend = file ? canBeSent(file.name) : source ? source.can_send === true : true;
    const detail = useSourceDetail(workspace.id, source && kind === 'text' ? source.id : null);
    // La página de ayuda (0.91.0): si se muestra, en qué tema, y lo que parece interno y hay que leer antes.
    const publishable = kind === 'faq' || kind === 'text';
    const [help, setHelp] = useState(() => choiceOf(source?.help, forHelp));
    const [found, setFound] = useState<HelpFinding[] | null>(null);
    const held = useHelpItem(workspace.id, source?.help?.state === 'held' ? source.id : null);
    const findings = found ?? held.data?.findings ?? [];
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
        if (publishable) {
            conflicts.guard({ text: body, question: kind === 'faq' ? question : title, ref: source?.id ?? null }, (replaces) => send(replaces));
            return;
        }
        send([]);
    };
    const send = (replaces: string[]) => {
        const shown = changeOf(help, source?.help, findings);
        const base =
            kind === 'faq'
                ? { kind, question, body, help: shown }
                : kind === 'text'
                  ? { kind, title, body, help: shown }
                  : kind === 'web'
                    ? { kind, title, url }
                    : { kind, title, file, ...(photo ? { body } : {}), sendable: sending.on && canSend, send_when: sending.when, send_name: sending.name };
        const input = replaces.length > 0 ? { ...base, replaces } : base;
        save.mutate(
            { id: source?.id, input },
            {
                onSuccess: (r) => {
                    toast.success(t(rereads ? 'agent.knowledge.dialog.saved' : sending.on && canSend ? 'agent.knowledge.sending.ready' : source.sendable ? 'agent.knowledge.sending.stopped' : 'settings.saved'));
                    // Reemplazó a una que se mostraba en la página de ayuda: queda en su lugar.
                    const place = r.source.help?.state ?? 'off';
                    if (!help.show && place !== 'off') toast.info(t(place === 'held' ? 'helpPage.library.tookPlaceHeld' : 'helpPage.library.tookPlace'));
                    onClose();
                },
                onError: (err) => {
                    if (isApiError(err, 'validation')) setErrors(err.fieldErrors);
                    const internal = findingsOf(err);
                    if (internal.length > 0) {
                        setFound(internal);
                        setHelp((now) => ({ ...now, read: false }));
                    }
                    toast.error(errorMessage(err, t));
                },
            },
        );
    };
    const needsFile = kind === 'file' && !source && file === null;
    // Marcarlo o cambiar cuándo se manda no lo vuelve a leer.
    const rereads = kind !== 'file' || !source || file !== null || (title.trim() !== '' && title.trim() !== source.title) || (photo && body.trim() !== (source.body ?? ''));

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
                    {photo ? (
                        <div>
                            <Label htmlFor="kb-photo-about">{t('agent.knowledge.sending.about')}</Label>
                            <Textarea id="kb-photo-about" className={cn('igr:mt-1.5', GROWS)} rows={3} maxLength={2000} required value={body} placeholder={t('agent.knowledge.sending.aboutPlaceholder')} onChange={(e) => setBody(e.target.value)} />
                            <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('agent.knowledge.sending.aboutHelp')}</p>
                            <FieldError message={errors.body} />
                        </div>
                    ) : null}
                    {kind === 'file' ? (
                        <SendingFields
                            value={sending}
                            onChange={setSending}
                            allowed={canSend}
                            sentAs={sentAs({ name: sending.name, title, about: body, fileName: file?.name ?? source?.file_name ?? '', saved: file ? null : source?.sent_as })}
                            errors={errors}
                        />
                    ) : null}
                    {publishable ? <HelpFields value={help} onChange={setHelp} help={source?.help} findings={findings} refused={found !== null} /> : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('agent.knowledge.dialog.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending || conflicts.checking} disabled={needsFile}>
                            {t(!source ? 'agent.knowledge.dialog.add.button' : rereads ? 'agent.knowledge.dialog.saveChanges' : 'common.save')}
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
