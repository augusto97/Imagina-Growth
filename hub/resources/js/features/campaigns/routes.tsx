import type { RouteObject } from 'react-router';

/**
 * Campañas (M10): lista y calendario comercial, `campanas/nueva` (nombre y canal, 0.61.0), asistente de 4 pasos y
 * reporte. `nueva` va antes que `:campaignId`: antes caía en el reporte de una campaña inexistente.
 */
export const workspaceRoutes: RouteObject[] = [
    { path: 'campanas', lazy: async () => ({ Component: (await import('./CampaignsPage')).CampaignsPage }) },
    { path: 'campanas/nueva', lazy: async () => ({ Component: (await import('./NewCampaignPage')).NewCampaignPage }) },
    { path: 'campanas/:campaignId', lazy: async () => ({ Component: (await import('./CampaignDetailPage')).CampaignDetailPage }) },
    { path: 'campanas/:campaignId/editar', lazy: async () => ({ Component: (await import('./CampaignWizardPage')).CampaignWizardPage }) },
];
