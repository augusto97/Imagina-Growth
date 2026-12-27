import { useTranslation } from 'react-i18next';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { toast } from '@/stores/toast';
import { ConnectWeb } from './ConnectWeb';

/** «Conectar una web» en Conexiones. Se puede cerrar en cualquier paso: la web queda en la lista con lo que le falta. */
export function ConnectWebDialog({ workspaceId, open, onOpenChange, onNone }: { workspaceId: string; open: boolean; onOpenChange: (open: boolean) => void; onNone: () => void }) {
    const { t } = useTranslation();
    const close = () => onOpenChange(false);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('anyWeb.title')}</DialogTitle>
                    <DialogDescription>{t('anyWeb.description')}</DialogDescription>
                </DialogHeader>
                <ConnectWeb
                    workspaceId={workspaceId}
                    onLeave={close}
                    onNone={() => {
                        close();
                        onNone();
                    }}
                    onPlugin={() => {
                        toast.success(t('sites.connectedToast'));
                        close();
                    }}
                />
            </DialogContent>
        </Dialog>
    );
}
