import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { todayIn } from '@/features/analytics/params';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import type { Insight } from './api';

/*
 * «Los datos» de una recomendación (0.84.0, R9): cada cifra con su nombre y su formato. El hub ya los manda sin lo que
 * solo usa él y con los valores en palabras (`InsightFacts`); lo que aquí no tenga nombre en `insights.facts` no se
 * muestra, para que nunca se lea una clave de programación.
 */

// La proporción va primero: «descuento sobre ventas» (discount_share_of_revenue) es un porcentaje, no plata.
const RATIO = /(rate|share|conversion|drop|difference|assumption|increase|bounce_limit|complaint_limit)/;
const MONEY = /(revenue|aov|amount|impact|total|price|value_ws|ltv|avg_cart|avg_discount|avg_won_value|avg_chat_sale|cost|spend)/;
const NUMERIC = /^-?\d+(\.\d+)?$/;

type Format = (key: string, value: unknown) => ReactNode;

export function useFactFormatter(): Format {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const named = (key: string) => i18n.exists(`insights.facts.${key}`);
    const number = (key: string, value: number) => {
        if (key === 'lcp_ms') return t('insights.seconds', { value: formatNumber(Math.round(value / 100) / 10, workspace.locale) });
        if (RATIO.test(key)) return formatPercent(value, workspace.locale, 1);
        if (MONEY.test(key)) return formatMoney(value, workspace.currency, workspace.locale);
        return formatNumber(Math.round(value * 100) / 100, workspace.locale);
    };
    const format: Format = (key, value) => {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        if (typeof value === 'boolean') {
            return value ? t('insights.yes') : t('insights.no');
        }
        if (typeof value === 'number') {
            return number(key, value);
        }
        if (typeof value === 'string') {
            if (key === 'status') return t(`orderStatus.${value}`, { defaultValue: value });
            if (NUMERIC.test(value) && (RATIO.test(key) || MONEY.test(key))) return number(key, Number(value));
            return /^\d{4}-\d{2}-\d{2}$/.test(value) ? formatDate(value, workspace.locale, 'UTC') : value;
        }
        if (Array.isArray(value)) {
            const rows = value.filter((v): v is Record<string, unknown> => typeof v === 'object' && v !== null);
            if (rows.length === 0) return value.map(String).join(', ') || '—';
            const cols = Object.keys(rows[0] ?? {}).filter((c) => !c.endsWith('_id') && named(c));
            return (
                <Table>
                    <THead>
                        <TR className="igr:hover:bg-transparent">
                            {cols.map((c) => (
                                <TH key={c}>{t(`insights.facts.${c}`)}</TH>
                            ))}
                        </TR>
                    </THead>
                    <TBody>
                        {rows.map((r, i) => (
                            <TR key={i}>
                                {cols.map((c) => (
                                    <TD key={c} className="igr:tabular-nums">
                                        {format(c, r[c])}
                                    </TD>
                                ))}
                            </TR>
                        ))}
                    </TBody>
                </Table>
            );
        }
        if (typeof value === 'object') {
            return <FactList facts={value as Record<string, unknown>} format={format} />;
        }
        return '—';
    };
    return format;
}

export function FactList({ facts, format }: { facts: Record<string, unknown>; format: Format }) {
    const { t, i18n } = useTranslation();
    const entries = Object.entries(facts).filter(([key]) => !key.endsWith('_id') && i18n.exists(`insights.facts.${key}`));
    return (
        <dl className="igr:grid igr:gap-x-4 igr:gap-y-2 igr:text-support igr:sm:grid-cols-[220px_1fr]">
            {entries.map(([key, value]) => (
                <div key={key} className="igr:contents">
                    <dt className="igr:text-muted-foreground">{t(`insights.facts.${key}`)}</dt>
                    <dd className="igr:min-w-0 igr:tabular-nums">{format(key, value)}</dd>
                </div>
            ))}
        </dl>
    );
}

/**
 * Los días que faltan para una fecha del calendario comercial, contados hoy (no los que faltaban cuando se encontró), o
 * null si la recomendación no es de una fecha o ya llegó.
 */
export function daysLeft(insight: Pick<Insight, 'detector' | 'facts'>, timezone: string, now: Date = new Date()): number | null {
    const date = insight.detector === 'commercial_moment' ? insight.facts.date : null;
    if (typeof date !== 'string') {
        return null;
    }
    const days = Math.round((Date.parse(`${date}T12:00:00Z`) - Date.parse(`${todayIn(timezone, now)}T12:00:00Z`)) / 86_400_000);
    return days > 0 ? days : null;
}
