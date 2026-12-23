import { useTranslation } from 'react-i18next';
import { Button } from './button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from './dialog';

/**
 * Salir con cambios sin guardar: guardar y salir, salir sin guardar o seguir editando (0.78.0). Las pantallas no lo usan a mano:
 * anotan lo que tienen con `useUnsaved` (0.84.0). Sin `onSave` (falta corregir algo) solo ofrece las otras dos.
 */
export function LeaveDialog({ open, saving = false, onSave, onLeave, onStay }: { open: boolean; saving?: boolean; onSave?: () => void; onLeave: () => void; onStay: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onStay()}>
            <DialogContent role="alertdialog" className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('ui.leave.title')}</DialogTitle>
                    <DialogDescription>{t('ui.leave.help')}</DialogDescription>
                </DialogHeader>
                {/* En el celular las tres no caben en una fila: una debajo de otra, la principal arriba. */}
                <DialogFooter className="igr:max-sm:flex-col-reverse igr:max-sm:items-stretch">
                    <Button type="button" variant="ghost" onClick={onStay}>
                        {t('ui.leave.stay')}
                    </Button>
                    <Button type="button" variant="outline" disabled={saving} onClick={onLeave}>
                        {t('ui.leave.discard')}
                    </Button>
                    {onSave ? (
                        <Button type="button" loading={saving} onClick={onSave}>
                            {t('ui.leave.save')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
