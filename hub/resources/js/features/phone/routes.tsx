import type { RouteObject } from 'react-router';

/* «App en el celular» (0.85.0): instalar la app y activar las notificaciones. `/celular` es su dirección corta (`app/router.tsx`). */
export const workspaceRoutes: RouteObject[] = [
    {
        path: 'celular',
        lazy: async () => ({
            Component: (await import('./PhonePage')).PhonePage,
        }),
    },
];
