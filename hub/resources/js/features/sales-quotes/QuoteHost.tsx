import { LoaderCircle } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { ROUTE_TEXTS } from '@/app/routeTexts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { loadPart } from '@/lib/deployRecovery';
import { loadTexts } from '@/lib/i18n';
import { ANYONE, DO_PARAM, NEW_PARAM, OPEN_PARAM, type QuoteTask, targetOf } from './open';

/** El editor y sus textos se bajan al abrir la primera cotización: el chat no los espera. */
const load = () => Promise.all([import('./QuoteSheet'), loadTexts(ROUTE_TEXTS['sales-quotes'] ?? [])]);
const LazySheet = lazy(() => loadPart(() => load().then(([m]) => ({ default: m.QuoteSheet }))));

/** Se abrió un menú con «Cotizar»: mientras la persona lo lee, el editor va bajando. Si no se puede, ya se verá al tocarlo. */
export const warmQuotes = (): void => void load().catch(() => undefined);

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
        <Suspense fallback={id !== null || target !== null || picking ? <Opening /> : null}>
            <LazySheet id={id} target={target} picking={picking} task={task !== null && TASKS.includes(task) ? (task as QuoteTask) : null} />
        </Suspense>
    );
}

/** Con una conexión lenta la primera vez tarda en bajar: el toque también tiene respuesta. Con una normal no alcanza a verse. */
function Opening() {
    const { t } = useTranslation();
    return (
        <p
            role="status"
            className="igr:pointer-events-none igr:fixed igr:top-1/2 igr:left-1/2 igr:z-50 igr:flex igr:-translate-1/2 igr:animate-[igr-overlay-in_0.15s_ease-out_0.4s_backwards] igr:items-center igr:gap-2 igr:rounded-full igr:border igr:bg-popover igr:px-4 igr:py-2.5 igr:text-support igr:font-medium igr:text-popover-foreground igr:shadow-lg"
        >
            <LoaderCircle className="igr:size-4 igr:animate-spin igr:text-primary igr:motion-reduce:animate-none" aria-hidden />
            {t('common.loading')}
        </p>
    );
}
