import { ArrowLeft, Eye, Mail, MessageCircle, MessageSquareText, Save, Send } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useBlocker, useNavigate, useParams, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EditConflictDialog, isEditConflict } from '@/components/ui/edit-conflict';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { MissingState } from '@/features/campaigns/MissingState';
import { errorMessage } from '@/features/contacts/errors';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { CATEGORIES, type TemplateCategory, type TemplateDetail, useTemplate, useUpdateTemplate, useWaSources } from './api';
import { liveChecks, missingWaSlots } from './content';
import { safeReturn } from './returnTo';
import { UnofficialWaNote } from './UnofficialWaNote';
import { notifyOwnSubmission, waChangeRejected, WaStatusCallout, WaStatusText } from './WaStatus';
import { useSubmitWhatsApp } from './wa/api';
import { WaComposer } from './wa/WaComposer';
import { WaMappingEditor } from './wa/WaMapping';
import { WaRejection } from './wa/WaRejection';
import { WaTestDialog } from './wa/WaTestDialog';
import { ChecksList } from './editor/ChecksList';
import { type Draft, draftDirty, initialWaMode, toDraft, toInput, type WaMode } from './editor/draft';
import { PreviewDialog, TestSendDialog } from './editor/EditorDialogs';
import type { EmailCanvasHandle } from './editor/EmailCanvas';
import { EmailEditor } from './editor/EmailFields';
import { SmsEditor } from './editor/SmsEditor';

const CHANNEL_ICON = { email: Mail, sms: MessageSquareText, whatsapp: MessageCircle } as const;

/** Editor de una plantilla: correo (arrastrar y soltar), SMS o WhatsApp (el mensaje con su burbuja y el envío a Meta). */
export function TemplateEditorPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { templateId = '' } = useParams();
    const template = useTemplate(workspace.id, templateId);
    const [reloads, setReloads] = useState(0);
    const back = <AutoBreadcrumbs />;

    if (template.isError) {
        return (
            <>
                {back}
                {isApiError(template.error, 'not_found') ? (
                    <MissingState
                        icon={Mail}
                        title={t('templates.editor.notFoundTitle')}
                        description={t('templates.editor.notFoundHelp')}
                        backTo={`/w/${workspace.id}/plantillas`}
                        backLabel={t('templates.editor.backToList')}
                        extra={
                            <Button asChild variant="outline">
                                <Link to={`/w/${workspace.id}/plantillas/nueva`}>{t('templates.new')}</Link>
                            </Button>
                        }
                    />
                ) : (
                    <ErrorState error={template.error} onRetry={() => void template.refetch()} />
                )}
            </>
        );
    }
    if (template.isPending) {
        return (
            <>
                {back}
                <div className="igr:mb-4 igr:flex igr:items-center igr:gap-3">
                    <Skeleton className="igr:size-8 igr:rounded-lg" />
                    <Skeleton className="igr:h-7 igr:w-72" />
                    <Skeleton className="igr:ml-auto igr:h-9 igr:w-80" />
                </div>
                <Skeleton className="igr:mb-3 igr:h-[106px] igr:rounded-xl" />
                <Skeleton className="igr:h-[560px] igr:rounded-xl" />
            </>
        );
    }
    return (
        <>
            {back}
            <Editor
                key={`${template.data.id}:${reloads}`}
                template={template.data}
                onReload={async () => {
                    await template.refetch();
                    setReloads((n) => n + 1);
                }}
            />
        </>
    );
}

function Editor({ template, onReload }: { template: TemplateDetail; onReload: () => Promise<void> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const [params] = useSearchParams();
    const back = safeReturn(params.get('volver'));
    const canEdit = useCan('manageMarketing') && template.status !== 'archived';
    const update = useUpdateTemplate(workspace.id, template.id);
    const submitWa = useSubmitWhatsApp(workspace.id);
    const [draft, setDraft] = useState<Draft>(() => toDraft(template));
    const [saved, setSaved] = useState<Draft>(() => toDraft(template));
    const [serverChecks, setServerChecks] = useState(template.checks);
    const [previewOpen, setPreviewOpen] = useState(false);
    // En el celular, «Vista previa» y «Enviar prueba» van como íconos para que la cabecera quepa en una fila (0.59.0).
    const compact = useMedia(PHONE_QUERY);
    const [testOpen, setTestOpen] = useState(false);
    const [leaveTo, setLeaveTo] = useState<string | null>(null);
    const [categoryWarning, setCategoryWarning] = useState<string | null>(null);
    const isWa = template.channel === 'whatsapp';
    const [waMode, setWaMode] = useState<WaMode>(() => initialWaMode(template));
    const canvas = useRef<EmailCanvasHandle>(null);
    // La huella de lo que se abrió o se guardó aquí por última vez (0.78.0): si otra pestaña guardó después, se pregunta.
    const revision = useRef(template.revision);
    const [conflict, setConflict] = useState<{ status?: 'draft' | 'ready' } | null>(null);
    const [reloading, setReloading] = useState(false);
    const dirty = draftDirty(draft, saved);
    const set = useCallback((patch: Partial<Draft>) => setDraft((d) => ({ ...d, ...patch })), []);
    const Icon = CHANNEL_ICON[template.channel];
    const numbers = template.wa_numbers ?? { official: false, text_only: false };
    const connected = workspace.connections?.channels.includes('whatsapp') ?? false;
    const changing = template.wa_change ?? null;
    const metaPending = template.wa_status === 'PENDING' || template.wa_status === 'IN_APPEAL' || (changing !== null && !waChangeRejected(template));

    const blocker = useBlocker(({ currentLocation, nextLocation }) => dirty && currentLocation.pathname !== nextLocation.pathname);
    useEffect(() => {
        const onBeforeUnload = (e: BeforeUnloadEvent) => {
            if (dirty) e.preventDefault();
        };
        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [dirty]);
    // Volver a donde vino (`?volver=`) cuando ya no hay cambios sin guardar: el bloqueo de salida no lo detiene.
    useEffect(() => {
        if (leaveTo !== null && !dirty) void navigate(leaveTo);
    }, [leaveTo, dirty, navigate]);

    const waSources = useWaSources(workspace.id, isWa && waMode === 'approved');
    const live = useMemo(() => {
        if (template.channel === 'whatsapp') {
            if (waMode === 'write') return [];
            const source = waSources.data?.find((s) => s.id === draft.wa_template_id);
            if (!source) return [{ level: 'error' as const, code: 'wa_template_missing', message: '' }];
            return missingWaSlots(source.slots, draft.variables).length > 0 ? [{ level: 'error' as const, code: 'wa_variables_missing', message: '' }] : [];
        }
        return liveChecks({
            channel: template.channel,
            category: draft.category,
            subject: draft.subject,
            preheader: draft.preheader,
            body: template.channel === 'sms' ? draft.body_text : (draft.body_html ?? draft.body_mjml),
            smsLimits: template.sms_limits,
            smsAllowMultipart: draft.sms_allow_multipart,
        });
    }, [
        template.channel,
        waMode,
        waSources.data,
        draft.wa_template_id,
        draft.variables,
        draft.category,
        draft.subject,
        draft.preheader,
        draft.body_text,
        draft.sms_allow_multipart,
        template.sms_limits,
        draft.body_html,
        draft.body_mjml,
    ]);

    const apply = (result: TemplateDetail) => {
        const next = toDraft(result);
        revision.current = result.revision;
        setDraft(next);
        setSaved(next);
        setServerChecks(result.checks);
    };

    const persist = async (status?: 'draft' | 'ready', overwrite = false): Promise<TemplateDetail> => {
        let current = draft;
        if (template.channel === 'email') {
            const out = canvas.current?.output();
            if (out) current = { ...draft, body_mjml: out.mjml, body_html: out.html, editor_state: out.state };
        }
        const base = !overwrite && revision.current ? { base_revision: revision.current } : {};
        const result = await update.mutateAsync({ ...toInput(current, template.channel, waMode, saved), ...(status ? { status } : {}), ...base });
        apply(result);
        return result;
    };

    const save = (status?: 'draft' | 'ready', leave = true, overwrite = false) => {
        persist(status, overwrite).then(
            () => {
                toast.success(status === 'ready' ? t('templates.editor.markedReady') : t('templates.editor.saved'));
                setConflict(null);
                if (leave && back) setLeaveTo(back);
            },
            (error: unknown) => (isEditConflict(error) ? setConflict(status ? { status } : {}) : toast.error(errorMessage(error, t))),
        );
    };

    /** «Enviar a Meta» (o, con solo WhatsApp no oficial, dejarla lista): guarda primero si hay cambios. */
    const sendToMeta = async (acknowledge = false) => {
        try {
            if (dirty) await persist();
            const res = await submitWa.mutateAsync({ id: template.id, acknowledge });
            apply(res);
            notifyOwnSubmission(t, res.whatsapp_submission);
            if (back && res.whatsapp_submission.status !== 'failed') setLeaveTo(back);
        } catch (error) {
            if (isEditConflict(error)) {
                setConflict({});
                return;
            }
            if (isApiError(error) && error.fieldErrors.category) {
                setCategoryWarning(error.fieldErrors.category);
                return;
            }
            toast.error(errorMessage(error, t));
        }
    };

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                if (canEdit && !update.isPending) save(undefined, false);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const fieldErrors = isApiError(update.error) ? update.error.fieldErrors : isApiError(submitWa.error) ? submitWa.error.fieldErrors : {};
    const status = update.data?.status ?? template.status;
    const busy = update.isPending || submitWa.isPending;

    const waTop = isWa ? (
        <div className="igr:space-y-3">
            {template.wa_status === 'REJECTED' ? (
                <WaRejection template={template} bodyText={draft.body_text} category={draft.category} canEdit={canEdit && waMode === 'write'} onFix={(text) => set({ body_text: text })} />
            ) : numbers.text_only ? (
                <Callout tone="info" title={t('templates.wa.editor.textOnlyTitle')}>
                    {t('templates.wa.editor.textOnlyHelp')}
                </Callout>
            ) : changing !== null && waChangeRejected(template) ? (
                <WaRejection
                    title={t('templates.wa.change.rejectedTitle')}
                    template={{ wa_rejected_text: changing.rejected_text, wa_rejected_advice: changing.rejected_advice, wa_rejected_reason: changing.rejected_reason }}
                    bodyText={draft.body_text}
                    category={draft.category}
                    canEdit={canEdit && waMode === 'write'}
                    onFix={(text) => set({ body_text: text })}
                />
            ) : changing !== null ? (
                <Callout tone="warning" title={t('templates.wa.change.pendingTitle')}>
                    {t('templates.wa.change.pendingHelp')}
                </Callout>
            ) : template.wa_status === 'APPROVED' && waMode === 'write' && dirty ? (
                <Callout tone="info" title={t('templates.wa.change.editTitle')}>
                    {t('templates.wa.change.editHelp')}
                </Callout>
            ) : template.wa_template_id !== null || waMode === 'write' ? (
                <WaStatusCallout template={template} hideAction />
            ) : null}
            {!numbers.text_only ? <UnofficialWaNote /> : null}
            {canEdit && waMode === 'write' && template.wa_template_id === null && !numbers.text_only ? (
                <p className="igr:text-support igr:text-muted-foreground">
                    {t('templates.wa.editor.haveApproved')}{' '}
                    <button type="button" className="igr:font-medium igr:text-primary igr:underline-offset-4 hover:igr:underline" onClick={() => setWaMode('approved')}>
                        {t('templates.wa.editor.useApproved')}
                    </button>
                </p>
            ) : null}
            {canEdit && waMode === 'approved' ? (
                <p className="igr:text-support igr:text-muted-foreground">
                    <button
                        type="button"
                        className="igr:font-medium igr:text-primary igr:underline-offset-4 hover:igr:underline"
                        onClick={() => {
                            setWaMode('write');
                            // La aprobada sigue enlazada (y saliendo) hasta que Meta apruebe el mensaje nuevo (0.78.0).
                            set(template.wa_status === 'APPROVED' ? { wa_template_id: saved.wa_template_id, variables: saved.variables } : { wa_template_id: null, variables: {} });
                        }}
                    >
                        {t('templates.wa.editor.writeNew')}
                    </button>
                </p>
            ) : null}
        </div>
    ) : null;

    return (
        <div className="igr:space-y-4">
            {/* Cabecera compacta (0.61.0): el nombre, el tipo, la categoría y el estado a la izquierda; las acciones a la derecha, en una línea. */}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2 igr:xl:flex-nowrap">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-full igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1.5 igr:md:basis-0 igr:md:flex-nowrap">
                    <span className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted" title={t(`templates.channels.${template.channel}`)}>
                        <Icon className="igr:size-4" aria-hidden="true" />
                    </span>
                    <Input
                        value={draft.name}
                        onChange={(e) => set({ name: e.target.value })}
                        disabled={!canEdit}
                        aria-label={t('templates.fields.name')}
                        className="igr:h-9 igr:min-w-[140px] igr:max-w-[380px] igr:flex-1 igr:border-transparent igr:bg-transparent igr:px-2 igr:text-base igr:font-semibold igr:shadow-none igr:hover:border-border igr:focus-visible:border-input igr:focus-visible:bg-card"
                        maxLength={160}
                    />
                    <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2 igr:text-[13px] igr:text-muted-foreground">
                        <span className="igr:hidden igr:sm:inline">{t(`templates.channels.${template.channel}`)}</span>
                        <span className="igr:hidden igr:sm:inline" aria-hidden="true">
                            ·
                        </span>
                        <Label htmlFor="tpl-category" className="igr:sr-only">
                            {t('templates.fields.category')}
                        </Label>
                        <Select
                            id="tpl-category"
                            value={draft.category}
                            onChange={(e) => set({ category: e.target.value as TemplateCategory })}
                            disabled={!canEdit}
                            className="igr:h-7 igr:w-auto igr:text-[13px]"
                        >
                            {CATEGORIES.map((c) => (
                                <option key={c} value={c}>
                                    {t(`templates.categories.${c}`)}
                                </option>
                            ))}
                        </Select>
                        {/* WhatsApp tiene un solo estado: el de Meta (o «lista para usar» sin número oficial). */}
                        {isWa ? (
                            // En pantallas medianas tapaba el nombre: el recuadro de abajo dice lo mismo.
                            <span className="igr:hidden igr:2xl:inline-flex">
                                <WaStatusText template={template} connected={connected} textOnly={numbers.text_only} />
                            </span>
                        ) : (
                            <Badge variant={status === 'ready' ? 'success' : status === 'archived' ? 'outline' : 'secondary'}>{t(`templates.statuses.${status}`)}</Badge>
                        )}
                        {template.library_key && (
                            <Badge variant="outline" className="igr:hidden igr:2xl:inline-flex">
                                {t('templates.fromLibrary')}
                            </Badge>
                        )}
                        {dirty && (
                            <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-warning">
                                <span className="igr:size-1.5 igr:rounded-full igr:bg-warning" aria-hidden="true" />
                                {t('templates.editor.unsaved')}
                            </span>
                        )}
                    </div>
                </div>
                <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2">
                    {back ? (
                        <Button asChild variant="ghost">
                            <Link to={back}>
                                <ArrowLeft className="igr:size-4" />
                                {t('templates.wa.editor.back')}
                            </Link>
                        </Button>
                    ) : null}
                    {!(isWa && waMode === 'write') ? (
                        <Button
                            type="button"
                            variant="outline"
                            size={compact ? 'icon' : 'md'}
                            onClick={() => setPreviewOpen(true)}
                            aria-label={compact ? t('templates.preview.open') : undefined}
                            title={compact ? t('templates.preview.open') : undefined}
                        >
                            <Eye className="igr:size-4" />
                            {compact ? null : t('templates.preview.open')}
                        </Button>
                    ) : null}
                    {(template.channel === 'email' || isWa) && canEdit ? (
                        <Button
                            type="button"
                            variant="outline"
                            size={compact ? 'icon' : 'md'}
                            onClick={() => setTestOpen(true)}
                            aria-label={compact ? (isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open')) : undefined}
                            title={compact ? (isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open')) : undefined}
                        >
                            <Send className="igr:size-4" />
                            {compact ? null : isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open')}
                        </Button>
                    ) : null}
                    {canEdit && (
                        <>
                            <Button
                                type="button"
                                // Una sola acción principal: «Guardar» si la plantilla ya está lista; si no, «Marcar como lista».
                                variant={!isWa && status === 'ready' ? 'default' : 'outline'}
                                onClick={() => save()}
                                loading={update.isPending && !submitWa.isPending}
                                disabled={(!dirty && status !== 'archived') || busy}
                                title={t('templates.editor.saveShortcut')}
                            >
                                <Save className="igr:size-4" />
                                {t('common.save')}
                            </Button>
                            {!isWa && status !== 'ready' && (
                                <Button type="button" onClick={() => save('ready')} loading={update.isPending}>
                                    {t('templates.editor.markReady')}
                                </Button>
                            )}
                            {isWa && waMode === 'write' && (numbers.official || numbers.text_only) ? (
                                <Button
                                    type="button"
                                    onClick={() => void sendToMeta()}
                                    loading={submitWa.isPending}
                                    disabled={busy || draft.body_text.trim() === '' || (numbers.official && !numbers.text_only && metaPending)}
                                    title={metaPending ? t('templates.wa.editor.pendingTitle') : undefined}
                                >
                                    <Send className="igr:size-4" />
                                    {numbers.text_only ? t('templates.wa.editor.saveReady') : t('templates.wa.editor.submit')}
                                </Button>
                            ) : null}
                        </>
                    )}
                </div>
            </div>
            <FieldError message={fieldErrors.status ?? fieldErrors.name} />

            {template.channel === 'email' && <EmailEditor draft={draft} set={set} canEdit={canEdit} canvas={canvas} errors={fieldErrors} />}
            {template.channel === 'sms' && (
                <SmsEditor
                    text={draft.body_text}
                    allowMultipart={draft.sms_allow_multipart}
                    limits={template.sms_limits}
                    canEdit={canEdit}
                    error={fieldErrors.body_text}
                    allowError={fieldErrors.sms_allow_multipart}
                    onChange={set}
                />
            )}
            {isWa && waMode === 'write' ? (
                <WaComposer value={{ body_text: draft.body_text, category: draft.category, wa_compose: draft.wa_compose }} onChange={set} disabled={!canEdit} errors={fieldErrors} top={waTop} calls={numbers.calls} />
            ) : null}
            {isWa && waMode === 'approved' ? (
                <>
                    {waTop}
                    <WaMappingEditor value={draft} onChange={set} canEdit={canEdit} />
                </>
            ) : null}

            {!(isWa && waMode === 'write' && dirty) ? (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('templates.checks.title')}</CardTitle>
                        <CardDescription>{dirty ? t('templates.checks.liveHelp') : t('templates.checks.help')}</CardDescription>
                    </CardHeader>
                    <CardContent>{dirty ? <ChecksList checks={live} live /> : <ChecksList checks={serverChecks} />}</CardContent>
                </Card>
            ) : null}

            {!(isWa && waMode === 'write') ? <PreviewDialog open={previewOpen} onOpenChange={setPreviewOpen} channel={template.channel} draft={draft} canvas={canvas} /> : null}
            {template.channel === 'email' ? <TestSendDialog open={testOpen} onOpenChange={setTestOpen} draft={draft} canvas={canvas} /> : null}
            {isWa ? <WaTestDialog templateId={template.id} open={testOpen} onOpenChange={setTestOpen} {...(dirty ? { beforeSend: () => persist() } : {})} /> : null}

            <ConfirmDialog
                open={categoryWarning !== null}
                onOpenChange={(open) => !open && setCategoryWarning(null)}
                title={t('templates.wa.editor.categoryTitle')}
                description={categoryWarning}
                confirmLabel={t('templates.wa.editor.sendAnyway')}
                loading={submitWa.isPending}
                onConfirm={() => {
                    setCategoryWarning(null);
                    void sendToMeta(true);
                }}
            >
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                        set({ category: 'marketing' });
                        setCategoryWarning(null);
                    }}
                >
                    {t('templates.wa.editor.makeMarketing')}
                </Button>
            </ConfirmDialog>

            <EditConflictDialog
                open={conflict !== null}
                loading={update.isPending || reloading}
                onClose={() => setConflict(null)}
                onOverwrite={() => save(conflict?.status, false, true)}
                onReload={() => {
                    setReloading(true);
                    void onReload();
                }}
            />

            <Dialog open={blocker.state === 'blocked'} onOpenChange={(open) => !open && blocker.reset?.()}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('templates.editor.leaveTitle')}</DialogTitle>
                        <DialogDescription>{t('templates.editor.leaveDescription')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => blocker.reset?.()}>
                            {t('templates.editor.stay')}
                        </Button>
                        <Button variant="destructive" onClick={() => blocker.proceed?.()}>
                            {t('templates.editor.leave')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
