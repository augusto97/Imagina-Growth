import type { RouteObject } from 'react-router';

/* «Llevar a mis clientes» (M22, 0.94.0): una plantilla o un kit de la agencia, qué cambia en cada cliente y cómo va lo que ya se llevó. */
export const workspaceRoutes: RouteObject[] = [
    {
        path: 'agencia/plantillas/:templateId',
        lazy: async () => ({ Component: (await import('./RolloutPage')).RolloutPage }),
    },
];
