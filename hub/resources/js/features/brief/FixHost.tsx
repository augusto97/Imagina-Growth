import { lazy, Suspense, useState } from 'react';
import { useSearchParams } from 'react-router';
import { ROUTE_TEXTS } from '@/app/routeTexts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { loadTexts } from '@/lib/i18n';

/** La hoja y sus textos se bajan al abrir el primer arreglo (o al pasar el puntero por su botón): el Inicio no los espera. */
const loadSheet = () => Promise.all([import('./FixSheet'), loadTexts(ROUTE_TEXTS.brief ?? [])]).then(([m]) => ({ default: m.FixSheet }));
const LazySheet = lazy(loadSheet);

export function preloadFixSheet(): void {
    void loadSheet();
}

/**
 * Dentro de `WorkspaceLayout`: abre el arreglo del punto que diga la dirección (`?punto=…`, 0.89.0). Es lo mismo si se tocó en el Inicio, en
 * el resumen de la mañana, en la campana o en «Pregúntale a la IA», y «Atrás» la cierra. Se monta la primera vez que hace falta y queda montada
 * para cerrarse con su animación.
 */
export function FixHost() {
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const key = workspace.abilities.includes('viewDashboards') ? params.get('punto') : null;
    const [mounted, setMounted] = useState(false);
    if (key && !mounted) setMounted(true);

    if (!mounted) return null;
    return (
        <Suspense fallback={null}>
            <LazySheet pointKey={key === '' ? null : key} />
        </Suspense>
    );
}
