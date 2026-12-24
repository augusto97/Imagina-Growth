import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { newClientId } from './lib';
import { FirstMessage, StartGate } from './StartParts';
import type { ConversationDetail } from './types';

/**
 * «Comprobar quién es» desde «Acciones» (0.90.0, docs/diseno/conexiones-abiertas.md §6): le llega un mensaje de quien atiende y la tarjeta
 * en el chat de la web. Cuando escribe el código, el chat queda a su nombre y a quien lo pidió le llega un aviso.
 */
export function IdentityDialog({ c, open, onOpenChange }: { c: ConversationDetail; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { identity } = useChatTaskActions(workspace.id, c.id);
    const change = (next: boolean) => {
        if (!next) identity.reset();
        onOpenChange(next);
    };
    const ask = () =>
        identity.mutate(newClientId(), {
            onSuccess: () => {
                toast.success(t('chatVerify.ask.sent'));
                change(false);
            },
        });
    return (
        <Dialog open={open} onOpenChange={change}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('chatVerify.ask.title')}</DialogTitle>
                    <DialogDescription>{t('chatVerify.ask.description')}</DialogDescription>
                </DialogHeader>
                <StartGate c={c} kind="identity">
                    {(data) => (
                        <div className="igr:space-y-4">
                            <FirstMessage text={data.identity?.preview} />
                            {identity.isError ? <Callout tone="danger">{errorMessage(identity.error, t)}</Callout> : null}
                            <DialogFooter>
                                <Button type="button" variant="ghost" onClick={() => change(false)}>
                                    {t('common.cancel')}
                                </Button>
                                <Button type="button" loading={identity.isPending} onClick={ask}>
                                    {t('chatVerify.ask.submit')}
                                </Button>
                            </DialogFooter>
                        </div>
                    )}
                </StartGate>
            </DialogContent>
        </Dialog>
    );
}
