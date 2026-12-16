import { describe, expect, it } from 'vitest';
import type { ModelRun } from './api';
import { summaryValues } from './summary';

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
