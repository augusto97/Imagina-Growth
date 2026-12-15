import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { summarize } from '@/features/flows/catalog';
import type { GraphNode } from '@/features/flows/types';
import { formatMoney } from '@/lib/format';
import i18n from '@/lib/i18n';
import { pointsUnit, singularOf, suggestSingular, unitOf } from './pointsName';

/*
 * «1 punto» y el dinero igual en el hub y en la pantalla (0.59.0). Los dos archivos de casos los lee también Pest
 * (`tests/Feature/Loyalty/PointsNameTest.php`): si el hub y la SPA dejan de decir lo mismo, falla uno de los dos.
 */
const read = (path: string): unknown => (JSON.parse(readFileSync(join(process.cwd(), path), 'utf8')) as { cases: unknown }).cases;

describe('el singular de los puntos', () => {
    const cases = read('tests/fixtures/loyalty/singular.json') as [string, string][];

    it.each(cases)('«%s» → «%s»', (plural, singular) => {
        expect(suggestSingular(plural)).toBe(singular);
    });

    it('usa el singular solo con 1 o −1', () => {
        expect(pointsUnit(1, 'Puntos', 'Punto')).toBe('Punto');
        expect(pointsUnit(-1, 'Puntos', 'Punto')).toBe('Punto');
        expect(pointsUnit(0, 'Puntos', 'Punto')).toBe('Puntos');
        expect(pointsUnit(2, 'Puntos', 'Punto')).toBe('Puntos');
        expect(pointsUnit(1, 'Puntos', '')).toBe('Puntos');
    });

    it('el singular del negocio gana sobre el sugerido', () => {
        expect(singularOf({ currency_name: 'Puntos Pintor', currency_singular: '  Puntico  ' })).toBe('Puntico');
        expect(singularOf({ currency_name: 'Puntos Pintor', currency_singular: '' })).toBe('Punto Pintor');
        expect(singularOf({ currency_name: 'Corazones' })).toBe('Corazón');
        expect(unitOf({ currency_name: 'Estrellas', currency_singular: null }, 1)).toBe('Estrella');
        expect(unitOf({ currency_name: 'Estrellas', currency_singular: null }, 250)).toBe('Estrellas');
    });
});

describe('el dinero se ve igual que en el hub', () => {
    const cases = read('tests/fixtures/money/cases.json') as [number, string, string, string][];
    // El navegador separa con un espacio que no se parte; el hub, con uno normal. Se ven igual.
    const plain = (s: string) => s.replace(/[\u00a0\u202f]/gu, ' ');

    it.each(cases)('%s %s en %s → «%s»', (amount, currency, locale, text) => {
        expect(plain(formatMoney(amount, currency, locale))).toBe(text);
    });
});

describe('los textos del panel con una cifra', () => {
    const givePoints = (points: number) => ({ id: 'n1', type: 'give_points', config: { points } }) as unknown as GraphNode;

    it('«Dar puntos» de las automatizaciones y la historia del cliente dicen «1 punto»', () => {
        const t = i18n.t.bind(i18n);
        expect(summarize(t, givePoints(1), undefined)).toBe('+1 punto');
        expect(summarize(t, givePoints(50), undefined)).toBe('+50 puntos');
        expect(i18n.t('contacts.timeline.points', { count: 1 })).toBe('1 punto');
        expect(i18n.t('contacts.timeline.points', { count: 20 })).toBe('20 puntos');
    });
});
