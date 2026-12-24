import { lazy, Suspense } from 'react';
import { ROUTE_TEXTS } from '@/app/routeTexts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { loadTexts } from '@/lib/i18n';
import { useOutcome } from './store';

/** La ventana y sus textos se bajan con la primera pregunta. */
const LazyWindow = lazy(() => Promise.all([import('./OutcomeWindow'), loadTexts(ROUTE_TEXTS.outcome ?? [])]).then(([m]) => ({ default: m.OutcomeWindow })));

/** Dentro de `WorkspaceLayout`: «¿Cómo te fue?» al terminar una tarea en «Hoy» o una llamada de WhatsApp (0.92.0). La siguiente reemplaza a la anterior. */
export function OutcomeHost() {
    const { workspace } = useWorkspace();
    const open = useOutcome((s) => s.open);
    const said = useOutcome((s) => s.said);
    return (
        <>
            {/* Siempre está: el lector de pantalla solo dice lo que cambia en algo que ya conocía. */}
            <p role="status" className="igr:sr-only">
                {said}
            </p>
            {open !== null && open.ws === workspace.id ? (
                <Suspense fallback={null}>
                    <LazyWindow key={open.ask.key} ask={open.ask} side={open.side} />
                </Suspense>
            ) : null}
        </>
    );
}
