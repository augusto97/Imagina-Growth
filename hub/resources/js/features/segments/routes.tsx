import type { RouteObject } from 'react-router';

/** Segmentos (M04): lista con carpetas, constructor visual, detalle con miembros y exportación, y escribirles uno por uno. */
export const workspaceRoutes: RouteObject[] = [
    { path: 'segmentos', lazy: async () => ({ Component: (await import('./SegmentsPage')).SegmentsPage }) },
    { path: 'segmentos/nuevo', lazy: async () => ({ Component: (await import('./SegmentBuilderPage')).SegmentBuilderPage }) },
    { path: 'segmentos/:segmentId', lazy: async () => ({ Component: (await import('./SegmentDetailPage')).SegmentDetailPage }) },
    { path: 'segmentos/:segmentId/editar', lazy: async () => ({ Component: (await import('./SegmentBuilderPage')).SegmentBuilderPage }) },
    // «Escribirles uno por uno» desde un grupo (0.27.0, K4).
    { path: 'segmentos/:segmentId/uno-por-uno', lazy: async () => ({ Component: (await import('./OneByOnePage')).OneByOnePage }) },
];
