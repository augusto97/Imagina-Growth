import type { MetaAssets } from './api';

/** Lo que la pantalla de Meta avisa arriba de cada parte (0.52.1). */
export interface MetaHints {
    /** El mensaje de Meta si no entregó las cuentas publicitarias (las páginas igual se muestran). */
    ads: string | null;
    /** El mensaje de Meta si no entregó ninguna página. */
    pages: string | null;
    /** Permisos que le faltan a la conexión, por canal de la bandeja. */
    missing: { messenger: string[]; instagram: string[] };
    /** Hay algo que se arregla volviendo a conectar Meta. */
    reconnect: boolean;
}

export function metaHints(data: MetaAssets): MetaHints {
    const problem = (part: 'ads' | 'pages') => data.problems?.find((p) => p.part === part)?.message ?? null;
    const missing = { messenger: data.missing?.messenger ?? [], instagram: data.missing?.instagram ?? [] };
    const pages = problem('pages');
    return {
        ads: problem('ads'),
        pages,
        missing,
        reconnect: pages !== null || missing.messenger.length > 0 || (data.pages.length > 0 && missing.instagram.length > 0),
    };
}

