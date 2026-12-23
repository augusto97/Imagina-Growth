import { DoorClosed } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { nameMatches, useCloseWorkspace } from './closure';

/**
 * «Cerrar este negocio» en Tu negocio (0.34.0, revisión de módulos A14, modulos.md M01): solo el dueño
 * (`deleteWorkspace`). Pide escribir el nombre; al cerrarlo, todo lo automático se detiene y el equipo deja de entrar.
 */
export function CloseBusinessCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const [typed, setTyped] = useState('');
    const close = useCloseWorkspace(workspace.id);

    if (!workspace.abilities.includes('deleteWorkspace')) {
        return null;
    }

    const onOpenChange = (next: boolean) => {
        setOpen(next);
        if (!next) {
            setTyped('');
            close.reset();
        }
    };
    const error = isApiError(close.error) ? (close.error.fieldErrors.confirm_name ?? close.error.message) : null;

    return (
        <Card className="igr:border-destructive-line">
            {/* Zona de peligro al estilo de Vercel: qué pasa a la izquierda, el botón rojo a la derecha. */}
            <div className="igr:flex igr:flex-col igr:gap-4 igr:p-5 igr:sm:flex-row igr:sm:items-start igr:sm:justify-between igr:sm:px-6">
                <div className="igr:flex igr:min-w-0 igr:gap-3">
                    <IconTile icon={DoorClosed} tone="rose" size="sm" />
                    <div className="igr:min-w-0">
                        <h3 className="igr:text-body igr:font-semibold">{t('business.close.title')}</h3>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('business.close.description')}</p>
                        <ul className="igr:mt-3 igr:space-y-1.5 igr:text-caption igr:text-muted-foreground">
                            {(['stops', 'export', 'purge'] as const).map((k) => (
                                <li key={k} className="igr:flex igr:gap-2">
                                    <span aria-hidden className="igr:mt-1.5 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-destructive-icon" />
                                    {t(`business.close.${k}`)}
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
                <Button type="button" variant="destructive" className="igr:shrink-0 igr:self-start igr:max-sm:ml-10" onClick={() => setOpen(true)}>
                    {t('business.close.action')}
                </Button>
            </div>
            <ConfirmDialog
                open={open}
                onOpenChange={onOpenChange}
                tone="danger"
                title={t('business.close.confirmTitle', { name: workspace.name })}
                description={t('business.close.confirmDescription')}
                confirmLabel={t('business.close.confirm')}
                loading={close.isPending}
                confirmDisabled={!nameMatches(typed, workspace.name)}
                onConfirm={() =>
                    close.mutate(typed, {
                        onSuccess: () => toast.success(t('business.close.done')),
                    })
                }
            >
                <div className="igr:space-y-1.5">
                    <Label htmlFor="close-business-name">{t('business.close.typeName', { name: workspace.name })}</Label>
                    <Input id="close-business-name" autoComplete="off" value={typed} onChange={(e) => setTyped(e.target.value)} placeholder={workspace.name} />
                    <FieldError message={error ?? undefined} />
                </div>
            </ConfirmDialog>
        </Card>
    );
}
