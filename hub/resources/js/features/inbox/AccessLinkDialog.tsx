import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { shortName } from './chatActions';
import type { ConversationDetail } from './types';

/**
 * «Enviar su enlace para agendar» (0.79.0, acciones-chat-citas-pago.md §5.3): sale por este chat. Si no pudo salir, el
 * enlace queda a la vista para copiarlo: solo se muestra esta vez.
 */
export function AccessLinkDialog({ c, open, onOpenChange }: { c: ConversationDetail; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { accessLink } = useChatTaskActions(workspace.id, c.id);
    const contact = c.contact?.id;
    const toCopy = accessLink.data?.sent_via === null ? accessLink.data.url : null;
    const change = (next: boolean) => {
        if (!next) accessLink.reset();
        onOpenChange(next);
    };
    const send = () => {
        if (contact === undefined) return;
        accessLink.mutate(contact, {
            onSuccess: (link) => {
                if (link.sent_via === null) return;
                toast.success(t('chatActions.link.sent'));
                change(false);
            },
        });
    };
    return (
        <Dialog open={open} onOpenChange={change}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('chatActions.link.title')}</DialogTitle>
                    <DialogDescription>{t('chatActions.link.description', { name: shortName(c.contact?.name) ?? t('chatActions.somePerson') })}</DialogDescription>
                </DialogHeader>
                {toCopy !== null ? (
                    <div className="igr:space-y-3">
                        <Callout tone="warning">{t('chatActions.link.copy')}</Callout>
                        <div className="igr:flex igr:items-center igr:gap-2">
                            <Input readOnly value={toCopy} aria-label={t('chatActions.link.label')} className="igr:font-mono igr:text-caption" />
                            <CopyButton value={toCopy} label={t('chatActions.link.copyButton')} />
                        </div>
                    </div>
                ) : (
                    <>
                        {accessLink.isError ? <Callout tone="danger">{errorMessage(accessLink.error, t)}</Callout> : null}
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={() => change(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="button" loading={accessLink.isPending} disabled={contact === undefined} onClick={send}>
                                {t('chatActions.link.send')}
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
