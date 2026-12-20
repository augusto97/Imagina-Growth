import type { RouteObject } from 'react-router';

/* Ajustes → IA (0.70.0): lo que incluye la plataforma, la clave propia del negocio y el modelo de cada cosa. */
export const workspaceRoutes: RouteObject[] = [
    {
        path: 'ia',
        lazy: async () => ({
            Component: (await import('./AiSettingsPage')).AiSettingsPage,
        }),
    },
];
