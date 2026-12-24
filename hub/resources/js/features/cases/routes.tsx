import type { RouteObject } from 'react-router';

/* Casos (0.91.0): la lista, con el caso abierto a un lado (`?caso=`), y sus ajustes. */
export const workspaceRoutes: RouteObject[] = [
    { path: 'casos', lazy: async () => ({ Component: (await import('./CasesPage')).CasesPage }) },
    {
        // Cómo se atienden y la página pública: dos direcciones de la misma pantalla, que no se vuelve a montar al pasar de una a otra.
        lazy: async () => ({ Component: (await import('./CaseSettingsPage')).CaseSettingsPage }),
        children: [{ path: 'casos/ajustes' }, { path: 'casos/formulario' }],
    },
];
