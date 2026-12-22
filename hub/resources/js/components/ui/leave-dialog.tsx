import { useTranslation } from 'react-i18next';
import { Button } from './button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from './dialog';

/** Salir con cambios sin guardar: guardar y salir, salir sin guardar o seguir editando (0.78.0). */
export function LeaveDialog({ open, saving = false, onSave, onLeave, onStay }: { open: boolean; saving?: boolean; onSave: () => void; onLeave: () => void; onStay: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onStay()}>
            <DialogContent role="alertdialog" className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('ui.leave.title')}</DialogTitle>
                    <DialogDescription>{t('ui.leave.help')}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onStay}>
                        {t('ui.leave.stay')}
                    </Button>
                    <Button type="button" variant="outline" disabled={saving} onClick={onLeave}>
                        {t('ui.leave.discard')}
                    </Button>
                    <Button type="button" loading={saving} onClick={onSave}>
                        {t('ui.leave.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
