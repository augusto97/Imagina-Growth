import { describe, expect, it } from 'vitest';
import type { ModelRun } from './api';
import { hourName, lastRun, localValues, sharedReady, shownModels, summaryValues } from './summary';

const hour = (h: number | string | null) => (h === null ? 'sin datos aún' : `${h} h`);

function run(channels: Record<string, number> | null): ModelRun {
    return { key: 'best_hour', status: 'completed', trained_at: null, reason: null, reliability: null, params: channels ? { channels } : null, metrics: { contacts_with_hour: 12 } } as unknown as ModelRun;
}

describe('resumen de la mejor hora', () => {
    it('dice la hora de cada canal', () => {
        expect(summaryValues(run({ whatsapp: 10, email: 18 }), hour)).toMatchObject({ contacts: 12, whatsapp: '10 h', email: '18 h' });
    });

    it('sin hora de un canal no escribe «— h»', () => {
        const values = summaryValues(run({ whatsapp: 9 }), hour);
        expect(values.email).toBe('sin datos aún');
        expect(String(values.email)).not.toContain('—');
        expect(summaryValues(run(null), hour).whatsapp).toBe('sin datos aún');
    });
});

describe('los textos con el formato del país (0.84.0)', () => {
    const plain = (text: string) => text.replace(/[\u00a0\u202f]/g, ' ');

    it('las cifras grandes llevan su separador y las fechas, el día y la hora del negocio', () => {
        const values = localValues({ need: 1041, error: 13.94, date: '2026-12-10T08:40:00+00:00', whatsapp: '10 a. m.' }, { locale: 'es-CO', timezone: 'America/Bogota' });
        expect(values).toMatchObject({ need: '1.041', error: '13,9', whatsapp: '10 a. m.' });
        expect(plain(values.date ?? '')).toContain('10 de dic de 2026');
        expect(plain(values.date ?? '')).toContain('3:40');
    });

    it('la hora se dice como en el país', () => {
        expect(plain(hourName(15, 'es-CO'))).toMatch(/^3 p\. m\.$/);
        expect(plain(hourName('9', 'es-CO'))).toMatch(/^9 a\. m\.$/);
    });

    it('cuándo estarán se dice una vez si es lo mismo para casi todas', () => {
        const model = (key: ModelRun['key'], ready: ModelRun['ready']) => ({ key, status: 'never', ready }) as ModelRun;
        const at = { when: 'at', at: '2026-12-24T08:40:00Z' } as const;
        const three = [model('churn', at), model('edno', at), model('affinity', at)];
        expect(sharedReady([...three, model('clv', { when: 'service' })])).toEqual(at);
        // Cada una por su lado, o una que ya está: cada fila dice lo suyo.
        expect(sharedReady([model('churn', at), model('edno', { when: 'more_data', need: 300, have: 1 }), model('clv', { when: 'service' })])).toBeNull();
        expect(sharedReady([...three, model('clv', null), model('best_hour', null), model('price_band', null)])).toBeNull();
    });

    it('la lista deja fuera la que todavía no se calcula y sabe cuál fue el último cálculo', () => {
        const model = (key: ModelRun['key'], status: ModelRun['status'], trained_at: string | null) => ({ key, status, trained_at }) as ModelRun;
        const models = [model('churn', 'completed', '2026-12-20T08:00:00Z'), model('edno', 'insufficient_data', '2026-12-21T08:00:00Z'), model('propensity', 'insufficient_data', '2026-12-22T08:00:00Z')];
        expect(shownModels(models).map((m) => m.key)).toEqual(['churn', 'edno']);
        expect(shownModels([model('propensity', 'completed', null)])).toHaveLength(1);
        expect(lastRun(models)).toBe('2026-12-22T08:00:00Z');
        expect(lastRun([model('churn', 'never', null)])).toBeNull();
    });
});
