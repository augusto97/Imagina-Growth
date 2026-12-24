import type { RouteObject } from 'react-router';

/* Leads (M18): tablero, lista, indicadores y ajustes; «Escribirles uno por uno» desde una etapa (0.46.0). */
export const workspaceRoutes: RouteObject[] = [
    { path: 'leads', lazy: async () => ({ Component: (await import('./LeadsPage')).LeadsPage }) },
    { path: 'leads/uno-por-uno', lazy: async () => ({ Component: (await import('./StageOneByOnePage')).StageOneByOnePage }) },
    // «Traer mi embudo» de otro programa (0.92.0).
    { path: 'leads/importar', lazy: async () => ({ Component: (await import('./import/ImportStartPage')).ImportStartPage }) },
    { path: 'leads/importar/:importId', lazy: async () => ({ Component: (await import('./import/ImportRunPage')).ImportRunPage }) },
];
