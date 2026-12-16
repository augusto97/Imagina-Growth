import type { RecoOverview } from './api';

/**
 * Qué tanto saben las recomendaciones de la tienda (0.61.0), para no mostrar una fila de ceros sin explicación:
 * - `never`: la popularidad todavía no se ha calculado (ventas, tendencia y «comprados juntos» salen en cero por eso).
 * - `noSales`: ya se calculó, pero no hay ventas, tendencia ni reglas en la ventana: los bloques muestran productos con stock.
 * - `ready`: hay algo con qué recomendar.
 */
export type RecoCoverage = 'never' | 'noSales' | 'ready';

export function recoCoverage(stats: NonNullable<RecoOverview['stats']>): RecoCoverage {
    if (stats.stats_computed_at === null) return 'never';
    return stats.with_sales_90d + stats.trending + stats.rules === 0 ? 'noSales' : 'ready';
}
