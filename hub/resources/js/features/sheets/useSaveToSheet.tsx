import { Sheet as SheetIcon } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { lazyDialog } from '@/features/inbox/lazyDialog';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import type { SaveTarget } from './exports';
import type { SaveToSheetProps } from './SaveToSheetDialog';

const SaveToSheetDialog = lazyDialog<SaveToSheetProps>(() => import('./SaveToSheetDialog').then((m) => m.SaveToSheetDialog));

/** Solo a quien administra el negocio (la hoja lleva a todos sus clientes) y si la plataforma ya puede conectar cuentas de Google. */
export function useCanSaveToSheet(): boolean {
    const { workspace } = useWorkspace();
    return useCan('manageWorkspace') && workspace.connections?.sheets === true;
}

/**
 * «Guardar en una hoja» junto a la descarga de una lista (0.90.0), con lo de esa lista ya elegido. Entrega la opción para el menú que la
 * pantalla ya tiene (`item`), un botón para una cabecera, que en el celular se recoge en «Más» (`button`), o el botón siempre completo
 * (`wide`), y el asistente (`dialog`), que va en la página y no dentro del menú. A quien no puede, nada. `size` es el de los botones que
 * tenga al lado.
 */
export function useSaveToSheet(target: SaveTarget, size: 'sm' | 'md' = 'sm'): { item: ReactNode; button: ReactNode; wide: ReactNode; dialog: ReactNode } {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const [open, setOpen] = useState(false);
    if (!useCanSaveToSheet()) return { item: null, button: null, wide: null, dialog: null };
    const label = (
        <>
            <SheetIcon aria-hidden />
            {t('sheets.save.open')}
        </>
    );
    const item = <DropdownMenuItem onSelect={() => setOpen(true)}>{label}</DropdownMenuItem>;
    const wide = (
        <Button type="button" variant="outline" size={size} onClick={() => setOpen(true)} aria-haspopup="dialog">
            {label}
        </Button>
    );
    return {
        item,
        wide,
        button: phone ? (
            <MoreMenu label={t('sheets.save.more')} size="sm">
                {item}
            </MoreMenu>
        ) : (
            wide
        ),
        dialog: <SaveToSheetDialog open={open} onOpenChange={setOpen} target={target} />,
    };
}
