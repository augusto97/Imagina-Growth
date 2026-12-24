import { CircleAlert, CircleCheck, Clock, Send, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Skeleton } from '@/components/ui/skeleton';
import { useInstallFromGallery, useWaGalleryPreview } from '@/features/gallery/api';
import type { WaSubmission } from '@/features/gallery/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import type { TemplateSummary } from './api';
import { PhoneMock, WaBubble } from './editor/MessageMock';
import { useSubmitWhatsApp } from './wa/api';

/*
 * En qué va la aprobación de Meta de una plantilla de WhatsApp, dicho en palabras, y qué falta para poder enviarla:
 * conectar el número oficial, enviarla a revisión (las de la galería quedan en borrador), esperar la revisión, corregir
 * un rechazo o elegir la aprobada. Lo usan la lista de plantillas y el editor.
 */

export type WaState = 'approved' | 'pending' | 'rejected' | 'paused' | 'disabled' | 'connect' | 'submit' | 'choose' | 'write' | 'text_only';

/**
 * `excerpt` (la primera línea del texto escrito) y `textOnly` (solo hay WhatsApp no oficial) son de la 0.28.0: una
 * escrita en el editor y sin enlazar va a Meta («submit»), espera el número («connect») o, sin número oficial, sale tal
 * cual («text_only»); sin texto, falta escribirla («write»).
 */
export function waStateOf(tpl: Pick<TemplateSummary, 'channel' | 'wa_status' | 'library_key'> & { excerpt?: string | null }, connected: boolean, textOnly = false): WaState | null {
    if (tpl.channel !== 'whatsapp') return null;
    switch (tpl.wa_status) {
        case 'APPROVED':
            return 'approved';
        case 'PENDING':
        case 'IN_APPEAL':
            return 'pending';
        case 'REJECTED':
            return 'rejected';
        case 'PAUSED':
            return 'paused';
        case 'DISABLED':
        case 'DELETED':
        case 'PENDING_DELETION':
        case 'LIMIT_EXCEEDED':
            return 'disabled';
        default:
            break;
    }
    const written = (tpl.excerpt ?? '').trim() !== '';
    if (textOnly && (written || tpl.library_key?.startsWith('wa_'))) return 'text_only';
    if (tpl.library_key === null || !tpl.library_key.startsWith('wa_')) {
        if (tpl.excerpt === undefined) return 'choose';
        if (!written) return 'write';
    }
    return connected ? 'submit' : 'connect';
}

/** Las claves del título y la explicación de cada estado (los de la 0.28.0 viven en `templates.wa.state`). */
export function waStateKeys(state: WaState): { title: string; help: string } {
    return state === 'write' || state === 'text_only'
        ? { title: `templates.wa.state.${state}`, help: `templates.wa.state.${state}Help` }
        : { title: `templates.meta.state.${state}`, help: `templates.meta.help.${state}` };
}

const STATE_STYLE: Record<WaState, { icon: LucideIcon; tone: string }> = {
    approved: { icon: CircleCheck, tone: 'igr:text-success' },
    pending: { icon: Clock, tone: 'igr:text-warning' },
    rejected: { icon: CircleAlert, tone: 'igr:text-destructive' },
    paused: { icon: CircleAlert, tone: 'igr:text-warning' },
    disabled: { icon: CircleAlert, tone: 'igr:text-destructive' },
    connect: { icon: CircleAlert, tone: 'igr:text-warning' },
    submit: { icon: Send, tone: 'igr:text-info' },
    choose: { icon: CircleAlert, tone: 'igr:text-warning' },
    write: { icon: CircleAlert, tone: 'igr:text-muted-foreground' },
    text_only: { icon: CircleCheck, tone: 'igr:text-success' },
};

/** Envía a revisión de Meta una de WhatsApp de la galería (el mismo «instalar», que es idempotente). */
export function useSubmitToMeta() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const install = useInstallFromGallery(workspace.id);
    const submit = (key: string) =>
        install.mutate(
            { key, submit: true },
            {
                onSuccess: (res) => notifySubmission(t, res.whatsapp_submission),
                onError: (e) => toast.error(t('templates.meta.submitFailed'), isApiError(e) ? e.message : undefined),
            },
        );
    return { submit, pending: install.isPending, key: install.variables?.key ?? null };
}

export function notifySubmission(t: ReturnType<typeof useTranslation>['t'], submission: WaSubmission | null): void {
    if (submission === null) return;
    if (submission.status === 'failed') {
        toast.error(t('templates.meta.toast.failed'), submission.message);
        return;
    }
    const kind = submission.status === 'linked' && submission.wa_status === 'APPROVED' ? 'linkedApproved' : submission.status;
    toast.success(t(`templates.meta.toast.${kind}`));
}

/** ¿Meta dijo que no al cambio de una aprobada (0.78.0)? */
export function waChangeRejected(template: Pick<TemplateSummary, 'wa_change'>): boolean {
    return template.wa_change != null && template.wa_change.status !== 'PENDING' && template.wa_change.status !== 'IN_APPEAL';
}

/** Lo que está bien se dice con una palabra: en una lista de 40 aprobadas, la frase entera tapaba a la que pide algo (0.84.0). */
const SHORT: Partial<Record<WaState, string>> = { approved: 'templates.meta.short.approved', text_only: 'templates.meta.short.text_only' };

/** Un estado con su signo: el que pide atención, entero y con color; el normal, corto y en gris (completo al pasar el mouse). */
export function StateText({ state, label, children }: { state: WaState; label?: string; children?: ReactNode }) {
    const { t } = useTranslation();
    const { icon: Icon, tone } = STATE_STYLE[state];
    const short = SHORT[state];
    const long = label ?? t(waStateKeys(state).title);
    return (
        <span className={cn('igr:inline-flex igr:items-start igr:gap-1.5 igr:align-top igr:text-support', short ? 'igr:text-muted-foreground' : tone)} title={short && !label ? long : undefined}>
            <Icon className={cn('igr:mt-[3px] igr:size-3.5 igr:shrink-0', tone)} aria-hidden />
            <span>
                {short && !label ? t(short) : long}
                {children}
            </span>
        </span>
    );
}

/** El estado en una línea, para la lista. */
export function WaStatusText({ template, connected, textOnly = false }: { template: TemplateSummary; connected: boolean; textOnly?: boolean }) {
    const { t } = useTranslation();
    const state = waStateOf(template, connected, textOnly);
    if (state === null) return null;
    return (
        <StateText state={state}>
            {template.wa_change ? <span className={cn('igr:block', waChangeRejected(template) ? 'igr:text-destructive' : 'igr:text-warning')}>{t(`templates.wa.change.${waChangeRejected(template) ? 'rejected' : 'pending'}`)}</span> : null}
        </StateText>
    );
}

/** El botón para resolver lo que falta, si hay algo que hacer desde aquí. */
export function WaStatusAction({ template, connected, size = 'sm', textOnly = false }: { template: TemplateSummary; connected: boolean; size?: 'sm' | 'md'; textOnly?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const { submit, pending, key } = useSubmitToMeta();
    const own = useSubmitWhatsApp(workspace.id);
    const state = waStateOf(template, connected, textOnly);
    if (!canEdit || state === null) return null;
    if (state === 'connect') {
        return (
            <Button asChild size={size} variant="outline">
                <Link to={`/w/${workspace.id}/conexiones`}>{t('templates.meta.action.connect')}</Link>
            </Button>
        );
    }
    if (state === 'submit' && template.library_key) {
        const libraryKey = template.library_key;
        return (
            <Button size={size} loading={pending && key === libraryKey} onClick={() => submit(libraryKey)}>
                <Send />
                {t('templates.meta.action.submit')}
            </Button>
        );
    }
    if (state === 'submit') {
        // Escrita en el editor (0.28.0): se envía tal como está guardada.
        return (
            <Button
                size={size}
                loading={own.isPending}
                onClick={() =>
                    own.mutate(
                        { id: template.id },
                        {
                            onSuccess: (res) => notifyOwnSubmission(t, res.whatsapp_submission),
                            onError: (e) => toast.error(t('templates.meta.submitFailed'), isApiError(e) ? e.message : undefined),
                        },
                    )
                }
            >
                <Send />
                {t('templates.meta.action.submit')}
            </Button>
        );
    }
    return null;
}

/** El aviso de «Enviar a Meta» de una escrita en el editor (0.28.0). */
export function notifyOwnSubmission(t: ReturnType<typeof useTranslation>['t'], submission: { status: string; message: string }): void {
    if (submission.status === 'failed') {
        toast.error(t('templates.meta.toast.failed'), submission.message);
    } else if (submission.status === 'unchanged' || submission.status === 'not_connected') {
        toast.info(submission.message);
    } else if (submission.status === 'change_submitted') {
        toast.success(t('templates.wa.editor.toast.changeSubmitted'), t('templates.wa.editor.toast.changeHelp'));
    } else {
        toast.success(t(`templates.wa.editor.toast.${submission.status === 'text_only' ? 'textOnly' : 'submitted'}`));
    }
}

/** El texto que se envía a revisión de Meta (una de la galería todavía sin enlazar), con los datos de ejemplo. */
export function WaProposalPreview({ libraryKey, help }: { libraryKey: string; help?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const preview = useWaGalleryPreview(workspace.id, libraryKey);
    if (preview.isPending) {
        return <Skeleton className="igr:h-60 igr:w-full igr:max-w-[320px] igr:rounded-[30px]" />;
    }
    if (!preview.data?.ok) {
        return null;
    }
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:font-medium">{t('templates.meta.proposalTitle')}</p>
            <PhoneMock business={workspace.name} compact className="igr:mx-0">
                <WaBubble body={preview.data.text ?? ''} footer={preview.data.whatsapp?.footer ?? null} buttons={(preview.data.whatsapp?.buttons ?? []).map((b) => ({ text: b.text, url: b.type === 'URL' }))} />
            </PhoneMock>
            <p className="igr:text-caption igr:text-muted-foreground">{help ?? t('templates.meta.proposalHelp')}</p>
        </div>
    );
}

/** En el editor: el estado con su explicación y la acción. */
export function WaStatusCallout({ template, textOnly = false, hideAction = false }: { template: TemplateSummary; textOnly?: boolean; hideAction?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connected = workspace.connections?.channels.includes('whatsapp') ?? false;
    const state = waStateOf(template, connected, textOnly);
    if (state === null) return null;
    const tone = state === 'approved' || state === 'text_only' ? 'success' : state === 'rejected' || state === 'disabled' ? 'danger' : state === 'submit' || state === 'write' ? 'info' : 'warning';
    const keys = waStateKeys(state);
    const action =
        state === 'connect' ? (
            <Button asChild size="sm" variant="outline">
                <Link to={`/w/${workspace.id}/conexiones`}>{t('templates.meta.action.connect')}</Link>
            </Button>
        ) : hideAction ? null : (
            <WaStatusAction template={template} connected={connected} textOnly={textOnly} />
        );
    return (
        <Callout tone={tone} title={t(keys.title)} action={action}>
            {t(keys.help, { reason: template.wa_rejected_reason ?? t('templates.meta.noReason') })}
        </Callout>
    );
}
