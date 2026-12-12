import { Phone } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useDialer } from './dial';

// El diálogo se descarga al abrirlo: la cabecera del chat solo lleva el botón.
const CallDialog = lazy(() => import('./CallDialog'));

/**
 * «Llamar» en la cabecera del chat (0.36.0): solo con el interruptor de la plataforma, el permiso «Contestar llamadas» y
 * un número oficial con las llamadas activadas (`account.calls`); quien lo monta lo decide. Lo demás (permiso del
 * cliente, horario legal, costo) lo dice el diálogo.
 */
export function CallButton({ conversationId, name }: { conversationId: string; name: string | null }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const busy = useDialer((s) => s.busy);
    return (
        <>
            <Button size="icon" variant="ghost" onClick={() => setOpen(true)} aria-label={t('inbox.dial.open')} title={t('inbox.dial.open')} aria-haspopup="dialog">
                <Phone aria-hidden />
            </Button>
            {open ? (
                <Suspense fallback={null}>
                    <CallDialog conversationId={conversationId} name={name} talking={busy} onClose={() => setOpen(false)} />
                </Suspense>
            ) : null}
        </>
    );
}
