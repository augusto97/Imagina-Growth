import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * Otra persona (u otra pestaña) guardó lo mismo que se está cambiando (0.77.0): se pregunta con cuál se queda en lugar de
 * pisarlo en silencio. `fields`, los nombres de lo que choca; null, cerrado. `whole`: se guarda
 * completo (un procedimiento, un agente), así que dejar lo otro descarta lo que no se ha guardado.
 */
export function ConflictDialog({
    fields,
    whole = false,
    saving,
    onClose,
    onKeepMine,
    onTakeTheirs,
}: {
    fields: string[] | null;
    whole?: boolean;
    saving: boolean;
    onClose: () => void;
    onKeepMine: () => void;
    onTakeTheirs: () => void;
}) {
    const { t } = useTranslation();
    return (
        <Dialog open={fields !== null} onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent role="alertdialog" className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('agent.publish.conflict.title')}</DialogTitle>
                    <DialogDescription>{t('agent.publish.conflict.body', { fields: [...new Set(fields ?? [])].join(', ') })}</DialogDescription>
                </DialogHeader>
                <p className="igr:text-support igr:text-muted-foreground">{t(whole ? 'agent.publish.conflict.helpWhole' : 'agent.publish.conflict.help')}</p>
                <DialogFooter className="igr:flex-wrap">
                    <Button type="button" variant="outline" autoFocus onClick={onTakeTheirs}>
                        {t('agent.publish.conflict.theirs')}
                    </Button>
                    <Button type="button" onClick={onKeepMine} loading={saving}>
                        {t('agent.publish.conflict.mine')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
