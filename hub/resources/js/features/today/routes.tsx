import type { RouteObject } from 'react-router';

/* «Hoy», el asistente del vendedor (M18): a quién escribirle hoy y qué decirle. */
export const workspaceRoutes: RouteObject[] = [
    { path: 'hoy', lazy: async () => ({ Component: (await import('./TodayPage')).TodayPage }) },
    // «Hoy» de la tienda (0.27.0, K4): próxima compra vencida y VIP en riesgo, con la lista de «Escribirles uno por uno».
    { path: 'hoy/tienda', lazy: async () => ({ Component: (await import('./TodayStorePage')).TodayStorePage }) },
];
