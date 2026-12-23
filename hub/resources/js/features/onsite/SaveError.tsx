import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { errorMessage } from '@/features/contacts/errors';

/**
 * Lo que impidió guardar o activar (0.84.0). El botón está arriba y el aviso aparece aparte: se anuncia con el lector de
 * pantalla y recibe el foco, para que quien usa el teclado o el celular lo vea sin buscarlo.
 */
export function SaveError({ error }: { error: unknown }) {
    const { t } = useTranslation();
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (error) box.current?.focus();
    }, [error]);
    if (!error) return null;
    return (
        <div ref={box} tabIndex={-1} className="igr:mb-3 igr:rounded-xl igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
            <Callout tone="danger">
                <span className="igr:text-foreground">{errorMessage(error, t)}</span>
            </Callout>
        </div>
    );
}
