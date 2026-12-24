import { lazy, Suspense, useState } from 'react';
import { useSearchParams } from 'react-router';
import { ROUTE_TEXTS } from '@/app/routeTexts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { loadPart } from '@/lib/deployRecovery';
import { loadTexts } from '@/lib/i18n';
import { ANYONE, DO_PARAM, NEW_PARAM, OPEN_PARAM, type QuoteTask, targetOf } from './open';

/** El editor y sus textos se bajan al abrir la primera cotización: el chat no los espera. */
const LazySheet = lazy(() => loadPart(() => Promise.all([import('./QuoteSheet'), loadTexts(ROUTE_TEXTS['sales-quotes'] ?? [])]).then(([m]) => ({ default: m.QuoteSheet }))));

const TASKS: readonly string[] = ['enviar', 'recordar', 'cobrar', 'pago', 'renovar'] satisfies QuoteTask[];

/**
 * Dentro de `WorkspaceLayout`: la hoja de las cotizaciones, encima de cualquier pantalla (0.92.0). Lo que muestra lo dice la dirección (`open.ts`):
 * es lo mismo si se tocó en el chat, en un lead, en un aviso o en la lista, y «Atrás» la cierra. Se monta la primera vez que hace falta.
 */
export function QuoteHost() {
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const mine = workspace.abilities.includes('useLeads');
    const id = mine ? params.get(OPEN_PARAM) : null;
    const target = mine && id === null ? targetOf(params.get(NEW_PARAM)) : null;
    const picking = mine && id === null && params.get(NEW_PARAM) === ANYONE;
    const task = params.get(DO_PARAM);
    const [mounted, setMounted] = useState(false);
    if ((id !== null || target !== null || picking) && !mounted) setMounted(true);
    if (!mounted) return null;
    return (
        <Suspense fallback={null}>
            <LazySheet id={id} target={target} picking={picking} task={task !== null && TASKS.includes(task) ? (task as QuoteTask) : null} />
        </Suspense>
    );
}
