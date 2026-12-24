import type { Incident } from './api';

/** Para las pruebas: doce personas escriben por el mismo cupón (0.93.0). */
export const incident = (over: Partial<Incident> = {}): Incident => ({
    id: 'inc_1',
    title: '12 personas escriben porque el cupón NAVIDAD no funciona',
    name: 'el cupón NAVIDAD no funciona',
    named: true,
    failing: true,
    people: 12,
    usual: 0,
    round: 1,
    chats: 12,
    started_at: '2026-12-24T15:40:00Z',
    started: 'a las 10:40 a. m.',
    ended_at: null,
    ended: null,
    known: false,
    moment: null,
    say: { agent: 'Ya sabemos que el cupón NAVIDAD no funciona. Lo estamos arreglando y esperamos que quede en una hora.', people: 'Hola, ya sabemos que el cupón NAVIDAD no funciona.' },
    ...over,
});
