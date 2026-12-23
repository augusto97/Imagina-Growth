import type { RouteObject } from 'react-router';

/** Para las pruebas: las rutas de /w/:workspaceId de los módulos, una por pantalla (con sus parámetros, `sitios/:siteId`). */
export function workspacePaths(routes: readonly RouteObject[], prefix = ''): string[] {
    return routes.flatMap((r) => {
        const path = r.index ? prefix : [prefix, r.path ?? ''].filter((p) => p !== '').join('/');
        return [path, ...(r.children ? workspacePaths(r.children, path) : [])];
    });
}
