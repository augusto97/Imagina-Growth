import { beforeAll, describe, expect, it } from 'vitest';
import i18n, { loadTexts } from '@/lib/i18n';
import { approvalLine, approvalStep, byMonth, dayAndTime, reviewBar, stillAsked } from './status';
import type { CampaignApproval } from './types';

/* Cómo va la aprobación de una campaña, en palabras, y qué botones tocan en la revisión (0.94.0). */

const t = i18n.t.bind(i18n);
const approval: CampaignApproval = {
    id: 'aqi_1', request: 'apq_1', status: 'waiting', who: 'Laura', channel: 'email', on_approve: 'send', asked_at: '2027-01-04T15:00:00Z', due_at: '2027-01-07T15:00:00Z', answered_at: null, comment: null,
    message: 'Falta que Laura la apruebe. Si ya no hace falta, anula el pedido.', outcome: null, outcome_note: null,
};
const draft = (over: Partial<CampaignApproval> | null, rest = {}) => ({ status: 'draft' as const, send_mode: 'scheduled' as const, approval: over === null ? null : { ...approval, ...over }, ...rest });

beforeAll(async () => {
    await loadTexts(['approvals']);
});

describe('approvalLine', () => {
    it.each([
        [{ status: 'waiting' as const }, 'info', 'Esperando que Laura la apruebe'],
        [{ status: 'approved' as const, outcome: null }, 'success', 'Laura la aprobó'],
        [{ status: 'approved' as const, outcome: 'notified' as const }, 'success', 'Laura la aprobó: ya la puedes programar'],
        [{ status: 'approved' as const, outcome: 'held' as const }, 'warning', 'Laura la aprobó, pero no quedó programada'],
        [{ status: 'changes' as const }, 'warning', 'Laura pidió un cambio'],
        [{ status: 'outdated' as const }, 'warning', 'Cambió: pide la aprobación otra vez'],
        [{ status: 'expired' as const }, 'warning', 'No salió: Laura no alcanzó a aprobarla'],
    ])('%o', (over, tone, text) => {
        expect(approvalLine(t, draft(over))).toEqual({ tone, text });
    });

    it('sin fecha no se dice que «no salió»: la persona no respondió', () => {
        expect(approvalLine(t, draft({ status: 'expired' }, { send_mode: 'now' }))?.text).toBe('Laura no respondió a tiempo');
    });

    it('sin pedirla, o cuando la campaña ya va en camino, no se dice nada', () => {
        expect(approvalLine(t, draft(null))).toBeNull();
        expect(approvalLine(t, { status: 'draft', send_mode: 'now' })).toBeNull();
        expect(approvalLine(t, draft({ status: 'approved' }, { status: 'scheduled' }))).toBeNull();
    });
});

describe('approvalStep', () => {
    it.each([
        [draft({ status: 'waiting' }), 'Esperando a Laura'],
        [draft({ status: 'approved', outcome: 'notified' }), 'Laura la aprobó'],
        [draft({ status: 'approved', outcome: 'held' }), 'No quedó programada'],
        [draft({ status: 'outdated' }), 'Cambió: pídela otra vez'],
        [draft(null, { approval_need: 'ask' }), 'Falta pedir la aprobación'],
        [draft({ status: 'cancelled' }, { approval_need: 'ask' }), 'Falta pedir la aprobación'],
        [draft(null), null],
        [draft({ status: 'approved' }, { status: 'scheduled' }), null],
    ])('%#', (c, text) => {
        expect(approvalStep(t, c)).toBe(text);
        // Cabe en el resumen del paso sin cortarse.
        expect((text ?? '').length).toBeLessThanOrEqual(25);
    });
});

describe('reviewBar', () => {
    it('sin la regla se puede programar, y pedir la aprobación es la segunda opción', () => {
        expect(reviewBar(draft(null))).toEqual({ schedule: true, ask: 'side', again: false, signs: false, approved: false });
    });

    it('si hay que pedirla, es lo único que se puede hacer', () => {
        expect(reviewBar(draft(null, { approval_need: 'ask' }))).toEqual({ schedule: false, ask: 'main', again: false, signs: false, approved: false });
        expect(reviewBar(draft({ status: 'changes' }, { approval_need: 'ask' }))).toMatchObject({ schedule: false, ask: 'main', again: true });
    });

    it('mientras espera no hay que pedirla otra vez, y ya aprobada se programa', () => {
        expect(reviewBar(draft({ status: 'waiting' }, { approval_need: 'ask' }))).toMatchObject({ schedule: false, ask: null });
        expect(reviewBar(draft({ status: 'approved' }))).toMatchObject({ schedule: true, ask: null, approved: true });
    });

    it('quien aprueba la programa y queda aprobada, o se la pide a otra persona', () => {
        expect(reviewBar(draft(null, { approval_need: 'sign' }))).toEqual({ schedule: true, ask: 'side', again: false, signs: true, approved: false });
    });
});

describe('byMonth', () => {
    it('junta los borradores por el mes en que salen, en orden, y al final los que no tienen fecha', () => {
        const row = (id: string, send_at: string | null) => ({ id, send_at });
        // El 1 de febrero a las 3:00 en UTC todavía es enero en Bogotá.
        const groups = byMonth([row('d', null), row('c', '2027-02-14T15:00:00Z'), row('b', '2027-02-01T03:00:00Z'), row('a', '2027-01-07T15:00:00Z')], 'es-CO', 'America/Bogota');
        expect(groups.map((g) => [g.label, g.rows.map((r) => r.id)])).toEqual([
            ['enero de 2027', ['a', 'b']],
            ['febrero de 2027', ['c']],
            [null, ['d']],
        ]);
    });
});

it('la hora límite se lee como se dice', () => {
    expect(dayAndTime(t, '2027-01-07T15:00:00Z', 'es-CO', 'America/Bogota').replace(/\u00a0/g, ' ')).toBe('jueves, 7 de enero a las 10:00 a. m.');
});

it('solo se quita o se anula lo que ya no está aprobado', () => {
    expect(['waiting', 'changes', 'outdated', 'expired', 'approved'].map((s) => stillAsked({ ...approval, status: s as CampaignApproval['status'] }))).toEqual([true, true, true, true, false]);
});
