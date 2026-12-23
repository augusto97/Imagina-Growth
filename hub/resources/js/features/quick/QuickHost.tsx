import { lazy, Suspense } from 'react';
import { useLocation } from 'react-router';
import { ROUTE_TEXTS } from '@/app/routeTexts';
import { loadPart } from '@/lib/deployRecovery';
import { loadTexts } from '@/lib/i18n';
import { useQuick } from './model';

/** Los diálogos y sus textos se bajan la primera vez que se usan: no pesan en el arranque. */
const LazyDialogs = lazy(() => loadPart(() => Promise.all([import('./QuickDialogs'), loadTexts(ROUTE_TEXTS.quick ?? [])]).then(([m]) => ({ default: m.QuickDialogs }))));

/** Lo que se crea encima de la pantalla abierta (`useQuick`), dentro de `WorkspaceLayout`. */
export function QuickHost() {
    const { what, at, close } = useQuick();
    const { pathname } = useLocation();
    if (what === null || at !== pathname) return null;
    return (
        <Suspense fallback={null}>
            <LazyDialogs key={what} what={what} onClose={close} />
        </Suspense>
    );
}
