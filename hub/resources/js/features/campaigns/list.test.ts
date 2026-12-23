import { describe, expect, it } from 'vitest';
import { audienceParts, deliveryRates, relativeChange, relevantDate, statusGroup } from './list';
import type { CampaignListRow } from './types';

function row(over: Partial<CampaignListRow>): CampaignListRow {
    return {
        id: 'cmp_1', name: 'Campaña', channel: 'whatsapp', status: 'draft', send_mode: 'now', send_at: null, started_at: null, finished_at: null,
        holdout_pct: 0, is_ab: false, winner_variant: null, recipients_estimate: null, cost_estimate_usd: null, created_at: null, updated_at: '2026-12-01T10:00:00-05:00',
        audience: null, message: null, ...over,
    };
}

describe('lista de campañas (0.61.0)', () => {
    it('agrupa los estados: lo que está saliendo o por salir, borradores, enviadas y canceladas', () => {
        expect(statusGroup('awaiting_meta')).toBe('active');
        expect(statusGroup('paused')).toBe('active');
        expect(statusGroup('preparing')).toBe('active');
        expect(statusGroup('draft')).toBe('draft');
        expect(statusGroup('cancelled')).toBe('cancelled');
    });

    it('las tasas van sobre lo entregado; sin envíos no hay tasas', () => {
        expect(deliveryRates({ sent: 200, delivered: 180, read: 90, opened: 0, clicked: 18 }, 'whatsapp')).toEqual({ engaged: 0.5, engagedKind: 'read', clicked: 0.1, delivered: 0.9 });
        expect(deliveryRates({ sent: 100, delivered: 0, read: 0, opened: 25, clicked: 5 }, 'email')).toEqual({ engaged: 0.25, engagedKind: 'opened', clicked: 0.05, delivered: 0 });
        expect(deliveryRates({ sent: 10, delivered: 10, read: 0, opened: 0, clicked: 1 }, 'sms').engaged).toBeNull();
        expect(deliveryRates({ sent: 0, delivered: 0, read: 0, opened: 0, clicked: 0 }, 'email').clicked).toBeNull();
        expect(deliveryRates(null, 'email').engaged).toBeNull();
    });

    it('compara con el mes anterior sin dividir por cero', () => {
        expect(relativeChange(120, 100)).toBeCloseTo(0.2);
        expect(relativeChange(0, 0)).toBe(0);
        expect(relativeChange(5, 0)).toBeNull();
        expect(relativeChange(5, undefined)).toBeNull();
    });

    it('a quién va y la fecha que importa', () => {
        expect(audienceParts({ all: true, segments: [], more: 0, excluded: 2 })).toEqual({ kind: 'all', names: [], more: 0, excluded: 2 });
        expect(audienceParts({ all: false, segments: ['VIP', 'Suscritos'], more: 3, excluded: 0 }).more).toBe(3);
        expect(audienceParts({ all: false, segments: [], more: 0, excluded: 0 }).kind).toBe('none');
        expect(relevantDate(row({ status: 'sent', started_at: '2026-12-02T10:00:00Z', finished_at: '2026-12-02T11:00:00Z' }))).toEqual({ kind: 'sent', at: '2026-12-02T11:00:00Z' });
        expect(relevantDate(row({ status: 'scheduled', send_at: '2026-12-20T10:00:00Z' }))).toEqual({ kind: 'scheduled', at: '2026-12-20T10:00:00Z' });
        expect(relevantDate(row({ status: 'draft' }))?.kind).toBe('edited');
        // Aprobada de noche: todavía no sale ninguno (0.84.0, revisión M23).
        const waiting = { sent: 0, total: 40, waiting: 40, reason: 'quiet_hours', next_at: '2026-12-21T13:00:00Z' };
        expect(relevantDate(row({ status: 'sending', started_at: '2026-12-20T23:00:00Z', progress: waiting }))).toEqual({ kind: 'scheduled', at: '2026-12-21T13:00:00Z' });
        expect(relevantDate(row({ status: 'sending', started_at: '2026-12-20T23:00:00Z', progress: { ...waiting, sent: 3 } }))?.kind).toBe('sending');
        // Mientras se prepara no dice «Editada hace un momento»: o su fecha, o nada.
        expect(relevantDate(row({ status: 'preparing' }))).toBeNull();
        expect(relevantDate(row({ status: 'preparing', send_at: '2026-12-20T10:00:00Z' }))?.kind).toBe('scheduled');
    });
});
