import { ArrowLeft, Eye, Mail, MessageCircle, MessageSquareText, Save, Send } from 'lucide-react';
import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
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
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useDebounced } from '@/hooks/useDebounced';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useBusiness } from '@/features/contacts/business';
import { errorMessage } from '@/features/contacts/errors';
import { SuggestSubjectButton, SuggestVariantsButton } from '@/features/copilot/Suggest';
import {
    CATEGORIES,
    type PreviewResult,
    type TemplateCategory,
    type TemplateDetail,
    type TemplateInput,
    type TestSendResult,
    type WaCompose,
    type WaVariables,
    usePreviewDraft,
    useSubjectPreview,
    useTemplate,
    useTestSendDraft,
    useUpdateTemplate,
    useWaSources,
} from './api';
import { hasLiquid, insertAt, liveChecks, missingWaSlots, waBodyOf } from './content';
import { safeReturn } from './returnTo';
import { UnofficialWaNote } from './UnofficialWaNote';
import { notifyOwnSubmission, WaStatusCallout, WaStatusText } from './WaStatus';
import { useSubmitWhatsApp } from './wa/api';
import { EMPTY_COMPOSE, WaComposer } from './wa/WaComposer';
import { WaMappingEditor } from './wa/WaMapping';
import { WaRejection } from './wa/WaRejection';
import { WaTestDialog } from './wa/WaTestDialog';
import { ChecksList } from './editor/ChecksList';
import type { EmailCanvasHandle, EmailOutput } from './editor/EmailCanvas';
import { PreviewContactPicker, PreviewView } from './editor/PreviewPanel';
import { SmsEditor } from './editor/SmsEditor';
import { VariablePicker } from './editor/VariablePicker';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { MissingState } from '@/features/campaigns/MissingState';

const EmailCanvas = lazy(() => import('./editor/EmailCanvas'));

const CHANNEL_ICON = { email: Mail, sms: MessageSquareText, whatsapp: MessageCircle } as const;

interface Draft {
    name: string;
    category: TemplateCategory;
    subject: string;
    preheader: string;
    body_mjml: string | null;
    body_html: string | null;
    body_text: string;
    sms_allow_multipart: boolean;
    editor_state: string | null;
    wa_template_id: string | null;
    variables: WaVariables;
    wa_compose: WaCompose;
}

/** WhatsApp: escribir el mensaje (y enviarlo a Meta desde aquí) o usar una plantilla que ya está aprobada en Meta. */
type WaMode = 'write' | 'approved';

function toDraft(t: TemplateDetail): Draft {
    return {
        name: t.name,
        category: t.category,
        subject: t.subject ?? '',
        preheader: t.preheader ?? '',
        body_mjml: t.body_mjml,
        body_html: t.body_html,
        body_text: t.body_text ?? '',
        sms_allow_multipart: t.sms_allow_multipart,
        editor_state: t.editor_state,
        wa_template_id: t.wa_template_id,
        variables: Array.isArray(t.variables) ? {} : t.variables,
        wa_compose: t.wa_compose ?? EMPTY_COMPOSE,
    };
}

function toInput(d: Draft, channel: TemplateDetail['channel'], waMode: WaMode): TemplateInput {
    const common = { name: d.name, category: d.category };
    if (channel === 'email') return { ...common, subject: d.subject, preheader: d.preheader, body_mjml: d.body_mjml, body_html: d.body_html, editor_state: d.editor_state };
    if (channel === 'sms') return { ...common, body_text: d.body_text, sms_allow_multipart: d.sms_allow_multipart };
    if (waMode === 'approved') return { ...common, body_text: null, wa_template_id: d.wa_template_id, variables: d.variables };
    return { ...common, body_text: d.body_text, wa_compose: d.wa_compose, wa_template_id: d.wa_template_id, variables: d.variables };
}

function initialWaMode(t: TemplateDetail): WaMode {
    return t.wa_template_id !== null && (t.body_text ?? '').trim() === '' ? 'approved' : 'write';
}

/** Editor de una plantilla: correo (arrastrar y soltar), SMS o WhatsApp (el mensaje con su burbuja y el envío a Meta). */
export function TemplateEditorPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { templateId = '' } = useParams();
    const template = useTemplate(workspace.id, templateId);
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
                <Skeleton className="igr:mb-4 igr:h-12" />
                <Skeleton className="igr:h-[560px]" />
            </>
        );
    }
    return (
        <>
            {back}
            <Editor key={template.data.id} template={template.data} />
        </>
    );
}

function Editor({ template }: { template: TemplateDetail }) {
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
    const dirty = JSON.stringify(draft) !== JSON.stringify(saved);
    const set = useCallback((patch: Partial<Draft>) => setDraft((d) => ({ ...d, ...patch })), []);
    const Icon = CHANNEL_ICON[template.channel];
    const numbers = template.wa_numbers ?? { official: false, text_only: false };
    const connected = workspace.connections?.channels.includes('whatsapp') ?? false;
    const metaPending = template.wa_status === 'PENDING' || template.wa_status === 'IN_APPEAL';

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
        setDraft(next);
        setSaved(next);
        setServerChecks(result.checks);
    };

    const persist = async (status?: 'draft' | 'ready'): Promise<TemplateDetail> => {
        let current = draft;
        if (template.channel === 'email') {
            const out = canvas.current?.output();
            if (out) current = { ...draft, body_mjml: out.mjml, body_html: out.html, editor_state: out.state };
        }
        const result = await update.mutateAsync({ ...toInput(current, template.channel, waMode), ...(status ? { status } : {}) });
        apply(result);
        return result;
    };

    const save = (status?: 'draft' | 'ready', leave = true) => {
        persist(status).then(
            () => {
                toast.success(status === 'ready' ? t('templates.editor.markedReady') : t('templates.editor.saved'));
                if (leave && back) setLeaveTo(back);
            },
            (error: unknown) => toast.error(errorMessage(error, t)),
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
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-full igr:items-start igr:gap-3 igr:md:basis-0">
                    <span className="igr:mt-1 igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-muted">
                        <Icon className="igr:size-4" aria-hidden="true" />
                    </span>
                    <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5">
                        <Input
                            value={draft.name}
                            onChange={(e) => set({ name: e.target.value })}
                            disabled={!canEdit}
                            aria-label={t('templates.fields.name')}
                            className="igr:h-9 igr:max-w-xl igr:text-base igr:font-semibold"
                            maxLength={160}
                        />
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-[13px] igr:text-muted-foreground">
                            <span>{t(`templates.channels.${template.channel}`)}</span>
                            <span aria-hidden="true">·</span>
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
                                <WaStatusText template={template} connected={connected} textOnly={numbers.text_only} />
                            ) : (
                                <Badge variant={status === 'ready' ? 'success' : status === 'archived' ? 'outline' : 'secondary'}>{t(`templates.statuses.${status}`)}</Badge>
                            )}
                            {template.library_key && <Badge variant="outline">{t('templates.fromLibrary')}</Badge>}
                            {dirty && <span className="igr:text-warning">{t('templates.editor.unsaved')}</span>}
                        </div>
                    </div>
                </div>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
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
                                variant="outline"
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

interface EditorProps {
    draft: Draft;
    set: (patch: Partial<Draft>) => void;
    canEdit: boolean;
}

/** El campo por id: los componentes de UI compartidos no reenvían `ref`. */
function fieldById(id: string): HTMLInputElement | HTMLTextAreaElement | null {
    return document.getElementById(id) as HTMLInputElement | HTMLTextAreaElement | null;
}

/** Campo de texto de una línea con selector de variables que inserta en el cursor. */
function LiquidField({
    id,
    label,
    value,
    onChange,
    disabled,
    max,
    error,
    help,
    rendered,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (v: string) => void;
    disabled: boolean;
    max: number;
    error?: string | undefined;
    help?: string;
    /** El texto con los datos de ejemplo (0.59.0): se muestra debajo solo si el campo lleva variables. */
    rendered?: string | null | undefined;
}) {
    const { t } = useTranslation();
    const length = Array.from(value).length;
    return (
        <div className="igr:space-y-1.5">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <Label htmlFor={id}>{label}</Label>
                <span className={length > max ? 'igr:text-xs igr:text-warning' : 'igr:text-xs igr:text-muted-foreground'} aria-live="polite">
                    {t('templates.fields.chars', { n: length, max })}
                </span>
            </div>
            <div className="igr:flex igr:gap-2">
                <Input id={id} value={value} onChange={(e) => onChange(e.target.value)} disabled={disabled} aria-invalid={error ? true : undefined} />
                <VariablePicker
                    size="icon"
                    disabled={disabled}
                    label={t('templates.variables.insertIn', { field: label })}
                    onPick={(expr) => {
                        const el = fieldById(id);
                        const r = insertAt(value, el?.selectionStart ?? value.length, el?.selectionEnd ?? value.length, expr);
                        onChange(r.value);
                        requestAnimationFrame(() => {
                            el?.focus();
                            el?.setSelectionRange(r.caret, r.caret);
                        });
                    }}
                />
            </div>
            {rendered && hasLiquid(value) ? (
                <p className="igr:truncate igr:text-xs igr:text-muted-foreground" title={rendered}>
                    <span className="igr:font-medium igr:text-foreground">{t('templates.fields.looksLike')}</span> {rendered}
                </p>
            ) : null}
            {help && <p className="igr:text-xs igr:text-muted-foreground">{help}</p>}
            <FieldError message={error} />
        </div>
    );
}

function EmailEditor({ draft, set, canEdit, canvas, errors }: EditorProps & { canvas: React.RefObject<EmailCanvasHandle | null>; errors: Record<string, string> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { store, services } = useBusiness();
    // Sin datos del tipo de negocio todavía (null), se ofrecen todos los bloques.
    const business = useMemo(() => ({ store: store || !services, services: services || !store }), [store, services]);
    const [device, setDevice] = useState<'desktop' | 'mobile'>('desktop');
    const phone = useMedia(PHONE_QUERY);
    const onChange = useCallback((out: EmailOutput) => set({ body_mjml: out.mjml, body_html: out.html, editor_state: out.state }), [set]);
    const subject = useDebounced(draft.subject, 400);
    const preheader = useDebounced(draft.preheader, 400);
    const inbox = useSubjectPreview(workspace.id, subject, preheader);

    return (
        <div className="igr:space-y-4">
            <Card>
                <CardContent className="igr:grid igr:gap-4 igr:pt-5 igr:md:grid-cols-2">
                    <LiquidField
                        id="tpl-subject"
                        label={t('templates.fields.subject')}
                        value={draft.subject}
                        onChange={(v) => set({ subject: v })}
                        disabled={!canEdit}
                        max={80}
                        error={errors.subject}
                        rendered={inbox.data?.subject}
                    />
                    <LiquidField
                        id="tpl-preheader"
                        label={t('templates.fields.preheader')}
                        value={draft.preheader}
                        onChange={(v) => set({ preheader: v })}
                        disabled={!canEdit}
                        max={120}
                        error={errors.preheader}
                        help={t('templates.fields.preheaderHelp')}
                        rendered={inbox.data?.preheader}
                    />
                    {canEdit ? (
                        <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-1 igr:md:col-span-2">
                            <SuggestSubjectButton onPick={(subject, preheader) => set({ subject, preheader })} />
                            {draft.subject.trim() !== '' ? <SuggestVariantsButton text={draft.subject} kind="subject" onPick={(subject) => set({ subject })} /> : null}
                        </div>
                    ) : null}
                </CardContent>
            </Card>
            {phone ? <Callout tone="info" title={t('templates.editor.phoneTitle')}>{t('templates.editor.phoneHelp')}</Callout> : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-[13px] igr:text-muted-foreground">{t('templates.editor.canvasHelp')}</p>
                <div className="igr:flex igr:gap-2">
                    <div className="igr:flex igr:gap-1" role="group" aria-label={t('templates.preview.device')}>
                        {(['desktop', 'mobile'] as const).map((d) => (
                            <Button
                                key={d}
                                type="button"
                                size="sm"
                                variant={device === d ? 'secondary' : 'ghost'}
                                aria-pressed={device === d}
                                onClick={() => {
                                    setDevice(d);
                                    canvas.current?.setDevice(d);
                                }}
                            >
                                {t(`templates.preview.${d}`)}
                            </Button>
                        ))}
                    </div>
                    <VariablePicker
                        disabled={!canEdit}
                        onPick={(expr) => {
                            if (!canvas.current?.insertVariable(expr)) {
                                void navigator.clipboard.writeText(expr).catch(() => undefined);
                                toast.success(t('templates.variables.copied'));
                            }
                        }}
                    />
                </div>
            </div>
            <div className="igr:h-[calc(100vh-300px)] igr:min-h-[560px]">
                <Suspense fallback={<Skeleton className="igr:h-full" />}>
                    <EmailCanvas
                        ref={canvas}
                        mjml={draft.body_mjml}
                        state={draft.editor_state}
                        readOnly={!canEdit}
                        business={business}
                        brand={workspace.brand_kit?.color ?? workspace.branding?.primary_color ?? null}
                        onChange={onChange}
                    />
                </Suspense>
            </div>
            <FieldError message={errors.body_html} />
        </div>
    );
}


function PreviewDialog({
    open,
    onOpenChange,
    channel,
    draft,
    canvas,
}: {
    open: boolean;
    onOpenChange: (o: boolean) => void;
    channel: TemplateDetail['channel'];
    draft: Draft;
    canvas: React.RefObject<EmailCanvasHandle | null>;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const preview = usePreviewDraft(workspace.id);
    const sources = useWaSources(workspace.id, channel === 'whatsapp' && open);
    const [contact, setContact] = useState<{ id: string; name: string } | null>(null);
    const [result, setResult] = useState<PreviewResult | null>(null);
    const mutate = preview.mutate;

    useEffect(() => {
        if (!open) return;
        const out = channel === 'email' ? canvas.current?.output() : null;
        mutate(
            {
                channel,
                category: draft.category,
                subject: draft.subject,
                preheader: draft.preheader,
                body_html: out?.html ?? draft.body_html,
                // WhatsApp aquí es siempre una aprobada en Meta con su mapeo (lo escrito se ve en la burbuja del editor).
                body_text: channel === 'whatsapp' ? '' : draft.body_text,
                wa_template_id: draft.wa_template_id,
                variables: draft.variables,
                contact_id: contact?.id ?? null,
            },
            { onSuccess: setResult, onError: () => setResult(null) },
        );
    }, [open, contact, channel, draft, canvas, mutate]);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>{t('templates.preview.title')}</DialogTitle>
                    <DialogDescription>{contact ? t('templates.preview.realHelp') : t('templates.preview.sampleHelp')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    <PreviewContactPicker contact={contact} onChange={setContact} />
                    {preview.isPending && !result ? (
                        <Skeleton className="igr:h-[420px]" />
                    ) : preview.isError ? (
                        <div role="alert" className="igr:rounded-md igr:border igr:border-destructive/40 igr:bg-destructive/5 igr:p-3 igr:text-[13px] igr:text-destructive">
                            {errorMessage(preview.error, t)}
                        </div>
                    ) : result ? (
                        <PreviewView result={result} channel={channel} waBody={waBodyOf(sources.data?.find((s) => s.id === draft.wa_template_id))} />
                    ) : null}
                </div>
            </DialogContent>
        </Dialog>
    );
}

/**
 * «Enviar prueba» de un correo: lo que hay en el editor, con datos de ejemplo, a una dirección (por defecto la de
 * quien edita), por el canal de correo del espacio de trabajo. No hace falta guardar antes.
 */
function TestSendDialog({
    open,
    onOpenChange,
    draft,
    canvas,
}: {
    open: boolean;
    onOpenChange: (o: boolean) => void;
    draft: Draft;
    canvas: React.RefObject<EmailCanvasHandle | null>;
}) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const send = useTestSendDraft(workspace.id);
    const [to, setTo] = useState('');
    const [result, setResult] = useState<TestSendResult | null>(null);
    const fieldErrors = isApiError(send.error) ? send.error.fieldErrors : {};

    const submit = () => {
        const out = canvas.current?.output();
        setResult(null);
        send.mutate(
            { subject: draft.subject, preheader: draft.preheader, category: draft.category, body_html: out?.html ?? draft.body_html ?? '', to: to.trim() || me.user.email },
            { onSuccess: setResult },
        );
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => {
                onOpenChange(o);
                if (!o) {
                    setResult(null);
                    send.reset();
                }
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('templates.testSend.title')}</DialogTitle>
                    <DialogDescription>{t('templates.testSend.help')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="tpl-test-to">{t('templates.testSend.to')}</Label>
                        <Input
                            id="tpl-test-to"
                            type="email"
                            value={to}
                            placeholder={me.user.email}
                            onChange={(e) => setTo(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    submit();
                                }
                            }}
                            aria-invalid={fieldErrors.to ? true : undefined}
                        />
                        <FieldError message={fieldErrors.to} />
                    </div>
                    {result ? (
                        <Callout tone={result.sent ? 'success' : 'warning'} title={result.sent ? t('templates.testSend.sentTitle', { to: result.to }) : t('templates.testSend.failedTitle')}>
                            {result.message}
                        </Callout>
                    ) : null}
                    {send.isError && !fieldErrors.to ? (
                        <Callout tone="danger" title={t('templates.testSend.failedTitle')}>
                            {errorMessage(send.error, t)}
                        </Callout>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                        {t('templates.testSend.close')}
                    </Button>
                    <Button type="button" onClick={submit} loading={send.isPending}>
                        <Send className="igr:size-4" />
                        {t('templates.testSend.send')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
