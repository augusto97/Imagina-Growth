import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { TrendMarkerList } from './components/charts-lite';
import { biggestDrop } from './conclusions';
import { makeFormatters } from './format';
import { numberedMarkers, previousValues, type TrendMarker } from './trend';

/* Gráficas que explican el cambio (0.33.0, R9): el periodo anterior, los marcadores y la mayor caída. */

afterEach(cleanup);

const fmt = makeFormatters('es-CO', 'COP');
const t = i18n.getFixedT('es-CO');
const money = (v: number) => fmt.money(v);
const series = [
    { date: '2026-12-01', value: 500_000 },
    { date: '2026-12-02', value: 0 },
    { date: '2026-12-03', value: 300_000 },
    { date: '2026-12-04', value: 250_000 },
];

describe('la serie del periodo de comparación', () => {
    it('se alinea por posición y deja null donde el periodo anterior es más corto', () => {
        expect(previousValues(3, [{ date: '2026-11-01', revenue: 10 }, { date: '2026-11-02', revenue: 20 }], 'revenue')).toEqual([10, 20, null]);
        expect(previousValues(2, null, 'revenue')).toEqual([null, null]);
    });
});

describe('la mayor caída junto a la cifra', () => {
    it('frente al mismo día del periodo anterior', () => {
        const drop = biggestDrop(series, [450_000, 200_000, 900_000, 100_000], 'day', money, fmt);
        expect(drop?.key).toBe('dropVsPrevious_day');
        const text = t(`analytics.conclusion.${drop?.key ?? ''}`, drop?.values ?? {});
        expect(text).toMatch(/^La mayor caída fue el 3 de dic: \$\s?600\.000 menos que el mismo día del periodo de comparación \(\$\s?300\.000 frente a \$\s?900\.000\)\.$/);
    });

    it('sin comparación, frente al punto anterior; y nada si no bajó', () => {
        const drop = biggestDrop(series, null, 'day', money, fmt);
        expect(drop?.key).toBe('dropVsBefore_day');
        expect(drop?.values).toMatchObject({ date: fmt.bucket('2026-12-02', 'day'), from: fmt.bucket('2026-12-01', 'day') });
        expect(biggestDrop([{ date: '2026-12-01', value: 1 }, { date: '2026-12-02', value: 2 }], null, 'day', money, fmt)).toBeNull();
        // Una comparación sin datos cuenta como sin comparación.
        expect(biggestDrop(series, [null, null, null, null], 'day', money, fmt)?.key).toBe('dropVsBefore_day');
    });
});

describe('los marcadores de estrategias y campañas', () => {
    const markers: TrendMarker[] = [
        { date: '2026-12-02', bucket: '2026-12-02', kind: 'strategy', name: 'Recupera carritos abandonados' },
        { date: '2026-11-20', bucket: '2026-11-20', kind: 'campaign', name: 'Fuera de la gráfica' },
        { date: '2026-12-03', bucket: '2026-12-03', kind: 'campaign', name: 'Black Friday' },
    ];

    it('se numeran solo los que caen en la serie', () => {
        expect(numberedMarkers(markers, series.map((r) => r.date)).map((m) => [m.n, m.name])).toEqual([
            [1, 'Recupera carritos abandonados'],
            [2, 'Black Friday'],
        ]);
        expect(numberedMarkers(null, ['2026-12-01'])).toEqual([]);
    });

    it('la lista de abajo dice el día y qué pasó, con el mismo número de la gráfica', () => {
        render(<TrendMarkerList markers={numberedMarkers(markers, series.map((r) => r.date))} formatDate={(d) => fmt.bucket(d, 'day')} />);
        expect(screen.getByText('Lo que pasó en estas fechas')).toBeInTheDocument();
        const items = screen.getAllByRole('listitem').map((li) => li.textContent);
        expect(items[0]).toBe(`1${fmt.bucket('2026-12-02', 'day')} · Prendiste «Recupera carritos abandonados»`);
        expect(items[1]).toBe(`2${fmt.bucket('2026-12-03', 'day')} · Salió la campaña «Black Friday»`);
    });
});
