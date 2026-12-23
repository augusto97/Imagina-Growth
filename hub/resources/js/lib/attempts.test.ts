import { describe, expect, it } from 'vitest';
import { ApiError } from './api';
import { clientIdFor, once } from './attempts';

/* Un envío que mueve plata o sesiones no se hace dos veces (0.84.0): ni por dos clics en el mismo instante ni por repetirlo sin respuesta. */
describe('once', () => {
    const ids: string[] = [];
    const body = { amount: 150000 };
    const send = (answer: () => Promise<string>) => (data: { client_id: string }) => {
        ids.push(data.client_id);
        return answer();
    };
    const run = (answer: () => Promise<string>, data: Record<string, unknown> = body) => once('cobro', data, send(answer)).catch(() => 'falló');

    it('dos clics en el mismo instante llevan el mismo identificador; después de salir bien, el siguiente es otro', async () => {
        ids.length = 0;
        await Promise.all([run(() => Promise.resolve('ok')), run(() => Promise.resolve('ok'))]);
        expect(ids[0]).toBe(ids[1]);
        await run(() => Promise.resolve('ok'));
        expect(ids[2]).not.toBe(ids[0]);
    });

    it('sin respuesta se repite con el mismo; con otros datos o si el servidor lo rechazó, con otro', async () => {
        ids.length = 0;
        await run(() => Promise.reject(new TypeError('Failed to fetch')));
        await run(() => Promise.reject(new TypeError('Failed to fetch')), { amount: 90000 });
        await run(() => Promise.reject(new ApiError(422, 'validation', 'No se puede')));
        await run(() => Promise.resolve('ok'));
        expect(ids[1]).not.toBe(ids[0]);
        expect(ids[2]).toBe(ids[0]);
        expect(ids[3]).not.toBe(ids[0]);
    });

    it('un mensaje del chat sí se puede mandar dos veces seguidas', () => {
        expect(clientIdFor('cnv_1', { text: 'ok' })).not.toBe(clientIdFor('cnv_1', { text: 'ok' }));
    });
});
