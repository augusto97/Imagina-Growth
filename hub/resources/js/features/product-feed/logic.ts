import type { TFunction } from 'i18next';
import { formatNumber } from '@/lib/format';
import type { FeedAsk, FeedCounts, FeedDoubt, FeedEntry, FeedQuestion } from './types';

export const isDoubt = (question: FeedQuestion): question is FeedDoubt => question.kind === 'fewer' || question.kind === 'prices';
export const isAsk = (question: FeedQuestion): question is FeedAsk => !isDoubt(question);

/** En el orden en que le importan al dueño. */
const COUNTS = ['prices', 'new', 'back', 'sold_out', 'in_stock', 'removed', 'other'] as const satisfies readonly (keyof FeedCounts)[];

export const names = (list: string[], locale: string): string => new Intl.ListFormat(locale, { type: 'conjunction' }).format(list);

/** «14 precios, 3 nuevos y 1 agotado»; vacío si no cambió nada. */
export function changes(t: TFunction, counts: FeedCounts, locale: string): string {
    return names(
        COUNTS.filter((key) => (counts[key] ?? 0) > 0).map((key) => t(`productFeed.history.change.${key}`, { count: counts[key], n: formatNumber(counts[key], locale) })),
        locale,
    );
}

/** La última vez que algo cambió. Los días en que todo siguió igual no dicen nada. */
export function lastChange(t: TFunction, history: FeedEntry[], locale: string): string | null {
    const words = history.filter((entry) => entry.kind === 'updated' || entry.kind === 'offers').map((entry) => changes(t, entry, locale));
    return words.find((said) => said !== '') ?? null;
}

/** Qué pasó en esa actualización, en una línea. */
export function entryText(t: TFunction, entry: FeedEntry, locale: string): string {
    const words = changes(t, entry, locale);
    switch (entry.kind) {
        case 'started':
            return t('productFeed.history.started', { count: entry.products ?? 0, n: formatNumber(entry.products ?? 0, locale) });
        case 'failed':
            return entry.problem ? t('productFeed.history.failed', { problem: entry.problem }) : t('productFeed.history.failedPlain');
        case 'held':
            return t(`productFeed.history.held.${entry.reason === 'fewer' || entry.reason === 'prices' ? entry.reason : 'other'}`);
        default:
            if (words === '') return t('productFeed.history.same');
            return entry.kind === 'offers' ? t('productFeed.history.offers', { changes: words }) : words.charAt(0).toUpperCase() + words.slice(1);
    }
}
