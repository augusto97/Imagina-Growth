import type { TFunction } from 'i18next';
import { formatNumber } from '@/lib/format';

/**
 * Dinero y respuestas de campañas y automatizaciones (0.28.0, revisión de módulos M6). El hub cuenta todo
 * (`ReplySales` y `MoneyGenerated`, la regla de Resultados); aquí solo se dice en palabras.
 */

/** Ventas en dinero de la moneda del espacio de trabajo (cadena decimal del hub) y cuántas. */
export interface SalesSum {
    revenue: string;
    orders: number;
}

/** Quiénes respondieron en su chat y lo que se vendió después ahí. */
export interface ReplySalesResult {
    replied: number;
    chat_sales: SalesSum;
}

/** Lo de cada campaña en la lista: ventas de toda su vida, respuestas y ventas en el chat. */
export type CampaignMoney = SalesSum & ReplySalesResult;

/** El total del mes arriba de la lista. */
export interface MonthMoney extends CampaignMoney {
    from: string;
    to: string;
}

type Prefix = 'campaigns.money' | 'flows.money';

/**
 * «respondieron 84 → 12 ventas en el chat»; sin respuestas, null (no se dice «respondieron 0»). Los números van con el
 * formato del idioma del espacio de trabajo.
 */
export function repliesLine(t: TFunction, prefix: Prefix, r: ReplySalesResult | null | undefined, locale: string): string | null {
    if (!r || r.replied <= 0) {
        return null;
    }
    const replied = t(`${prefix}.replied`, { count: r.replied, n: formatNumber(r.replied, locale) });
    if (r.chat_sales.orders <= 0) {
        return replied;
    }
    return `${replied} → ${t(`${prefix}.chatSales`, { count: r.chat_sales.orders, n: formatNumber(r.chat_sales.orders, locale) })}`;
}

/** Hay algo que mostrar del dinero o las respuestas de una campaña. */
export function hasMoney(m: CampaignMoney | null | undefined): boolean {
    return !!m && (Number(m.revenue) > 0 || m.orders > 0 || m.replied > 0);
}
