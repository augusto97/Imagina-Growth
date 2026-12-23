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
import { type ChannelAccount, useUpdateChannel } from '../api';
import { fieldError } from '../shared';

/** «Cambiar nombre» (0.78.0): cómo ve el equipo este canal en la bandeja, los filtros y el reparto. El cliente no lo ve. */
export default function RenameChannelDialog({ account, onClose }: { account: Pick<ChannelAccount, 'id' | 'display_name'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useUpdateChannel(workspace.id);
    const [name, setName] = useState(account.display_name);
    const clean = name.trim();
    const error = fieldError(save.error, 'display_name') ?? (isApiError(save.error) ? save.error.message : undefined);

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        save.mutate(
            { id: account.id, display_name: clean },
            {
                onSuccess: () => {
                    toast.success(t('channels.rename.saved'));
                    onClose();
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('channels.rename.title')}</DialogTitle>
                    <DialogDescription>{t('channels.rename.description')}</DialogDescription>
                </DialogHeader>
                <form id="igr-channel-name-form" onSubmit={submit} className="igr:space-y-1.5">
                    <Label htmlFor="channel-name">{t('channels.rename.label')}</Label>
                    <Input id="channel-name" required maxLength={120} value={name} placeholder={t('channels.rename.placeholder')} onChange={(e) => setName(e.target.value)} />
                    <FieldError message={error} />
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form="igr-channel-name-form" disabled={clean === '' || clean === account.display_name} loading={save.isPending}>
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
