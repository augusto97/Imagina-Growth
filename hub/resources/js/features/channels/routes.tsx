import type { RouteObject } from 'react-router';

/**
 * Canales (M07): las cuentas viven ahora en Conexiones (rediseño v2 §3) y `canales?tab=…` lleva a la tarjeta del canal
 * (la supresión, a Privacidad y consentimiento). Las plantillas de WhatsApp están en Plantillas desde la 0.28.0: la
 * ruta de antes lleva allí.
 */
export const workspaceRoutes: RouteObject[] = [
    { path: 'canales', lazy: async () => ({ Component: (await import('@/features/connections/redirects')).ChannelsRedirect }) },
    { path: 'canales/plantillas-whatsapp', lazy: async () => ({ Component: (await import('@/features/templates/WaTemplatesRedirect')).WaTemplatesRedirect }) },
];
