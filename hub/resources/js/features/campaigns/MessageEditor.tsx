import { useQueryClient } from '@tanstack/react-query';
import { Eye, Save, Send } from 'lucide-react';
import { type ReactNode, type Ref, useCallback, useEffect, useImperativeHandle, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EditConflictDialog, isEditConflict } from '@/components/ui/edit-conflict';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { type TemplateDetail, useTemplate, useUpdateTemplate, useWaSources } from '@/features/templates/api';
import { liveChecks, missingWaSlots } from '@/features/templates/content';
import { ChecksList } from '@/features/templates/editor/ChecksList';
import { type Draft, draftDirty, initialWaMode, toDraft, toInput, type WaMode } from '@/features/templates/editor/draft';
import { PreviewDialog, TestSendDialog } from '@/features/templates/editor/EditorDialogs';
import type { EmailCanvasHandle } from '@/features/templates/editor/EmailCanvas';
import { EmailEditor } from '@/features/templates/editor/EmailFields';
import { SmsEditor } from '@/features/templates/editor/SmsEditor';
import { UnofficialWaNote } from '@/features/templates/UnofficialWaNote';
import { useSubmitWhatsApp } from '@/features/templates/wa/api';
import { WaComposer } from '@/features/templates/wa/WaComposer';
import { WaMappingEditor } from '@/features/templates/wa/WaMapping';
import { WaRejection } from '@/features/templates/wa/WaRejection';
import { WaTestDialog } from '@/features/templates/wa/WaTestDialog';
import { notifyOwnSubmission, WaStatusCallout } from '@/features/templates/WaStatus';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { campaignKeys } from './api';
import { mentionsCouponCode } from './message';

/*
 * El editor del mensaje de una versión dentro del asistente (0.62.0, paso «Tu mensaje»): el mismo de Plantillas sin
 * nombre, categoría ni estado (el mensaje es de la campaña y siempre de marketing). Correo: asunto, preencabezado y
 * lienzo; SMS: el texto con su conteo; WhatsApp: la burbuja, el estado de Meta y «Enviar a Meta». El paso guarda con
 * `persist()` antes de seguir, de cambiar de versión o de «Guardar como plantilla».
 */

export interface MessageEditorHandle {
    /** Guarda si hay cambios y devuelve el mensaje guardado (null si todavía no carga). */
    persist: () => Promise<TemplateDetail | null>;
}

interface Props {
    templateId: string;
    canManage: boolean;
    /** ¿Hay cambios sin guardar? (para el aviso al salir). Debe ser estable (`useCallback` o un `setState`). */
    onDirtyChange: (dirty: boolean) => void;
    /** Si lo que hay en el editor muestra el código del cupón. Estable, como `onDirtyChange`. */
    onShowsCoupon?: (shows: boolean) => void;
    /** El número de WhatsApp elegido en la campaña (0.77.0): «Enviar a Meta» va a la cuenta de ese número. */
    accountId?: string | null;
    /** A la izquierda de la barra del editor: las versiones de la prueba A/B. */
    toolbarStart?: ReactNode;
    ref?: Ref<MessageEditorHandle>;
}

export function MessageEditor({ templateId, ref, ...props }: Props) {
    const { workspace } = useWorkspace();
    const template = useTemplate(workspace.id, templateId);
    const [reloads, setReloads] = useState(0);
    if (template.isError) return <ErrorState error={template.error} onRetry={() => void template.refetch()} />;
    if (!template.data) {
        return (
            <div className="igr:space-y-3" aria-busy="true">
                <Skeleton className="igr:h-9 igr:w-full igr:max-w-md" />
                <Skeleton className="igr:h-[106px] igr:rounded-xl" />
                <Skeleton className="igr:h-[420px] igr:rounded-xl" />
            </div>
        );
    }
    const reload = async () => {
        await template.refetch();
        setReloads((n) => n + 1);
    };
    return <Loaded key={`${template.data.id}:${reloads}`} template={template.data} onReload={reload} ref={ref} {...props} />;
}

function Loaded({ template, canManage, onDirtyChange, onShowsCoupon, accountId = null, toolbarStart, onReload, ref }: Omit<Props, 'templateId'> & { template: TemplateDetail; onReload: () => Promise<void> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const update = useUpdateTemplate(workspace.id, template.id);
    const submitWa = useSubmitWhatsApp(workspace.id);
    const [draft, setDraft] = useState<Draft>(() => toDraft(template));
    const [saved, setSaved] = useState<Draft>(() => toDraft(template));
    const [serverChecks, setServerChecks] = useState(template.checks);
    const [previewOpen, setPreviewOpen] = useState(false);
    const [testOpen, setTestOpen] = useState(false);
    const [categoryWarning, setCategoryWarning] = useState<string | null>(null);
    const [waMode, setWaMode] = useState<WaMode>(() => initialWaMode(template));
    // En el celular, «Vista previa» y «Enviar prueba» van como íconos para que la barra quepa.
    const compact = useMedia(PHONE_QUERY);
    const canvas = useRef<EmailCanvasHandle>(null);
    // La huella de lo que se abrió o se guardó aquí por última vez (0.78.0): si otra pestaña guardó después, se pregunta.
    const revision = useRef(template.revision);
    const [conflict, setConflict] = useState(false);
    const [reloading, setReloading] = useState(false);
    const channel = template.channel;
    const isWa = channel === 'whatsapp';
    const writing = isWa && waMode === 'write';
    const dirty = draftDirty(draft, saved);
    const set = useCallback((patch: Partial<Draft>) => setDraft((d) => ({ ...d, ...patch })), []);
    const numbers = template.wa_numbers ?? { official: false, text_only: false };
    const metaPending = template.wa_status === 'PENDING' || template.wa_status === 'IN_APPEAL';
    const busy = update.isPending || submitWa.isPending;
    const canEdit = canManage;
    const showsCoupon = mentionsCouponCode([draft.subject, draft.preheader, draft.body_html ?? draft.body_mjml, draft.body_text, draft.wa_compose.footer].join(' '));

    useEffect(() => onDirtyChange(dirty), [dirty, onDirtyChange]);
    useEffect(() => () => onDirtyChange(false), [onDirtyChange]);
    useEffect(() => onShowsCoupon?.(showsCoupon), [showsCoupon, onShowsCoupon]);

    const waSources = useWaSources(workspace.id, isWa && waMode === 'approved');
    const live = useMemo(() => {
        if (channel === 'whatsapp') {
            if (waMode === 'write') return [];
            const source = waSources.data?.find((s) => s.id === draft.wa_template_id);
            if (!source) return [{ level: 'error' as const, code: 'wa_template_missing', message: '' }];
            return missingWaSlots(source.slots, draft.variables).length > 0 ? [{ level: 'error' as const, code: 'wa_variables_missing', message: '' }] : [];
        }
        return liveChecks({
            channel,
            category: draft.category,
            subject: draft.subject,
            preheader: draft.preheader,
            body: channel === 'sms' ? draft.body_text : (draft.body_html ?? draft.body_mjml),
            smsLimits: template.sms_limits,
            smsAllowMultipart: draft.sms_allow_multipart,
        });
    }, [
        channel,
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

    /** Guarda lo que hay en el editor (con el lienzo del correo al día); sin cambios, no llama al hub. */
    const persist = async (overwrite = false): Promise<TemplateDetail> => {
        let current = draft;
        if (channel === 'email') {
            const out = canvas.current?.output();
            if (out) current = { ...draft, body_mjml: out.mjml, body_html: out.html, editor_state: out.state };
        }
        if (!draftDirty(current, saved)) return template;
        const base = !overwrite && revision.current ? { base_revision: revision.current } : {};
        let result: TemplateDetail;
        try {
            result = await update.mutateAsync({ ...toInput(current, channel, waMode, saved), ...base });
        } catch (error) {
            if (isEditConflict(error)) setConflict(true);
            throw error;
        }
        setConflict(false);
        apply(result);
        // El nombre, la fecha y la pista del cupón de los mensajes de la campaña.
        void qc.invalidateQueries({ queryKey: campaignKeys.all(workspace.id) });
        return result;
    };

    useImperativeHandle(ref, () => ({ persist: () => persist() }));

    const save = (overwrite = false) => {
        persist(overwrite).then(
            () => toast.success(t('campaigns.message.saved')),
            (error: unknown) => {
                if (!isEditConflict(error)) toast.error(errorMessage(error, t));
            },
        );
    };

    /** «Enviar a Meta» (o, con solo WhatsApp no oficial, dejarlo listo): guarda primero si hay cambios. */
    const sendToMeta = async (acknowledge = false) => {
        try {
            if (dirty) await persist();
            const res = await submitWa.mutateAsync({ id: template.id, acknowledge, account: accountId });
            apply(res);
            notifyOwnSubmission(t, res.whatsapp_submission);
            void qc.invalidateQueries({ queryKey: campaignKeys.all(workspace.id) });
        } catch (error) {
            if (isEditConflict(error)) return;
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
                if (canEdit && !busy) save();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const fieldErrors = isApiError(update.error) ? update.error.fieldErrors : isApiError(submitWa.error) ? submitWa.error.fieldErrors : {};

    const waTop = isWa ? (
        <div className="igr:space-y-3">
            {template.wa_status === 'REJECTED' ? (
                <WaRejection template={template} bodyText={draft.body_text} category={draft.category} canEdit={canEdit && writing} onFix={(text) => set({ body_text: text })} />
            ) : numbers.text_only ? (
                <Callout tone="info" title={t('templates.wa.editor.textOnlyTitle')}>
                    {t('templates.wa.editor.textOnlyHelp')}
                </Callout>
            ) : template.wa_template_id !== null ? (
                <WaStatusCallout template={template} hideAction />
            ) : (
                <Callout tone="info">{t('campaigns.waCompose.intro')}</Callout>
            )}
            {metaPending && !numbers.text_only ? <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.waCompose.pendingHint')}</p> : null}
            {!numbers.text_only ? <UnofficialWaNote /> : null}
            {canEdit && waMode === 'approved' ? (
                <p className="igr:text-support igr:text-muted-foreground">
                    <button
                        type="button"
                        className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline"
                        onClick={() => {
                            setWaMode('write');
                            set({ wa_template_id: null, variables: {} });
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
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-wrap igr:items-center igr:gap-2">
                    {toolbarStart}
                    {dirty ? (
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-[13px] igr:text-warning">
                            <span className="igr:size-1.5 igr:rounded-full igr:bg-warning" aria-hidden="true" />
                            {t('templates.editor.unsaved')}
                        </span>
                    ) : null}
                </div>
                <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2">
                    {!writing ? (
                        <Button
                            type="button"
                            variant="outline"
                            size={compact ? 'icon' : 'md'}
                            onClick={() => setPreviewOpen(true)}
                            aria-label={compact ? t('templates.preview.open') : undefined}
                            title={compact ? t('templates.preview.open') : undefined}
                        >
                            <Eye />
                            {compact ? null : t('templates.preview.open')}
                        </Button>
                    ) : null}
                    {(channel === 'email' || isWa) && canEdit ? (
                        <Button
                            type="button"
                            variant="outline"
                            size={compact ? 'icon' : 'md'}
                            onClick={() => setTestOpen(true)}
                            aria-label={compact ? (isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open')) : undefined}
                            title={compact ? (isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open')) : undefined}
                        >
                            <Send />
                            {compact ? null : isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open')}
                        </Button>
                    ) : null}
                    {canEdit ? (
                        <Button type="button" variant="outline" onClick={() => save()} loading={update.isPending && !submitWa.isPending} disabled={!dirty || busy} title={t('templates.editor.saveShortcut')}>
                            <Save />
                            {t('campaigns.message.save')}
                        </Button>
                    ) : null}
                    {canEdit && writing && (numbers.official || numbers.text_only) && (template.wa_status !== 'APPROVED' || dirty) ? (
                        <Button
                            type="button"
                            onClick={() => void sendToMeta()}
                            loading={submitWa.isPending}
                            disabled={busy || draft.body_text.trim() === '' || (numbers.official && !numbers.text_only && metaPending)}
                            title={metaPending ? t('templates.wa.editor.pendingTitle') : undefined}
                        >
                            <Send />
                            {numbers.text_only ? t('templates.wa.editor.saveReady') : template.wa_template_id ? t('campaigns.waCompose.resend') : t('campaigns.waCompose.send')}
                        </Button>
                    ) : null}
                </div>
            </div>
            <FieldError message={fieldErrors.status ?? fieldErrors.name ?? fieldErrors.template} />

            {channel === 'email' ? <EmailEditor draft={draft} set={set} canEdit={canEdit} canvas={canvas} errors={fieldErrors} /> : null}
            {channel === 'sms' ? (
                <SmsEditor
                    text={draft.body_text}
                    allowMultipart={draft.sms_allow_multipart}
                    limits={template.sms_limits}
                    canEdit={canEdit}
                    error={fieldErrors.body_text}
                    allowError={fieldErrors.sms_allow_multipart}
                    onChange={set}
                />
            ) : null}
            {writing ? (
                <WaComposer
                    value={{ body_text: draft.body_text, category: 'marketing', wa_compose: draft.wa_compose }}
                    onChange={(patch) => set({ ...patch, category: 'marketing' })}
                    disabled={!canEdit}
                    errors={fieldErrors}
                    top={waTop}
                    calls={numbers.calls}
                />
            ) : null}
            {isWa && waMode === 'approved' ? (
                <>
                    {waTop}
                    <WaMappingEditor value={draft} onChange={set} canEdit={canEdit} />
                </>
            ) : null}

            {!(writing && dirty) ? (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('templates.checks.title')}</CardTitle>
                        <CardDescription>{dirty ? t('templates.checks.liveHelp') : t('templates.checks.help')}</CardDescription>
                    </CardHeader>
                    <CardContent>{dirty ? <ChecksList checks={live} live /> : <ChecksList checks={serverChecks} />}</CardContent>
                </Card>
            ) : null}

            {!writing ? <PreviewDialog open={previewOpen} onOpenChange={setPreviewOpen} channel={channel} draft={draft} canvas={canvas} /> : null}
            {channel === 'email' ? <TestSendDialog open={testOpen} onOpenChange={setTestOpen} draft={draft} canvas={canvas} /> : null}
            {isWa ? <WaTestDialog templateId={template.id} open={testOpen} onOpenChange={setTestOpen} {...(dirty ? { beforeSend: () => persist() } : {})} /> : null}

            <EditConflictDialog
                open={conflict}
                loading={update.isPending || reloading}
                onClose={() => setConflict(false)}
                onOverwrite={() => save(true)}
                onReload={() => {
                    setReloading(true);
                    void onReload();
                }}
            />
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
            />
        </div>
    );
}
