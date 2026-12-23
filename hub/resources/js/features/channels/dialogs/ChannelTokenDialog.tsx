import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type ChannelAccount, useChangeChannelToken } from '../api';
import { fieldError } from '../shared';

/**
 * «Cambiar token» (0.77.0) de WhatsApp, Messenger o Instagram conectados a mano: el hub lo prueba con Meta antes de
 * guardarlo y, si no sirve, sigue el de antes. No hay que desconectar el canal ni se pierde nada.
 */
export default function ChannelTokenDialog({ account, onClose }: { account: Pick<ChannelAccount, 'id' | 'provider' | 'display_name'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useChangeChannelToken(workspace.id);
    const [token, setToken] = useState('');
    const error = fieldError(save.error, 'access_token') ?? (isApiError(save.error) ? save.error.message : undefined);

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        save.mutate(
            { id: account.id, access_token: token.trim() },
            {
                onSuccess: (r) => {
                    if (r.warning) toast.error(t('channels.changeToken.savedProblem'), r.warning);
                    else toast.success(t('channels.changeToken.saved'));
                    onClose();
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('channels.changeToken.title', { name: account.display_name })}</DialogTitle>
                    <DialogDescription>{t('channels.changeToken.description')}</DialogDescription>
                </DialogHeader>
                <form id="igr-channel-token-form" onSubmit={submit} className="igr:space-y-1.5">
                    <Label htmlFor="channel-token">{t('channels.changeToken.label')}</Label>
                    <Input
                        id="channel-token"
                        type="password"
                        autoComplete="off"
                        required
                        minLength={20}
                        maxLength={1000}
                        value={token}
                        onChange={(e) => setToken(e.target.value)}
                        aria-describedby="channel-token-help"
                    />
                    <FieldError message={error} />
                    <p id="channel-token-help" className="igr:text-caption igr:text-muted-foreground">
                        {t(account.provider === 'meta_cloud' ? 'channels.changeToken.helpWhatsApp' : 'channels.changeToken.helpPage')}
                    </p>
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form="igr-channel-token-form" loading={save.isPending}>
                        {t('channels.changeToken.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
