import { Eye, Save, Send } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EditConflictDialog, isEditConflict } from '@/components/ui/edit-conflict';
import { TOUCH_LINE } from '@/components/ui/touch';
import { CarryNotice } from '@/features/agency-rollout/Carry';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { type TemplateDetail, useSaveTemplate } from '../api';
import { safeReturn, withReturn } from '../returnTo';
import { UnofficialWaNote } from '../UnofficialWaNote';
import { notifyOwnSubmission, StateText, waChangeRejected, WaStatusCallout } from '../WaStatus';
import { useSubmitWhatsApp } from '../wa/api';
import { WaComposer } from '../wa/WaComposer';
import { WaMappingEditor } from '../wa/WaMapping';
import { WaRejection } from '../wa/WaRejection';
import { WaTestDialog } from '../wa/WaTestDialog';
import { PendingChecks } from './ChecksList';
import { type Draft, draftDirty, initialWaMode, toDraft, toInput, type WaMode } from './draft';
import { PreviewDialog, TestSendDialog } from './EditorDialogs';
import { type EditorAction, EditorBack, EditorHeader } from './EditorHeader';
import type { EmailCanvasHandle } from './EmailCanvas';
import { EmailEditor } from './EmailFields';
import { SmsEditor } from './SmsEditor';
import { useLiveChecks } from './useLiveChecks';

const FIELDS = ['status', 'name', 'subject', 'preheader', 'body_html', 'body_text', 'sms_allow_multipart'];

function shownInFields(errors: Record<string, string>): boolean {
    const keys = Object.keys(errors);
    return keys.length > 0 && keys.every((k) => FIELDS.includes(k) || k.startsWith('wa_compose'));
}

/**
 * El editor de una plantilla (correo, SMS o WhatsApp). Una en blanco llega sin `id` y nace con el primer guardado (0.84.0): antes
 * se creaba al abrirla y quedaban «WhatsApp nuevo» vacías en la lista. `onReload`: volver a abrir lo que hay guardado.
 */
export function TemplateEditor({ template, onReload }: { template: TemplateDetail; onReload?: () => Promise<void> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const [params] = useSearchParams();
    const back = safeReturn(params.get('volver'));
    const isNew = template.id === '';
    const canEdit = useCan('manageMarketing') && template.status !== 'archived';
    const saveTemplate = useSaveTemplate(workspace.id);
    const submitWa = useSubmitWhatsApp(workspace.id);
    const [draft, setDraft] = useState<Draft>(() => toDraft(template));
    const [saved, setSaved] = useState<Draft>(() => toDraft(template));
    const [checks, setChecks] = useState(template.checks);
    const [status, setStatus] = useState(template.status);
    /** Lo que falta escribir, dicho en su campo antes de guardar. */
    const [missing, setMissing] = useState<{ name?: string; body_text?: string }>({});
    const [previewOpen, setPreviewOpen] = useState(false);
    const [testOpen, setTestOpen] = useState(false);
    const [leaveTo, setLeaveTo] = useState<string | null>(null);
    const [categoryWarning, setCategoryWarning] = useState<string | null>(null);
    const isWa = template.channel === 'whatsapp';
    const [waMode, setWaMode] = useState<WaMode>(() => initialWaMode(template));
    const writing = isWa && waMode === 'write';
    const canvas = useRef<EmailCanvasHandle>(null);
    const id = useRef(template.id);
    // La huella de lo que se abrió o se guardó aquí por última vez (0.78.0): si otra pestaña guardó después, se pregunta.
    const revision = useRef(template.revision);
    const [conflict, setConflict] = useState<{ status?: 'draft' | 'ready' } | null>(null);
    const [reloading, setReloading] = useState(false);
    const dirty = draftDirty(draft, saved);
    const set = useCallback((patch: Partial<Draft>) => {
        setDraft((d) => ({ ...d, ...patch }));
        setMissing((m) => (('name' in patch && m.name) || ('body_text' in patch && m.body_text) ? {} : m));
    }, []);
    const numbers = template.wa_numbers ?? { official: false, text_only: false };
    const change = template.wa_change ?? null;
    const metaPending = template.wa_status === 'PENDING' || template.wa_status === 'IN_APPEAL' || (change !== null && !waChangeRejected(template));

    // Se va cuando ya no hay cambios sin guardar: la pregunta de salida no lo detiene.
    useEffect(() => {
        if (leaveTo !== null && !dirty) void navigate(leaveTo, { replace: isNew });
    }, [leaveTo, dirty, navigate, isNew]);

    /** Una recién creada sigue en su dirección, con el mismo «volver». */
    const goToOwnPage = () => {
        if (isNew && id.current !== '') setLeaveTo(withReturn(`/w/${workspace.id}/plantillas/${id.current}`, back));
    };

    const live = useLiveChecks(template, draft, waMode);

    const apply = (result: TemplateDetail) => {
        const next = toDraft(result);
        id.current = result.id;
        revision.current = result.revision;
        setDraft(next);
        setSaved(next);
        setChecks(result.checks);
        setStatus(result.status);
    };

    /** Guarda lo que hay; `null` si falta el nombre (queda dicho en su campo). */
    const persist = async (next?: 'draft' | 'ready', overwrite = false): Promise<TemplateDetail | null> => {
        if (draft.name.trim() === '') {
            setMissing({ name: t('templates.editor.nameMissing') });
            return null;
        }
        let current = draft;
        if (template.channel === 'email') {
            const out = canvas.current?.output();
            if (out) current = { ...draft, body_mjml: out.mjml, body_html: out.html, editor_state: out.state };
        }
        const base = !overwrite && revision.current ? { base_revision: revision.current } : {};
        const result = await saveTemplate.mutateAsync({ id: id.current, channel: template.channel, data: { ...toInput(current, template.channel, waMode, saved), ...(next ? { status: next } : {}), ...base } });
        apply(result);
        return result;
    };

    const saveFailed = (error: unknown, next?: 'draft' | 'ready') => {
        if (isEditConflict(error)) setConflict(next ? { status: next } : {});
        // Lo que falla en un campo que está a la vista se dice en ese campo.
        else if (!isApiError(error) || !shownInFields(error.fieldErrors)) toast.error(errorMessage(error, t));
    };
    const save = (next?: 'draft' | 'ready', leave = true, overwrite = false) => {
        persist(next, overwrite).then(
            (result) => {
                if (result === null) return;
                toast.success(next === 'ready' ? t('templates.editor.markedReady') : t('templates.editor.saved'));
                setConflict(null);
                if (leave && back) setLeaveTo(back);
                else goToOwnPage();
            },
            (error: unknown) => saveFailed(error, next),
        );
    };
    useUnsaved(canEdit && dirty, () =>
        persist().then(
            (result) => result !== null,
            (error: unknown) => {
                saveFailed(error);
                return false;
            },
        ),
    );

    /** «Enviar a Meta» (o, con solo WhatsApp no oficial, dejarla lista): guarda primero si hay cambios. */
    const sendToMeta = async (acknowledge = false) => {
        if (draft.body_text.trim() === '') {
            setMissing({ body_text: t('templates.editor.bodyMissing') });
            return;
        }
        try {
            if ((dirty || id.current === '') && (await persist()) === null) return;
            const res = await submitWa.mutateAsync({ id: id.current, acknowledge });
            apply(res);
            notifyOwnSubmission(t, res.whatsapp_submission);
            if (back && res.whatsapp_submission.status !== 'failed') setLeaveTo(back);
            else goToOwnPage();
        } catch (error) {
            if (isApiError(error) && error.fieldErrors.category) {
                setCategoryWarning(error.fieldErrors.category);
                return;
            }
            saveFailed(error);
            goToOwnPage();
        }
    };

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                if (canEdit && dirty && !saveTemplate.isPending) save(undefined, false);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const serverErrors = isApiError(saveTemplate.error) ? saveTemplate.error.fieldErrors : isApiError(submitWa.error) ? submitWa.error.fieldErrors : {};
    const errors: Record<string, string> = { ...serverErrors, ...missing };
    const busy = saveTemplate.isPending || submitWa.isPending;

    // Solo lo que hace algo: «Guardar» con cambios, dejarla lista si no lo está y enviarla a Meta si hay qué enviarle.
    const saveAction: EditorAction | null =
        canEdit && dirty ? { key: 'save', label: t('common.save'), icon: Save, loading: saveTemplate.isPending && !submitWa.isPending, disabled: busy, title: t('templates.editor.saveShortcut') } : null;
    const toMeta = writing && numbers.official && !metaPending && (isNew || dirty || change !== null || template.wa_status !== 'APPROVED');
    const toReady = status !== 'ready' && (isWa ? writing && numbers.text_only : true);
    const finish: EditorAction | null =
        canEdit && (toMeta || toReady)
            ? {
                  key: 'finish',
                  label: t(toMeta ? 'templates.wa.editor.submit' : isWa ? 'templates.wa.editor.saveReady' : 'templates.editor.markReady'),
                  ...(toMeta ? { icon: Send } : {}),
                  loading: isWa ? submitWa.isPending : saveTemplate.isPending,
                  disabled: busy,
              }
            : null;
    const actions: EditorAction[] = [
        ...(saveAction && finish ? [saveAction] : []),
        ...(writing ? [] : [{ key: 'preview' as const, label: t('templates.preview.open'), icon: Eye }]),
        // La prueba de WhatsApp sale de lo guardado: una en blanco todavía no tiene de dónde.
        ...(canEdit && (template.channel === 'email' || (isWa && !isNew)) ? [{ key: 'test' as const, label: isWa ? t('templates.wa.editor.testMe') : t('templates.testSend.open'), icon: Send }] : []),
    ];
    const run = (key: EditorAction['key']) => {
        if (key === 'preview') setPreviewOpen(true);
        else if (key === 'test') setTestOpen(true);
        else if (key === 'save') save();
        else if (isWa) void sendToMeta();
        else save('ready');
    };

    const waTop = isWa ? <WaNotice template={template} draft={draft} set={set} canEdit={canEdit} writing={writing} dirty={dirty} status={status} isNew={isNew} /> : null;
    const otherWay: ReactNode =
        !isWa || !canEdit ? null : writing ? (
            template.wa_template_id === null && numbers.official ? (
                <p className="igr:text-support igr:text-muted-foreground">
                    {t('templates.wa.editor.haveApproved')} <LinkButton onClick={() => setWaMode('approved')}>{t('templates.wa.editor.useApproved')}</LinkButton>
                </p>
            ) : null
        ) : (
            <p className="igr:text-support">
                <LinkButton
                    onClick={() => {
                        setWaMode('write');
                        // La aprobada sigue enlazada (y saliendo) hasta que Meta apruebe el mensaje nuevo (0.78.0).
                        set(template.wa_status === 'APPROVED' ? { wa_template_id: saved.wa_template_id, variables: saved.variables } : { wa_template_id: null, variables: {} });
                    }}
                >
                    {t('templates.wa.editor.writeNew')}
                </LinkButton>
            </p>
        );

    return (
        <>
            <EditorBack back={back} />
            <h1 className="igr:sr-only">{isNew ? t('templates.new') : template.name}</h1>
            <div className="igr:space-y-4">
                <EditorHeader
                    channel={template.channel}
                    name={draft.name}
                    onName={(name) => set({ name })}
                    nameError={errors.name}
                    category={draft.category}
                    onCategory={(category) => set({ category })}
                    canEdit={canEdit}
                    dirty={dirty}
                    status={
                        // Con el WhatsApp oficial solo «Aprobada»: lo que falta lo dice el recuadro de abajo, con su explicación.
                        isNew ? null : isWa && !numbers.text_only ? (
                            template.wa_status === 'APPROVED' ? <StateText state="approved" /> : null
                        ) : (
                            <Badge variant={status === 'ready' ? 'success' : status === 'archived' ? 'outline' : 'secondary'}>{t(`templates.statuses.${status}`)}</Badge>
                        )
                    }
                    actions={actions}
                    primary={finish ?? saveAction}
                    onAction={run}
                />

                {errors.status ? (
                    <Callout tone="danger" title={t('templates.checks.notReady')}>
                        {errors.status}
                    </Callout>
                ) : isNew ? null : (
                    <PendingChecks checks={dirty ? live : checks} live={dirty} />
                )}
                {isNew || status === 'archived' ? null : <CarryNotice kind="template" id={template.id} busy={dirty} saved={saved} />}

                {template.channel === 'email' ? <EmailEditor draft={draft} set={set} canEdit={canEdit} canvas={canvas} errors={errors} /> : null}
                {template.channel === 'sms' ? (
                    <SmsEditor
                        text={draft.body_text}
                        allowMultipart={draft.sms_allow_multipart}
                        limits={template.sms_limits}
                        canEdit={canEdit}
                        error={errors.body_text}
                        allowError={errors.sms_allow_multipart}
                        onChange={set}
                    />
                ) : null}
                {writing ? (
                    <WaComposer value={{ body_text: draft.body_text, category: draft.category, wa_compose: draft.wa_compose }} onChange={set} disabled={!canEdit} errors={errors} top={waTop} after={otherWay} calls={numbers.calls} />
                ) : null}
                {isWa && !writing ? (
                    <>
                        {waTop}
                        <WaMappingEditor value={draft} onChange={set} canEdit={canEdit} />
                        {otherWay}
                    </>
                ) : null}
            </div>

            {writing ? null : <PreviewDialog open={previewOpen} onOpenChange={setPreviewOpen} channel={template.channel} draft={draft} canvas={canvas} />}
            {template.channel === 'email' ? <TestSendDialog open={testOpen} onOpenChange={setTestOpen} draft={draft} canvas={canvas} /> : null}
            {isWa && !isNew ? <WaTestDialog templateId={template.id} open={testOpen} onOpenChange={setTestOpen} {...(dirty ? { beforeSend: () => persist() } : {})} /> : null}

            <ConfirmDialog
                open={categoryWarning !== null}
                onOpenChange={(open) => {
                    if (open) return;
                    setCategoryWarning(null);
                    goToOwnPage();
                }}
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
                loading={saveTemplate.isPending || reloading}
                onClose={() => setConflict(null)}
                onOverwrite={() => save(conflict?.status, false, true)}
                onReload={() => {
                    setReloading(true);
                    void onReload?.();
                }}
            />
        </>
    );
}

function LinkButton({ onClick, children }: { onClick: () => void; children: ReactNode }) {
    return (
        <button type="button" onClick={onClick} className={cn('igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline', TOUCH_LINE)}>
            {children}
        </button>
    );
}

/** En qué va con Meta (o que no hace falta), dicho una sola vez y arriba del mensaje. */
function WaNotice({ template, draft, set, canEdit, writing, dirty, status, isNew }: { template: TemplateDetail; draft: Draft; set: (patch: Partial<Draft>) => void; canEdit: boolean; writing: boolean; dirty: boolean; status: TemplateDetail['status']; isNew: boolean }) {
    const { t } = useTranslation();
    const change = template.wa_change ?? null;
    const fix = { bodyText: draft.body_text, category: draft.category, canEdit: canEdit && writing, onFix: (text: string) => set({ body_text: text }) };

    if (template.wa_status === 'REJECTED') return <WaRejection template={template} {...fix} />;
    if (template.wa_numbers?.text_only) {
        // Con un WhatsApp no oficial no hay que esperar a nadie: se dice en una línea y solo mientras es un borrador.
        return status === 'ready' ? null : <p className="igr:text-support igr:text-muted-foreground">{t('templates.wa.editor.textOnlyHelp')}</p>;
    }
    // En blanco solo se dice si falta conectar el número: que hay que enviarla a Meta ya lo dice el botón.
    if (isNew) return template.wa_numbers?.official ? <UnofficialWaNote /> : <WaStatusCallout template={{ ...template, excerpt: 'x' }} hideAction />;
    const notice =
        change !== null && waChangeRejected(template) ? (
            <WaRejection title={t('templates.wa.change.rejectedTitle')} template={{ wa_rejected_text: change.rejected_text, wa_rejected_advice: change.rejected_advice, wa_rejected_reason: change.rejected_reason }} {...fix} />
        ) : change !== null ? (
            <Callout tone="warning" title={t('templates.wa.change.pendingTitle')}>
                {t('templates.wa.change.pendingHelp')}
            </Callout>
        ) : template.wa_status === 'APPROVED' && writing && dirty ? (
            <Callout tone="info" title={t('templates.wa.change.editTitle')}>
                {t('templates.wa.change.editHelp')}
            </Callout>
        ) : template.wa_status !== 'APPROVED' && (template.wa_template_id !== null || writing) ? (
            <WaStatusCallout template={template} hideAction />
        ) : null;
    return (
        <>
            {notice}
            <UnofficialWaNote />
        </>
    );
}
