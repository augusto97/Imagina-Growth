import { CATEGORY_ORDER } from './logic';
import type { Review, ReviewFilters, ReviewSource, ReviewStatus, ReviewSummary, SurveyCategory, SurveyReport } from './types';

/* Lógica pura del resumen de reseñas, las solicitudes y el NPS (0.61.0). Se prueba con Vitest. */

export const STAR_ROWS = [5, 4, 3, 2, 1] as const;

export interface RatingRow {
    stars: number;
    count: number;
    /** Parte del total publicado (0 a 1). */
    share: number;
}

/** Las filas de 5 a 1 estrellas con su parte del total publicado. */
export function ratingRows(dist: ReviewSummary['reviews']['distribution']): RatingRow[] {
    const counts = STAR_ROWS.map((stars) => dist[String(stars) as keyof typeof dist]);
    const total = counts.reduce((a, b) => a + b, 0);
    return STAR_ROWS.map((stars, i) => {
        const count = counts[i] ?? 0;
        return { stars, count, share: total > 0 ? count / total : 0 };
    });
}

/** Una parte sobre un total (null si no hay total: «—» en lugar de 0 %). */
export function ratio(part: number, total: number): number | null {
    return total > 0 ? part / total : null;
}

/** ¿Todavía no hay nada que mostrar? Sin reseñas (ni publicadas ni por moderar) y sin solicitudes enviadas. */
export function nothingYet(s: ReviewSummary): boolean {
    return s.reviews.published === 0 && s.reviews.pending === 0 && s.requests.sent === 0 && s.requests.scheduled === 0;
}

export interface CategoryShare {
    category: SurveyCategory;
    count: number;
    share: number;
}

/** Promotores, pasivos y detractores (o satisfechos, neutrales e insatisfechos) en su orden fijo, con su parte. */
export function categoryShares(report: Pick<SurveyReport, 'kind' | 'responses' | 'categories'>): CategoryShare[] {
    return CATEGORY_ORDER[report.kind].map((category) => {
        const count = report.categories[category] ?? 0;
        return { category, count, share: report.responses > 0 ? count / report.responses : 0 };
    });
}

/** Cuánto subió o bajó la nota contra el periodo anterior, en puntos (null si falta una de las dos). */
export function scoreDelta(score: number | null, previous: number | null | undefined): number | null {
    if (score === null || previous === null || previous === undefined) return null;
    return Math.round((score - previous) * 10) / 10;
}

/** La nota como se lee: el NPS con signo («+47», «−12») y el CSAT en porcentaje. */
export function scoreText(kind: SurveyReport['kind'], score: number | null, decimal: (n: number) => string): string {
    if (score === null) return '—';
    if (kind === 'csat') return `${decimal(score)} %`;
    return score > 0 ? `+${decimal(score)}` : score < 0 ? `−${decimal(Math.abs(score))}` : decimal(0);
}

export type CommentFilter = SurveyCategory | 'all';

/** Las respuestas recientes de una categoría (o todas) y, si se pide, solo las que dejaron comentario. */
export function filterRecent(recent: SurveyReport['recent'], category: CommentFilter, onlyComments: boolean): SurveyReport['recent'] {
    return recent.filter((r) => (category === 'all' || r.category === category) && (!onlyComments || (r.comment ?? '').trim() !== ''));
}

/** Cuántas respuestas recientes hay de cada categoría (para los chips del filtro). */
export function recentCounts(recent: SurveyReport['recent'], onlyComments: boolean): Partial<Record<CommentFilter, number>> {
    const out: Record<string, number> = { all: 0 };
    for (const r of filterRecent(recent, 'all', onlyComments)) {
        out.all = (out.all ?? 0) + 1;
        out[r.category] = (out[r.category] ?? 0) + 1;
    }
    return out;
}

/** Tono de una categoría: verde para los contentos, ámbar para los que no y gris en medio. */
export function categoryTone(category: SurveyCategory): 'good' | 'bad' | 'neutral' {
    if (category === 'promoter' || category === 'satisfied') return 'good';
    if (category === 'detractor' || category === 'unsatisfied') return 'bad';
    return 'neutral';
}

/** Filtros de «Todas» desde la URL (`?tab=todas&estrellas=5&estado=published`): el resumen lleva a ellos en un clic. */
export function filtersFromParams(params: URLSearchParams): ReviewFilters {
    const out: ReviewFilters = { page: 1 };
    const stars = Number(params.get('estrellas'));
    if (Number.isInteger(stars) && stars >= 1 && stars <= 5) out.rating = stars;
    const status = params.get('estado');
    if (status === 'pending' || status === 'published' || status === 'rejected') out.status = status satisfies ReviewStatus;
    if (params.get('fotos') === '1') out.media = true;
    if (params.get('alertas') === '1') out.flagged = true;
    const source = params.get('origen');
    if (source === 'request' || source === 'widget' || source === 'import' || source === 'woocommerce') out.source = source satisfies ReviewSource;
    return out;
}

/** ¿Hay algún filtro puesto (además de la página)? Para ofrecer «Quitar filtros». */
export function hasFilters(f: ReviewFilters): boolean {
    return Boolean(f.status || f.rating || f.source || f.media || f.flagged || (f.q ?? '').trim() !== '');
}

/** Una reseña como la pinta el widget de la tienda (lo que usa la vista previa). */
export interface PreviewReview {
    id: string;
    rating: number;
    title: string | null;
    body: string | null;
    author: string | null;
    verified: boolean;
    date: string | null;
    media: string[];
    reply: string | null;
}

/**
 * Las reseñas reales para la vista previa de la tienda: solo publicadas, primero las que tienen texto (el widget no
 * muestra las que solo traen la calificación) y como mucho `n`.
 */
export function previewReviews(reviews: Review[], n = 2): PreviewReview[] {
    return reviews
        .filter((r) => r.status === 'published' && ((r.body ?? '').trim() !== '' || r.media.length > 0))
        .slice(0, n)
        .map((r) => ({
            id: r.id,
            rating: r.rating,
            title: r.title,
            body: r.body,
            author: r.author,
            verified: r.verified,
            date: r.published_at ?? r.created_at,
            media: r.media.filter((m) => m.type === 'image').map((m) => m.thumb ?? m.url),
            reply: r.reply,
        }));
}
