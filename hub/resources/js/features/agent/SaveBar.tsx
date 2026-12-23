import { useEffect, useRef } from 'react';
import { SaveBar as SharedSaveBar } from '@/components/SaveBar';

/**
 * La barra de guardar del estudio (0.84.0): la compartida, que además no tapa lo que se está escribiendo. Quien la usa la pinta solo
 * con cambios, de última en el contenedor de lo que se edita.
 */
export function SaveBar({
    text,
    label,
    saving,
    blocked = false,
    onSave,
    onDiscard,
    raised = false,
}: {
    /** Lo que hay que saber además de que falta guardar («se aplica al guardar», de qué agente es). */
    text?: string;
    label: string;
    saving: boolean;
    /** Hay algo por corregir: no se puede guardar. */
    blocked?: boolean;
    onSave: () => void;
    onDiscard: () => void;
    /** Hay otra barra de guardar a la vista debajo: esta sube para no taparla. */
    raised?: boolean;
}) {
    const at = useRef<HTMLDivElement>(null);
    // Sale con la primera letra: si tapa el campo donde se escribe, lo sube (el campo pone su `scroll-mb`).
    useEffect(() => {
        const bar = at.current?.firstElementChild;
        const field = document.activeElement;
        if (bar && field instanceof HTMLTextAreaElement && field.getBoundingClientRect().bottom > bar.getBoundingClientRect().top) {
            field.scrollIntoView({ block: 'nearest' });
        }
    }, []);
    return (
        // Sin caja propia: la barra se pega al fondo de quien la contiene.
        <div ref={at} className="igr:contents">
            <SharedSaveBar
                dirty
                saving={saving}
                disabled={blocked}
                onSave={onSave}
                onDiscard={onDiscard}
                saveLabel={label}
                hint={text}
                className={raised ? 'igr:bottom-20 igr:max-sm:bottom-32' : undefined}
            />
        </div>
    );
}
