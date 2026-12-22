import { describe, expect, it } from 'vitest';
import type { AgencyReportRow, ReportReview } from './api';
import { agencyClient } from './fixtures';
import {
    filterClients,
    formatDelta,
    maxMoneyByCurrency,
    needsAttention,
    normalizeHost,
    noteChanged,
    noteLeft,
    pendingSends,
    previousMonth,
    REPORT_NOTE_MAX,
    reviewBadge,
    sendAllParts,
    shareWidth,
    sortClients,
} from './model';

const client = agencyClient;

describe('panel de agencia', () => {
    const a = client({ name: 'Pinturas', money: { ...client({ name: 'x' }).money, total: '570000', delta_pct: 470 } });
    const b = client({ name: 'Café', critical_insights: 2, money: { ...client({ name: 'x' }).money, total: '120000', delta_pct: -10 } });
    const c = client({
        name: 'Tienda',
        health: { status: 'disconnected', sites: 1, connected: 0, last_event_at: null, minutes_since_event: null },
        state: { level: 'attention', reason: 'site_disconnected', signals: ['site_disconnected'], urgency: 8 },
    });
    const d = client({ name: 'Moda', usage: { plan: 'starter', metric: 'orders', used: 520, limit: 500, pct: 104 }, billing: { status: 'grace', trial_ends_at: null, grace_ends_at: null } });

    it('ordena por dinero, cambio y nombre', () => {
        expect(sortClients([b, a, c], 'money', 'desc').map((x) => x.name)).toEqual(['Pinturas', 'Café', 'Tienda']);
        expect(sortClients([a, b, c], 'delta', 'asc').map((x) => x.name)).toEqual(['Tienda', 'Café', 'Pinturas']);
        expect(sortClients([a, b, c], 'name', 'asc').map((x) => x.name)).toEqual(['Café', 'Pinturas', 'Tienda']);
    });

    it('no mezcla monedas: ordena por dinero dentro de cada una y cada barra se mide con la suya (0.76.0)', () => {
        const usd = (name: string, total: string) => client({ name, money: { ...client({ name: 'x' }).money, currency: 'USD', total } });
        const list = [usd('Miami', '900'), a, usd('Orlando', '2500'), b, c];
        // Primero la moneda con más clientes (pesos) y después los dólares, cada una de mayor a menor.
        expect(sortClients(list, 'money', 'desc').map((x) => x.name)).toEqual(['Pinturas', 'Café', 'Tienda', 'Orlando', 'Miami']);
        expect(sortClients(list, 'money', 'asc').map((x) => x.name)).toEqual(['Tienda', 'Café', 'Pinturas', 'Miami', 'Orlando']);
        expect(maxMoneyByCurrency(list)).toEqual({ COP: 570000, USD: 2500 });
        expect(shareWidth(2500, maxMoneyByCurrency(list).USD ?? 0)).toBe(100);
    });

    it('filtra los que necesitan atención y busca por nombre', () => {
        expect(needsAttention(a)).toBe(false);
        expect(filterClients([a, b, c, d], 'attention', '').map((x) => x.name)).toEqual(['Café', 'Tienda', 'Moda']);
        expect(filterClients([a, b, c, d], 'over_limit', '').map((x) => x.name)).toEqual(['Moda']);
        expect(filterClients([a, b, c, d], 'billing', '').map((x) => x.name)).toEqual(['Moda']);
        expect(filterClients([a, b, c, d], 'all', 'café').map((x) => x.name)).toEqual(['Café']);
        expect(filterClients([a, b], 'all', 'imagina')).toHaveLength(2);
    });

    it('formatea el cambio, la barra y el mes anterior', () => {
        expect(formatDelta(12.5)).toBe('▲ 12,5 %');
        expect(formatDelta(-3)).toBe('▼ 3 %');
        expect(formatDelta(null)).toBe('—');
        expect(shareWidth(0, 100)).toBe(0);
        expect(shareWidth(1, 1000)).toBe(2);
        expect(shareWidth(50, 100)).toBe(50);
        expect(previousMonth(new Date(2026, 0, 15))).toBe('2025-12');
        expect(normalizeHost(' https://Panel.Agencia.co/login ')).toBe('panel.agencia.co');
    });
});

describe('revisar antes de enviar (0.29.0)', () => {
    const review = (over: Partial<ReportReview> = {}): ReportReview => ({ status: 'pending', error: null, note: null, note_at: null, editable: true, ...over });
    const row = (name: string, r: Partial<ReportReview>, owners = 1): AgencyReportRow => ({
        workspace_id: `ws_${name}`,
        workspace: name,
        period: '2026-11',
        owners,
        in_progress: false,
        report: null,
        review: review(r),
    });

    it('dice en qué va cada reporte', () => {
        expect(reviewBadge(review({ status: 'sent', editable: false }))).toEqual({ tone: 'success', key: 'agency.monthly.status.sent' });
        expect(reviewBadge(review({ status: 'queued' })).tone).toBe('info');
        expect(reviewBadge(review({ status: 'failed', error: 'no_recipients' })).key).toBe('agency.monthly.status.failed_no_recipients');
        expect(reviewBadge(review({ status: 'failed', error: 'error' })).key).toBe('agency.monthly.status.failed');
        expect(reviewBadge(review({ status: 'draft' }))).toEqual({ tone: 'warning', key: 'agency.monthly.status.draft' });
        expect(reviewBadge(review({ status: 'ready' })).key).toBe('agency.monthly.status.ready');
        expect(reviewBadge(undefined).key).toBe('agency.monthly.status.pending');
    });

    it('cuenta los que faltan por enviar: ni los enviados, ni los que están en cola, ni los que no tienen a quién', () => {
        const rows = [row('A', { status: 'sent' }), row('B', { status: 'queued' }), row('C', { status: 'failed' }), row('D', { status: 'ready' }), row('E', { status: 'pending' }, 0)];
        expect(pendingSends(rows)).toBe(2);
        expect(pendingSends([])).toBe(0);
        // Un mes sin terminar no se envía en lote (0.76.0).
        expect(pendingSends(rows.map((r) => ({ ...r, in_progress: true })))).toBe(0);
    });

    it('la nota: lo que queda, si cambió y el aviso del envío', () => {
        expect(noteLeft('')).toBe(REPORT_NOTE_MAX);
        expect(noteLeft('x'.repeat(REPORT_NOTE_MAX + 5))).toBe(0);
        expect(noteChanged(null, '   ')).toBe(false);
        expect(noteChanged('Hola', ' Hola ')).toBe(false);
        expect(noteChanged('Hola', '')).toBe(true);
        expect(sendAllParts({ queued: 3, already_sent: 0, already_queued: 1, draft: 0 })).toEqual([
            { key: 'agency.monthly.sendAll.queued', count: 3 },
            { key: 'agency.monthly.sendAll.already_queued', count: 1 },
        ]);
        expect(sendAllParts({ queued: 0, already_sent: 0, already_queued: 0, draft: 0 })).toEqual([]);
    });
});
