import type { RouteObject } from 'react-router';
import { loadPart } from '@/lib/deployRecovery';
import { withTexts } from '@/lib/i18n';
import { ROUTE_TEXTS } from './routeTexts';

/*
 * Cada módulo registra sus pantallas dentro de /w/:workspaceId en
 * features/<módulo>/routes.tsx exportando `workspaceRoutes`. Así los módulos
 * no editan router.tsx ni se pisan entre sí. Cada pantalla perezosa espera,
 * junto con su chunk, los textos que usa su carpeta (app/routeTexts.ts).
 */
const found = import.meta.glob<RouteObject[]>('../features/*/routes.tsx', { eager: true, import: 'workspaceRoutes' });

/**
 * Las rutas de una carpeta con sus textos: `lazy` espera la pantalla y sus módulos de textos a la vez. Si no llegan porque no
 * hay conexión, la pantalla anterior se queda y esta se abre sola cuando vuelve (`lib/deployRecovery.ts`, 0.84.0).
 */
export function withFeatureTexts(feature: string, routes: readonly RouteObject[]): RouteObject[] {
    return routes.map((route) => {
        if (typeof route.lazy !== 'function') return route;
        const once = withTexts(ROUTE_TEXTS[feature] ?? [], route.lazy);
        return { ...route, lazy: Object.assign(() => loadPart(once), { once }) };
    });
}

export const moduleWorkspaceRoutes: RouteObject[] = Object.keys(found)
    .sort()
    .flatMap((path) => withFeatureTexts(/features\/([^/]+)\/routes\.tsx$/.exec(path)?.[1] ?? '', found[path] ?? []));
