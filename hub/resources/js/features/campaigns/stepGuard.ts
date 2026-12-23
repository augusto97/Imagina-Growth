import { type RefObject, useImperativeHandle } from 'react';
import { useTranslation } from 'react-i18next';
import { isEditConflict } from '@/components/ui/edit-conflict';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { toast } from '@/stores/toast';

/*
 * Lo que un paso del asistente tiene sin guardar (0.84.0, M8). Cada paso lo registra y el asistente lo guarda antes de
 * moverse: la barra de pasos, «Atrás» y «Cambiar» ya no borran lo elegido. Al salir del asistente, pregunta (`useUnsaved`).
 */
export interface StepGuard {
    dirty: boolean;
    /** Lo guarda. `false`: falta algo o el hub no lo recibió, y el paso ya lo dijo. */
    save: () => Promise<boolean>;
}

export type StepGuardRef = RefObject<StepGuard | null>;

/** `save` devuelve `false` si falta algo (el paso lo muestra) y lanza si el hub no lo recibe (se avisa aquí). */
export function useStepGuard(ref: StepGuardRef, { dirty, save }: StepGuard): void {
    const { t } = useTranslation();
    const run = async () => {
        try {
            return await save();
        } catch (error) {
            // Si otra pestaña guardó otro texto, el editor ya pregunta qué hacer.
            if (!isEditConflict(error)) toast.error(errorMessage(error, t));
            return false;
        }
    };
    useImperativeHandle(ref, () => ({ dirty, save: run }));
    useUnsaved(dirty, run, { within: ['paso'] });
}
