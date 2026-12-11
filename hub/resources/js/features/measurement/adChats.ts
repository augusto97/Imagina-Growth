import type { AdChatsResponse, AdChatsRow } from './api';

/*
 * Lógica pura de «Chats y ventas» (del anuncio al chat y a la venta, 0.29.0; probada con Vitest). Las cifras las arma el
 * hub (`AdChatsReport`, con las ventas de conversaciones de `MoneyGenerated`); aquí solo se decide qué mostrar y cómo
 * decirlo sin jerga: «el retorno», nunca «ROAS».
 */

/** Los días que se pueden elegir. */
export const AD_CHAT_PERIODS = [7, 30, 90] as const;

/** Del día de hoy hacia atrás `days` días (incluido hoy), en la fecha del navegador, como `Y-m-d`. */
export function periodDates(days: number, now: Date = new Date()): { from: string; to: string } {
    const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const from = new Date(now.getFullYear(), now.getMonth(), now.getDate() - (Math.max(1, days) - 1));
    return { from: iso(from), to: iso(now) };
}

/**
 * El retorno como cifra corta («1,6»): cuántas veces volvió lo gastado, con un decimal si hace falta. Sin gasto no hay
 * retorno (null): la pantalla dice «—» y la ayuda explica por qué.
 */
export function returnTimes(ratio: number | null | undefined, locale = 'es-CO'): string | null {
    if (ratio === null || ratio === undefined || !Number.isFinite(ratio)) {
        return null;
    }
    return new Intl.NumberFormat(locale, { maximumFractionDigits: ratio >= 10 ? 0 : 1 }).format(ratio);
}

/** Si el retorno es bueno (volvió más de lo gastado), justo o no alcanzó; null sin gasto. */
export function returnTone(ratio: number | null | undefined): 'good' | 'even' | 'low' | null {
    if (ratio === null || ratio === undefined || !Number.isFinite(ratio)) {
        return null;
    }
    if (ratio >= 1.05) {
        return 'good';
    }
    return ratio >= 0.95 ? 'even' : 'low';
}

/** Sin chats de anuncios ni gasto en el periodo: la pantalla muestra el estado vacío, no una tabla en cero. */
export function adChatsEmpty(data: Pick<AdChatsResponse, 'totals' | 'unidentified' | 'campaigns'>): boolean {
    return data.totals.chats === 0 && Number(data.totals.spend) === 0 && data.unidentified.chats === 0 && data.campaigns.length === 0;
}

/** Hay algo que contar de los chats (para decidir si se muestra sin plataformas conectadas). */
export function hasAdChats(data: Pick<AdChatsResponse, 'totals'> | undefined): boolean {
    return (data?.totals.chats ?? 0) > 0;
}

/**
 * Los anuncios de una campaña que vale la pena abrir: si la campaña tiene un solo anuncio con el mismo gasto y los mismos
 * chats, la fila del anuncio repetiría la de la campaña y no se muestra.
 */
export function visibleAds(campaign: AdChatsRow & { ads: AdChatsRow[] }): AdChatsRow[] {
    const ad = campaign.ads.length === 1 ? campaign.ads[0] : undefined;
    if (ad) {
        if (ad.id === null && ad.spend === campaign.spend && ad.chats === campaign.chats) {
            return [];
        }
    }
    return campaign.ads;
}
