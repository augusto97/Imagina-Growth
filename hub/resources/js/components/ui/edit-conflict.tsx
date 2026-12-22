import { useTranslation } from 'react-i18next';
import { isApiError } from '@/lib/api';
import { Button } from './button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from './dialog';

/** El hub no guardó porque lo que se edita cambió después de abrir la pantalla (`EditRevision`). */
export function isEditConflict(error: unknown): boolean {
    return isApiError(error, 'validation') && error.fieldErrors.revision !== undefined;
}

/**
 * Dos pestañas, o dos personas, con lo mismo abierto (0.78.0): en vez de guardar encima en silencio, la persona decide si
 * ve lo que hay ahora (y pierde lo suyo) o guarda lo suyo encima.
 */
export function EditConflictDialog({ open, loading = false, onReload, onOverwrite, onClose }: { open: boolean; loading?: boolean; onReload: () => void; onOverwrite: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent role="alertdialog" className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('ui.conflict.title')}</DialogTitle>
                    <DialogDescription>{t('ui.conflict.help')}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" variant="outline" disabled={loading} onClick={onOverwrite}>
                        {t('ui.conflict.overwrite')}
                    </Button>
                    <Button type="button" loading={loading} onClick={onReload}>
                        {t('ui.conflict.reload')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
