import { afterEach, describe, expect, it } from 'vitest';
import { isHorizontal, SWIPE_COMMIT_PX, swipeAction, swipeOffset } from './gestures';
import { PERF_BUDGET_MS, percentile, perfSummaries, record, resetPerf, summarize } from './perf';
import { neighborOf } from './shortcuts';
import { undoBody, undoTitleKey } from './undo';

/* Bandeja premium (0.19.0): deshacer, gestos del celular, J/K y la medición contra los 100 ms. */

describe('deshacer en lugar de confirmar', () => {
    it('pide volver al valor de antes solo si el chat sigue como lo dejó la acción', () => {
        expect(undoBody('status', 'open', 'closed')).toEqual({ kind: 'status', expect: 'closed', restore: 'open' });
        expect(undoBody('assignee', null, 'usr_1')).toEqual({ kind: 'assignee', expect: 'usr_1', restore: null });
        expect(undoBody('ai_mode', 'off', 'auto')).toEqual({ kind: 'ai_mode', expect: 'auto', restore: 'off' });
    });

    it('no ofrece deshacer lo que no cambió', () => {
        expect(undoBody('status', 'closed', 'closed')).toBeNull();
        expect(undoBody('assignee', null, null)).toBeNull();
    });

    it('el aviso dice lo que pasó', () => {
        expect(undoTitleKey('status', 'closed', 'usr_1')).toBe('inbox.undo.status_closed');
        expect(undoTitleKey('status', 'pending', 'usr_1')).toBe('inbox.undo.status_pending');
        expect(undoTitleKey('ai_mode', 'auto', 'usr_1')).toBe('inbox.undo.giveBack');
        expect(undoTitleKey('assignee', 'usr_1', 'usr_1')).toBe('inbox.undo.assignedMe');
        expect(undoTitleKey('assignee', 'usr_2', 'usr_1')).toBe('inbox.undo.assigned');
        expect(undoTitleKey('assignee', null, 'usr_1')).toBe('inbox.undo.unassigned');
    });
});

describe('gestos del celular', () => {
    const both = { close: true, assignMe: true };

    it('solo cuenta un gesto de lado (no el desplazamiento de la lista)', () => {
        expect(isHorizontal(40, 5)).toBe(true);
        expect(isHorizontal(40, 35)).toBe(false);
        expect(isHorizontal(6, 0)).toBe(false);
    });

    it('derecha cierra, izquierda asigna, y solo pasado el umbral', () => {
        expect(swipeAction(SWIPE_COMMIT_PX + 4, 3, both)).toBe('close');
        expect(swipeAction(-(SWIPE_COMMIT_PX + 4), 3, both)).toBe('assignMe');
        expect(swipeAction(SWIPE_COMMIT_PX - 10, 3, both)).toBeNull();
        expect(swipeAction(SWIPE_COMMIT_PX + 4, 3, { close: false, assignMe: true })).toBeNull();
    });

    it('la fila no se mueve hacia un lado sin acción y frena pasado el umbral', () => {
        expect(swipeOffset(50, { close: false, assignMe: true })).toBe(0);
        expect(swipeOffset(-50, both)).toBe(-50);
        const far = swipeOffset(400, both);
        expect(far).toBeGreaterThan(SWIPE_COMMIT_PX);
        expect(far).toBeLessThanOrEqual(SWIPE_COMMIT_PX * 1.6);
    });
});

describe('J y K', () => {
    const ids = ['cnv_a', 'cnv_b', 'cnv_c'];
    it('va al chat de al lado y se detiene en las puntas', () => {
        expect(neighborOf(ids, 'cnv_b', 1)).toBe('cnv_c');
        expect(neighborOf(ids, 'cnv_b', -1)).toBe('cnv_a');
        expect(neighborOf(ids, 'cnv_c', 1)).toBeNull();
        expect(neighborOf(ids, 'cnv_a', -1)).toBeNull();
    });
    it('sin chat abierto (o uno que ya no está en la lista) abre el primero', () => {
        expect(neighborOf(ids, undefined, 1)).toBe('cnv_a');
        expect(neighborOf(ids, 'cnv_x', -1)).toBe('cnv_a');
        expect(neighborOf([], undefined, 1)).toBeNull();
    });
});

describe('medición contra los 100 ms', () => {
    afterEach(() => resetPerf());

    it('calcula los percentiles', () => {
        expect(percentile([], 50)).toBeNull();
        expect(percentile([30, 10, 20], 50)).toBe(20);
        expect(percentile([10, 20, 30, 40, 200], 95)).toBe(200);
    });

    it('dice si está dentro de la meta y cuántas veces se pasó', () => {
        expect(summarize('open', [40, 60, 80])).toEqual({ kind: 'open', count: 3, p50: 60, p95: 80, over: 0, ok: true });
        expect(summarize('switch', [40, 60, 180]).ok).toBe(false);
        expect(summarize('send', [40, 60, 180]).over).toBe(1);
        expect(summarize('send', []).ok).toBeNull();
        expect(PERF_BUDGET_MS).toBe(100);
    });

    it('guarda lo medido por tipo y descarta lo que no es una duración', () => {
        record('open', 50);
        record('open', Number.NaN);
        record('send', -3);
        const [open, , send] = perfSummaries();
        expect(open).toMatchObject({ kind: 'open', count: 1, p50: 50 });
        expect(send).toMatchObject({ kind: 'send', count: 0 });
    });
});
