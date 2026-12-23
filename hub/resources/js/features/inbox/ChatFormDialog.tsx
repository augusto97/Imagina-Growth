import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SegmentedControl } from '@/components/ui/segmented';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ChatFormKind, chatFormBody, FORM_KINDS, firstUsable, usable, useChatForms, useSendChatForm } from './chatForms';

export interface ChatFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    conversationId: string;
}

/**
 * «Formulario» (0.52.0): elegir qué mandar (agendar un servicio, cotizar con un cotizador o las preguntas para calificar)
 * y mandarlo como formulario de WhatsApp. El cliente lo llena sin salir del chat y la respuesta llega a la conversación.
 */
export function ChatFormDialog({ open, onOpenChange, conversationId }: ChatFormDialogProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useChatForms(workspace.id, conversationId, open);
    const send = useSendChatForm(workspace.id, conversationId);
    const [chosen, setKind] = useState<ChatFormKind | null>(null);
    const [picked, setSource] = useState<Record<string, string>>({});
    const [clientId] = useState(() => crypto.randomUUID());
    const data = options.data;
    const kind = chosen ?? firstUsable(data);
    const option = data?.kinds.find((k) => k.kind === kind);
    const sourceId = picked[kind] ?? option?.sources[0]?.id ?? '';
    const body = data?.blocked == null && usable(option) ? chatFormBody(kind, sourceId, `${clientId}-${kind}-${sourceId}`) : null;

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (!body) return;
        send.mutate(body, {
            onSuccess: (r) => {
                toast.success(r.status === 'deferred' ? t('inbox.forms.deferred') : t('inbox.forms.sent'));
                onOpenChange(false);
            },
            onError: (error) => toast.error(errorMessage(error, t)),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-md">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('inbox.forms.title')}</DialogTitle>
                        <DialogDescription>{t('inbox.forms.description')}</DialogDescription>
                    </DialogHeader>
                    {data?.blocked ? <Callout tone="warning">{t(`inbox.forms.blocked.${data.blocked}`)}</Callout> : null}
                    <SegmentedControl<ChatFormKind>
                        label={t('inbox.forms.kind')}
                        value={kind}
                        onChange={setKind}
                        options={FORM_KINDS.map((k) => ({ value: k, label: t(`inbox.forms.kinds.${k}`) }))}
                    />
                    <p className="igr:text-support igr:text-muted-foreground">{t(`inbox.forms.help.${kind}`)}</p>
                    {option?.reason ? (
                        <Callout tone="info">{t(`inbox.forms.reason.${option.reason}.${kind}`)}</Callout>
                    ) : option ? (
                        <div className="igr:space-y-1">
                            <Label htmlFor="chat-form-source">{t(`inbox.forms.source.${kind}`)}</Label>
                            <Select id="chat-form-source" value={sourceId} onChange={(e) => setSource((p) => ({ ...p, [kind]: e.target.value }))}>
                                {option.sources.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!body} loading={send.isPending || options.isLoading}>
                            {t('inbox.forms.send')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
