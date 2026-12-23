import { Send } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { type PreviewResult, type TemplateDetail, type TestSendResult, usePreviewDraft, useTestSendDraft, useWaSources } from '../api';
import { waBodyOf } from '../content';
import type { Draft } from './draft';
import type { EmailCanvasHandle } from './EmailCanvas';
import { PreviewContactPicker, PreviewView } from './PreviewPanel';

/*
 * «Vista previa» y «Enviar prueba» de lo que hay en el editor, sin guardar (0.62.0: compartidos entre Plantillas y el
 * paso «Tu mensaje» de las campañas).
 */

export function PreviewDialog({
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
                        <div role="alert" className="igr:rounded-md igr:border igr:border-destructive-line igr:bg-destructive-soft igr:p-3 igr:text-support igr:text-destructive">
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
export function TestSendDialog({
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
