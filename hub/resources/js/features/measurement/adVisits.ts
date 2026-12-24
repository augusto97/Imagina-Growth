import type { Platform } from './api';
import type { AdVisitsCampaign, AdVisitsReport, AdVisitsResponse, AdVisitsRow, CostWhy, VisitsFix } from './adVisitsApi';

/*
 * Lógica pura de «Del anuncio a la venta» con citas (0.94.0; probada en adVisits.test.tsx). Las cifras llegan hechas del hub: aquí solo se
 * decide qué mostrar y qué decir cuando no se puede saber cuánto costó cada una.
 */

export const NETWORKS: Record<Platform, string> = { meta: 'Meta', google: 'Google Ads', tiktok: 'TikTok', linkedin: 'LinkedIn' };

/** Lo que se le pone al enlace de un anuncio para saber de qué campaña vino la visita. Cada red cambia lo de las llaves por el número de la campaña. */
export const TAGS: Record<Platform, string> = {
    meta: 'utm_source=facebook&utm_medium=cpc&utm_campaign={{campaign.id}}',
    google: 'utm_source=google&utm_medium=cpc&utm_campaign={campaignid}',
    tiktok: 'utm_source=tiktok&utm_medium=cpc&utm_campaign=__CAMPAIGN_ID__',
    linkedin: 'utm_source=linkedin&utm_medium=cpc&utm_campaign={{CAMPAIGN_ID}}',
};

/** Por qué una fila no dice cuánto costó cada cita; `few`: todavía son muy pocas. null: sí lo dice. */
export function costWhy(row: Pick<AdVisitsRow, 'why' | 'cost_per_visit' | 'visits'>): CostWhy | 'few' | null {
    if (row.why !== null) return row.why;
    return row.cost_per_visit === null && row.visits > 0 ? 'few' : null;
}

/**
 * Los anuncios que dicen algo que la campaña no: con uno solo, la fila repetiría sus cifras (su nombre va debajo del de la campaña). Lo que no
 * se sabe de cuál anuncio vino, al final.
 */
export function listedAds(campaign: AdVisitsCampaign): AdVisitsRow[] {
    return campaign.ads.length > 1 ? [...campaign.ads.filter((ad) => ad.id !== null), ...campaign.ads.filter((ad) => ad.id === null)] : [];
}

/** Dónde se arregla lo que falta para saber de dónde viene una cita. */
export function fixPath(ws: string, fix: VisitsFix): string | null {
    if (fix.key === 'web') return `/w/${ws}/conexiones?tarjeta=web`;
    return fix.key === 'account' && fix.platform ? `/w/${ws}/conexiones?tarjeta=${fix.platform}` : null;
}

/** Ni una cita ni un anuncio en el periodo: el estado vacío y no una tabla en cero. */
export function adVisitsEmpty(data: Pick<AdVisitsReport, 'all' | 'campaigns' | 'unidentified'>): boolean {
    return data.all.visits === 0 && data.campaigns.length === 0 && data.unidentified.length === 0;
}

/** Las que se pueden marcar todavía y las que ya no (hace más de 60 días). */
export function toMark(counts: { unmarked: number; unmarked_old: number }): { now: number; late: number } {
    return { now: Math.max(0, counts.unmarked - counts.unmarked_old), late: counts.unmarked_old };
}

/** Un negocio con agenda que tiene algo que ver aquí: decide si sale la pestaña. */
export function hasAdVisits(data: AdVisitsResponse | undefined): boolean {
    return data?.enabled === true && data.all.visits > 0;
}

/** Hay citas (o chats) que sí vinieron de un anuncio: sin cuentas conectadas, solo así vale la pena mostrarlo. */
export function broughtByAds(data: AdVisitsResponse | undefined): boolean {
    return data?.enabled === true && (data.totals.visits > 0 || data.totals.chats > 0);
}
