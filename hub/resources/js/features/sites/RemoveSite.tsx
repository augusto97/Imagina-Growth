import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { keys, wsPath } from '@/api/queries';
import type { Site } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { api } from '@/lib/api';
import { toast } from '@/stores/toast';

type Props = { workspaceId: string; site: Pick<Site, 'id' | 'host'>; onRemoved?: () => void };

/** Confirmar antes de eliminar un sitio (0.79.0): sale de las listas y sus datos se quedan. */
export function RemoveSiteDialog({ workspaceId, site, onRemoved, open, onOpenChange }: Props & { open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const remove = useMutation({
        mutationFn: () => api.delete(`${wsPath(workspaceId)}/sites/${site.id}`),
        onSuccess: () => {
            toast.success(t('sites.actions.removed'), t('sites.actions.removedHelp'));
            onOpenChange(false);
            onRemoved?.();
            void qc.invalidateQueries({ queryKey: keys.sites(workspaceId) });
        },
        onError: () => toast.error(t('errors.generic')),
    });
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('sites.actions.removeTitle', { host: site.host })}</DialogTitle>
                    <DialogDescription>{t('sites.actions.removeDescription')}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant="destructive" loading={remove.isPending} onClick={() => remove.mutate()}>
                        {t('sites.actions.remove')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function RemoveSiteButton(props: Props) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                <Trash2 aria-hidden />
                {t('sites.actions.remove')}
            </Button>
            <RemoveSiteDialog {...props} open={open} onOpenChange={setOpen} />
        </>
    );
}
