import type { MetaAdsCode, MetaAssets } from './api';

/** Lo que la pantalla de Meta avisa arriba de cada parte (0.52.1). */
export interface MetaHints {
    /** El mensaje de Meta si no entregó las cuentas publicitarias (las páginas igual se muestran). */
    ads: string | null;
    /** Por qué (0.59.2): sin el permiso, sin cuenta elegida o Meta los negó; null si no hubo problema. */
    adsCode: MetaAdsCode | null;
    /** El mensaje de Meta si no entregó ninguna página. */
    pages: string | null;
    /** Permisos que le faltan a la conexión, por canal de la bandeja. */
    missing: { messenger: string[]; instagram: string[] };
    /** Hay algo que se arregla volviendo a conectar Meta. */
    reconnect: boolean;
    /** Hay páginas, ninguna con una cuenta profesional de Instagram vinculada y no faltan permisos de Instagram. */
    noInstagram: boolean;
}

export function metaHints(data: MetaAssets): MetaHints {
    const problem = (part: 'pages') => data.problems?.find((p) => p.part === part)?.message ?? null;
    const missing = { messenger: data.missing?.messenger ?? [], instagram: data.missing?.instagram ?? [] };
    const pages = problem('pages');
    const ads = data.problems?.find((p) => p.part === 'ads');
    return {
        ads: ads?.message ?? null,
        // Un hub anterior no manda el código: lo que dijo Meta.
        adsCode: ads ? (ads.code ?? 'ads_access') : null,
        pages,
        missing,
        reconnect: pages !== null || missing.messenger.length > 0 || (data.pages.length > 0 && missing.instagram.length > 0),
        noInstagram: data.pages.length > 0 && missing.instagram.length === 0 && data.pages.every((p) => p.instagram === null),
    };
}

