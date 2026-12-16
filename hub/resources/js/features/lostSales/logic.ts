/*
 * Lógica pura de «Ventas que se quedaron en los chats» (0.50.0), probada en lostSales.test.tsx. Las causas y los
 * periodos son los de `App\Domain\Inbox\LostSales\LostSales` (CAUSES y RANGES).
 */

export const LOST_CAUSES = ['no_reply', 'unpaid_order', 'cart_sent', 'slow_reply', 'complaint', 'went_quiet'] as const;
export type LostCause = (typeof LOST_CAUSES)[number];

export const LOST_RANGES = [7, 30, 90] as const;
export type LostDays = (typeof LOST_RANGES)[number];

export const DEFAULT_DAYS: LostDays = 30;

/** De dónde sale el valor de una venta: el pedido sin pagar, el carrito, el lead o el promedio de un pedido. */
export type LostValueSource = 'order' | 'cart' | 'lead' | 'average';

/** El periodo de la URL (`?dias=`), o 30 si no es uno de los que hay. */
export function parseDays(value: string | null): LostDays {
    const n = Number(value);
    return (LOST_RANGES as readonly number[]).includes(n) ? (n as LostDays) : DEFAULT_DAYS;
}

/** La causa de la URL (`?causa=`), o null (todas). */
export function parseCause(value: string | null): LostCause | null {
    return value !== null && (LOST_CAUSES as readonly string[]).includes(value) ? (value as LostCause) : null;
}

/** La fuente de «Escribirles uno por uno»: `lost_sales:30` o `lost_sales:30:no_reply` (`OneByOneSource::LOST_PREFIX`). */
export function lostSource(days: LostDays, cause: LostCause | null): string {
    return `lost_sales:${String(days)}${cause ? `:${cause}` : ''}`;
}

/** El orden de las causas en los chips: las que más chats tienen primero, sin las vacías. */
export function causeChips(byCause: readonly { cause: LostCause; chats: number; value: string }[]): { cause: LostCause; chats: number; value: string }[] {
    return byCause.filter((c) => c.chats > 0).sort((a, b) => b.chats - a.chats || Number(b.value) - Number(a.value));
}

/** ¿Hay algo que mostrar en «Lo que recuperaste»? */
export function hasRecoveries(recovered: { sent: number }): boolean {
    return recovered.sent > 0;
}

/** Qué tanto del valor es estimado: «todo», «una parte» o «nada» (para la nota debajo de la cifra). */
export function estimateShare(chats: number, estimated: number): 'all' | 'some' | 'none' {
    if (estimated <= 0 || chats <= 0) return 'none';
    return estimated >= chats ? 'all' : 'some';
}

/**
 * El reparto de «Por qué se quedaron» (0.61.0): cada causa con su parte del valor (o de los chats, si nada tiene valor),
 * en el orden de los chips. `share` va de 0 a 1 y entre todas suman 1.
 */
export function causeBreakdown(byCause: readonly { cause: LostCause; chats: number; value: string }[]): { cause: LostCause; chats: number; value: string; share: number }[] {
    const items = causeChips(byCause);
    const totalValue = items.reduce((sum, c) => sum + Math.max(0, Number(c.value) || 0), 0);
    const totalChats = items.reduce((sum, c) => sum + c.chats, 0);
    return items.map((c) => ({
        ...c,
        share: totalValue > 0 ? Math.max(0, Number(c.value) || 0) / totalValue : totalChats > 0 ? c.chats / totalChats : 0,
    }));
}
