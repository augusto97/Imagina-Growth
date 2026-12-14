import type { RouteObject } from 'react-router';

/* «Consumo» (0.40.0): IA, mensajes y llamadas del mes. */
export const workspaceRoutes: RouteObject[] = [
    {
        path: 'consumo',
        lazy: async () => ({
            Component: (await import('./ConsumptionPage')).ConsumptionPage,
        }),
    },
];
