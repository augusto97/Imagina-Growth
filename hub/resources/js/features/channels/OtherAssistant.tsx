import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

/*
 * Otro asistente contesta un número de WhatsApp (0.87.0; hub: `OtherAssistant`), por ejemplo el agente de IA de Meta: los pasos para
 * recuperarlo y el botón que los abre, iguales en la tarjeta del número, Inicio, Conexiones, el chat, el mensaje que Meta no dejó salir
 * y la bienvenida. Van aparte de la tarjeta (`OtherAssistantCard`) para no traer los textos de los canales al Inicio.
 */

// Los pasos en Meta Business Suite: se descargan al abrirlos.
const OtherAssistantSteps = lazy(() => import('./dialogs/OtherAssistantSteps'));

/** Los pasos para que los chats vuelvan, abiertos con `open`. Desde aquí no se cambia nada: Meta solo lo deja hacer en su página. */
export function RecoverSteps({ open, onClose }: { open: boolean; onClose: () => void }) {
    return open ? (
        <Suspense fallback={null}>
            <OtherAssistantSteps onClose={onClose} />
        </Suspense>
    ) : null;
}

/** «Cómo recuperarlo»: el botón con los pasos. */
export function RecoverButton({ className }: { className?: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button size="sm" variant="outline" {...(className ? { className } : {})} onClick={() => setOpen(true)}>
                {t('otherAssistant.how')}
            </Button>
            <RecoverSteps open={open} onClose={() => setOpen(false)} />
        </>
    );
}
