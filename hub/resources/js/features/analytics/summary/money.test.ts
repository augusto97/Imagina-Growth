import { describe, expect, it } from 'vitest';
import { generatedRows, hasGeneratedSeries, LAYER_COLOR, layerShares, moneyChange, perSale, topLayer, type GeneratedPoint } from './money';

const point = (date: string, patch: Partial<GeneratedPoint> = {}): GeneratedPoint => {
    const p = { date, total: 0, orders: 0, chats: 0, flows: 0, campaigns: 0, other: 0, ...patch };
    return { ...p, total: patch.total ?? p.chats + p.flows + p.campaigns + p.other };
};

describe('Resultados: el dinero generado por día y por capa (0.61.0)', () => {
    it('une la serie con el periodo de comparación por posición y deja null donde ese periodo es más corto', () => {
        const rows = generatedRows([point('2026-12-01', { chats: 100 }), point('2026-12-02', { flows: 50 })], [{ date: '2026-11-16', total: 80 }]);
        expect(rows.map((r) => r.previous)).toEqual([80, null]);
        expect(rows[0]?.total).toBe(100);
        expect(generatedRows(null, null)).toEqual([]);
    });

    it('reparte el total por capa en el orden fijo, sin las capas en cero, y la parte de cada una suma 1', () => {
        const series = [point('2026-12-01', { chats: 300, flows: 100 }), point('2026-12-02', { flows: 500, other: 100 })];
        const shares = layerShares(series);
        expect(shares.map((s) => s.key)).toEqual(['chats', 'flows', 'other']);
        expect(shares.map((s) => s.value)).toEqual([300, 600, 100]);
        expect(shares.reduce((acc, s) => acc + s.share, 0)).toBeCloseTo(1);
        expect(topLayer(series)?.key).toBe('flows');
        expect(topLayer([point('2026-12-01')])).toBeNull();
    });

    it('cada capa tiene siempre el mismo color, aunque falten otras (el color sigue a la capa, no a su puesto)', () => {
        expect(LAYER_COLOR).toEqual({ chats: 0, flows: 1, campaigns: 2, other: 3 });
    });

    it('la comparación dice sube, baja o igual; «nuevo» si antes no hubo nada, y nada sin comparación', () => {
        expect(moneyChange(150, 100)).toEqual({ kind: 'up', pct: 0.5 });
        expect(moneyChange(50, 100)).toEqual({ kind: 'down', pct: 0.5 });
        expect(moneyChange(100.2, 100)).toEqual({ kind: 'flat', pct: 0 });
        expect(moneyChange(5_347_800, 0)).toEqual({ kind: 'new' });
        expect(moneyChange(0, 0)).toEqual({ kind: 'none' });
        expect(moneyChange(100, null)).toEqual({ kind: 'none' });
    });

    it('solo dibuja la gráfica si hay algo en el periodo o en el de comparación', () => {
        expect(hasGeneratedSeries(generatedRows([point('2026-12-01')], [{ date: '2026-11-01', total: 0 }]))).toBe(false);
        expect(hasGeneratedSeries(generatedRows([point('2026-12-01')], [{ date: '2026-11-01', total: 10 }]))).toBe(true);
        expect(hasGeneratedSeries(generatedRows([point('2026-12-01', { campaigns: 1 })], null))).toBe(true);
    });

    it('lo generado por venta con ayuda', () => {
        expect(perSale(5_347_800, 8)).toBe(668_475);
        expect(perSale(0, 0)).toBeNull();
    });
});
