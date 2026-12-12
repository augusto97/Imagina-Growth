import { useQueryClient } from '@tanstack/react-query';
import { Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { type TemplateDetail, useCreateTemplate, useTemplate, useUpdateTemplate } from '@/features/templates/api';
import { useSubmitWhatsApp } from '@/features/templates/wa/api';
import { EMPTY_COMPOSE, WaComposer, type WaComposeValue } from '@/features/templates/wa/WaComposer';
import { WaRejection } from '@/features/templates/wa/WaRejection';
import { WaTestDialog } from '@/features/templates/wa/WaTestDialog';
import { notifyOwnSubmission, WaStatusCallout } from '@/features/templates/WaStatus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { campaignKeys } from './api';

/**
 * El WhatsApp de la campaña escrito sin salir del asistente (M5): el mismo editor de Plantillas
 * (burbuja, fichas de datos, escribir con IA), siempre de marketing. Al guardarlo por primera
 * vez se crea la plantilla y se une a la campaña con `onAttach`; «Enviar a Meta» la manda a
 * revisión y, en «Revisar», la campaña puede quedar esperando a que Meta la apruebe.
 */
export function WaCampaignMessage({ templateId, campaignName, canManage, onAttach }: { templateId: string | null; campaignName: string; canManage: boolean; onAttach: (id: string) => void }) {
    if (templateId === null) return <Editor template={null} campaignName={campaignName} canManage={canManage} onAttach={onAttach} />;
    return <Saved templateId={templateId} campaignName={campaignName} canManage={canManage} onAttach={onAttach} />;
}

function Saved({ templateId, campaignName, canManage, onAttach }: { templateId: string; campaignName: string; canManage: boolean; onAttach: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const template = useTemplate(workspace.id, templateId);
    if (!template.data) return template.isError ? <FieldError message={errorMessage(template.error, t)} /> : <Skeleton className="igr:h-64" />;
    return <Editor key={template.data.id} template={template.data} campaignName={campaignName} canManage={canManage} onAttach={onAttach} />;
}

/** Lo que se guarda: el WhatsApp de una campaña siempre es de marketing. */
export function composeFrom(template: Pick<TemplateDetail, 'body_text' | 'wa_compose'> | null): WaComposeValue {
    return { body_text: template?.body_text ?? '', category: 'marketing', wa_compose: template?.wa_compose ?? EMPTY_COMPOSE };
}

function Editor({ template, campaignName, canManage, onAttach }: { template: TemplateDetail | null; campaignName: string; canManage: boolean; onAttach: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateTemplate(workspace.id);
    const update = useUpdateTemplate(workspace.id, template?.id ?? '');
    const submit = useSubmitWhatsApp(workspace.id);
    const qc = useQueryClient();
    const [draft, setDraft] = useState<WaComposeValue>(() => composeFrom(template));
    const [saved, setSaved] = useState(() => JSON.stringify(composeFrom(template)));
    const [testOpen, setTestOpen] = useState(false);
    const dirty = JSON.stringify(draft) !== saved;
    const set = (patch: Partial<WaComposeValue>) => setDraft((d) => ({ ...d, ...patch, category: 'marketing' }));
    const busy = create.isPending || update.isPending || submit.isPending;
    const canEdit = canManage && !busy;
    const errors = isApiError(create.error) ? create.error.fieldErrors : isApiError(update.error) ? update.error.fieldErrors : isApiError(submit.error) ? submit.error.fieldErrors : {};

    /** Guarda el texto; la primera vez crea la plantilla y la une a la campaña. Devuelve su id. */
    const persist = async (): Promise<string> => {
        const data = { body_text: draft.body_text, category: 'marketing' as const, wa_compose: draft.wa_compose };
        if (template === null) {
            const created = await create.mutateAsync({ channel: 'whatsapp', name: t('campaigns.waCompose.templateName', { name: campaignName }), ...data });
            setSaved(JSON.stringify(draft));
            onAttach(created.id);
            return created.id;
        }
        if (dirty) await update.mutateAsync(data);
        setSaved(JSON.stringify(draft));
        return template.id;
    };

    const save = () => {
        persist().then(
            () => toast.success(t('campaigns.waCompose.saved')),
            (error: unknown) => {
                if (!isApiError(error)) toast.error(errorMessage(error, t));
            },
        );
    };

    const sendToMeta = async () => {
        try {
            const id = await persist();
            const res = await submit.mutateAsync({ id });
            notifyOwnSubmission(t, res.whatsapp_submission);
            void qc.invalidateQueries({ queryKey: campaignKeys.options(workspace.id) });
        } catch (error) {
            if (!isApiError(error) || Object.keys(error.fieldErrors).length === 0) toast.error(errorMessage(error, t));
        }
    };

    const pending = template?.wa_status === 'PENDING' || template?.wa_status === 'IN_APPEAL';
    const top = (
        <div className="igr:space-y-3">
            {template?.wa_status === 'REJECTED' ? (
                <WaRejection template={template} bodyText={draft.body_text} category="marketing" canEdit={canEdit} onFix={(text) => set({ body_text: text })} />
            ) : template !== null && template.wa_template_id !== null ? (
                <WaStatusCallout template={template} hideAction />
            ) : (
                <Callout tone="info">{t('campaigns.waCompose.intro')}</Callout>
            )}
            {pending ? <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.waCompose.pendingHint')}</p> : null}
        </div>
    );

    return (
        <div className="igr:space-y-3">
            <WaComposer value={draft} onChange={set} disabled={!canEdit} errors={errors} top={top} calls={template?.wa_numbers?.calls} />
            <FieldError message={errors.name ?? errors.status} />
            {canManage ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button type="button" variant="outline" size="sm" onClick={save} loading={(create.isPending || update.isPending) && !submit.isPending} disabled={busy || (!dirty && template !== null) || draft.body_text.trim() === ''}>
                        {t('campaigns.waCompose.save')}
                    </Button>
                    {template?.wa_status !== 'APPROVED' || dirty ? (
                        <Button type="button" size="sm" onClick={() => void sendToMeta()} loading={submit.isPending} disabled={busy || draft.body_text.trim() === ''}>
                            <Send className="igr:size-4" aria-hidden />
                            {template?.wa_template_id ? t('campaigns.waCompose.resend') : t('campaigns.waCompose.send')}
                        </Button>
                    ) : null}
                    {template !== null ? (
                        <Button type="button" variant="ghost" size="sm" onClick={() => setTestOpen(true)} disabled={busy}>
                            {t('campaigns.waCompose.test')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
            {template !== null ? <WaTestDialog templateId={template.id} open={testOpen} onOpenChange={setTestOpen} {...(dirty ? { beforeSend: () => persist() } : {})} /> : null}
        </div>
    );
}
