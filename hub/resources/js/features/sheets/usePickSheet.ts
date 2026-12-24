import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { api } from '@/lib/api';
import { toast } from '@/stores/toast';
import { sheetMessage, sheetsRoot } from './api';
import { openPicker, type PickedFile, type PickerAccess, PickerBlocked } from './picker';

/** «Elegir una de tu Google» (0.90.0): abre la ventana de Google y entrega la hoja elegida, o nada si la cerró o no se pudo abrir (y dice por qué). */
export function usePickSheet(ws: string): { pick: () => Promise<PickedFile | null>; picking: boolean } {
    const { t } = useTranslation();
    const [picking, setPicking] = useState(false);
    const pick = async () => {
        setPicking(true);
        try {
            return await openPicker(await api.post<PickerAccess>(`${sheetsRoot(ws)}/picker`), t('sheets.picker.title'));
        } catch (error) {
            toast.error(t('sheets.picker.failed'), error instanceof PickerBlocked ? t('sheets.picker.blocked') : sheetMessage(error));
            return null;
        } finally {
            setPicking(false);
        }
    };
    return { pick, picking };
}
