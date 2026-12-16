import { describe, expect, it } from 'vitest';
import { categoryShares, categoryTone, filterRecent, filtersFromParams, hasFilters, nothingYet, previewReviews, ratingRows, ratio, recentCounts, scoreDelta, scoreText } from './overview';
import type { Review, ReviewSummary, SurveyReport } from './types';

const summary = (over: Partial<ReviewSummary['reviews']> = {}, req: Partial<ReviewSummary['requests']> = {}): ReviewSummary => ({
    reviews: { pending: 0, published: 0, rejected: 0, flagged_pending: 0, with_media: 0, avg_rating: null, distribution: { '5': 0, '4': 0, '3': 0, '2': 0, '1': 0 }, ...over },
    requests: { days: 90, scheduled: 0, sent: 0, completed: 0, skipped: 0, completion_rate: null, ...req },
});

const recent: SurveyReport['recent'] = [
    { id: 'r1', score: 10, category: 'promoter', comment: 'Excelente', contact_id: null, order: null, created_at: null },
    { id: 'r2', score: 3, category: 'detractor', comment: '  ', contact_id: null, order: null, created_at: null },
    { id: 'r3', score: 8, category: 'passive', comment: null, contact_id: null, order: null, created_at: null },
    { id: 'r4', score: 0, category: 'detractor', comment: 'Nunca respondieron', contact_id: null, order: null, created_at: null },
];

describe('resumen de reseñas (0.61.0)', () => {
    it('arma las filas de 5 a 1 estrellas con su parte del total', () => {
        const rows = ratingRows({ '5': 6, '4': 2, '3': 0, '2': 1, '1': 1 });
        expect(rows.map((r) => r.stars)).toEqual([5, 4, 3, 2, 1]);
        expect(rows[0]).toEqual({ stars: 5, count: 6, share: 0.6 });
        expect(rows[2]?.share).toBe(0);
        expect(ratingRows({ '5': 0, '4': 0, '3': 0, '2': 0, '1': 0 }).every((r) => r.share === 0)).toBe(true);
    });

    it('una parte sin total es null, no 0 %', () => {
        expect(ratio(18, 72)).toBe(0.25);
        expect(ratio(0, 0)).toBeNull();
    });

    it('sabe cuándo todavía no hay nada (ni reseñas ni solicitudes, tampoco programadas)', () => {
        expect(nothingYet(summary())).toBe(true);
        expect(nothingYet(summary({}, { scheduled: 3 }))).toBe(false);
        expect(nothingYet(summary({ pending: 1 }))).toBe(false);
    });

    it('lleva los filtros de «Todas» desde la URL e ignora lo que no vale', () => {
        expect(filtersFromParams(new URLSearchParams('estrellas=5&estado=published&fotos=1'))).toEqual({ page: 1, rating: 5, status: 'published', media: true });
        expect(filtersFromParams(new URLSearchParams('estrellas=9&estado=borrado&origen=widget&alertas=1'))).toEqual({ page: 1, source: 'widget', flagged: true });
        expect(hasFilters({ page: 2 })).toBe(false);
        expect(hasFilters({ page: 1, q: '  ' })).toBe(false);
        expect(hasFilters({ page: 1, rating: 2 })).toBe(true);
    });
});

describe('NPS y CSAT (0.61.0)', () => {
    it('reparte las categorías en su orden fijo', () => {
        const shares = categoryShares({ kind: 'nps', responses: 10, categories: { promoter: 6, detractor: 1, passive: 3 } });
        expect(shares.map((s) => s.category)).toEqual(['promoter', 'passive', 'detractor']);
        expect(shares.map((s) => s.share)).toEqual([0.6, 0.3, 0.1]);
        expect(categoryShares({ kind: 'csat', responses: 0, categories: {} }).map((s) => s.share)).toEqual([0, 0, 0]);
    });

    it('compara la nota con el periodo anterior en puntos', () => {
        expect(scoreDelta(47, 41.5)).toBe(5.5);
        expect(scoreDelta(-10, 5)).toBe(-15);
        expect(scoreDelta(47, null)).toBeNull();
        expect(scoreDelta(null, 30)).toBeNull();
        expect(scoreDelta(47, undefined)).toBeNull();
    });

    it('escribe la nota con signo para el NPS y en porcentaje para el CSAT', () => {
        const d = (n: number) => String(Math.round(n));
        expect(scoreText('nps', 47, d)).toBe('+47');
        expect(scoreText('nps', -12, d)).toBe('−12');
        expect(scoreText('nps', 0, d)).toBe('0');
        expect(scoreText('csat', 82, d)).toBe('82 %');
        expect(scoreText('nps', null, d)).toBe('—');
    });

    it('filtra los comentarios por categoría y deja fuera los vacíos', () => {
        expect(filterRecent(recent, 'all', false)).toHaveLength(4);
        expect(filterRecent(recent, 'all', true).map((r) => r.id)).toEqual(['r1', 'r4']);
        expect(filterRecent(recent, 'detractor', true).map((r) => r.id)).toEqual(['r4']);
        expect(recentCounts(recent, true)).toEqual({ all: 2, promoter: 1, detractor: 1 });
        expect(recentCounts(recent, false)).toEqual({ all: 4, promoter: 1, detractor: 2, passive: 1 });
    });

    it('da el tono de cada categoría', () => {
        expect(['promoter', 'passive', 'detractor', 'satisfied', 'neutral', 'unsatisfied'].map((c) => categoryTone(c as never))).toEqual(['good', 'neutral', 'bad', 'good', 'neutral', 'bad']);
    });
});

describe('vista previa de la tienda (0.61.0)', () => {
    const review = (over: Partial<Review>): Review => ({
        id: 'rv_1',
        status: 'published',
        rating: 5,
        title: 'Muy bueno',
        body: 'Cubre perfecto',
        author: 'Ana R.',
        verified: true,
        source: 'request',
        product: null,
        contact_id: null,
        order: null,
        media: [],
        flags: [],
        flag_details: {},
        reply: null,
        replied_at: null,
        reject_reason: null,
        sync_status: null,
        sync_error: null,
        on_store: true,
        created_at: '2026-12-01T10:00:00Z',
        published_at: '2026-12-02T10:00:00Z',
        moderated_at: null,
        ...over,
    });

    it('toma solo publicadas con texto o foto, con la miniatura de las fotos y la fecha de publicación', () => {
        const out = previewReviews([
            review({ id: 'a', status: 'pending' }),
            review({ id: 'b', body: '  ', media: [] }),
            review({
                id: 'c',
                body: null,
                media: [
                    { url: '/f.jpg', type: 'image', thumb: '/f-t.jpg' },
                    { url: '/v.mp4', type: 'video', thumb: null },
                ],
            }),
            review({ id: 'd' }),
            review({ id: 'e' }),
        ]);
        expect(out.map((r) => r.id)).toEqual(['c', 'd']);
        expect(out[0]?.media).toEqual(['/f-t.jpg']);
        expect(out[1]?.date).toBe('2026-12-02T10:00:00Z');
    });
});
