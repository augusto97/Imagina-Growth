import { describe, expect, it } from 'vitest';
import { audienceParts, channelsIn, deliveryRates, filterCampaigns, groupCounts, relativeChange, relevantDate, statusGroup } from './list';
import type { CampaignListRow } from './types';

function row(over: Partial<CampaignListRow>): CampaignListRow {
    return {
        id: 'cmp_1', name: 'Campaña', channel: 'whatsapp', status: 'draft', send_mode: 'now', send_at: null, started_at: null, finished_at: null,
        holdout_pct: 0, is_ab: false, winner_variant: null, recipients_estimate: null, cost_estimate_usd: null, created_at: null, updated_at: '2026-12-01T10:00:00-05:00',
        audience: null, message: null, ...over,
    };
}

describe('lista de campañas (0.61.0)', () => {
    const rows = [
        row({ id: 'a', name: 'Navidad VIP', status: 'sent', channel: 'whatsapp', audience: { all: false, segments: ['Clientes VIP'], more: 0, excluded: 0 } }),
        row({ id: 'b', name: 'Boletín', status: 'scheduled', channel: 'email', message: { channel: 'email', name: 'Novedades de diciembre', subject: 'Llegó la Navidad', preview: null } }),
        row({ id: 'c', name: 'Prueba', status: 'draft', channel: 'email' }),
        row({ id: 'd', name: 'Cancelada', status: 'cancelled', channel: 'sms' }),
        row({ id: 'e', name: 'Pausada', status: 'paused', channel: 'whatsapp' }),
    ];

    it('agrupa los estados: lo que está saliendo o por salir, borradores, enviadas y canceladas', () => {
        expect(statusGroup('awaiting_meta')).toBe('active');
        expect(statusGroup('paused')).toBe('active');
        expect(groupCounts(rows)).toEqual({ all: 5, active: 2, draft: 1, sent: 1, cancelled: 1 });
        expect(groupCounts(rows, 'email')).toEqual({ all: 2, active: 1, draft: 1, sent: 0, cancelled: 0 });
    });

    it('filtra por estado, canal y texto sin tildes, también en el mensaje y los segmentos', () => {
        expect(filterCampaigns(rows, { group: 'active', channel: 'all', q: '' }).map((r) => r.id)).toEqual(['b', 'e']);
        expect(filterCampaigns(rows, { group: 'all', channel: 'email', q: '' }).map((r) => r.id)).toEqual(['b', 'c']);
        expect(filterCampaigns(rows, { group: 'all', channel: 'all', q: 'boletin' }).map((r) => r.id)).toEqual(['b']);
        expect(filterCampaigns(rows, { group: 'all', channel: 'all', q: 'navidad' }).map((r) => r.id)).toEqual(['a', 'b']);
        expect(filterCampaigns(rows, { group: 'all', channel: 'all', q: 'vip' }).map((r) => r.id)).toEqual(['a']);
    });

    it('el filtro de canal muestra solo los canales que hay', () => {
        expect(channelsIn(rows)).toEqual(['whatsapp', 'email', 'sms']);
        expect(channelsIn(rows.slice(1, 3))).toEqual(['email']);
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
    });
});
