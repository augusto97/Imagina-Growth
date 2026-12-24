import type { OutcomeStats } from './types';

/* Para las pruebas: lo que responde `GET inbox/outcomes/stats` cuando en el periodo no se cerró ningún chat. */
export const NO_CLOSED_CHATS: OutcomeStats = { from: '2026-11-25', to: '2026-12-24', since: '2026-01-05', total: 0, outcomes: [], people: [], channels: [], cells: [] };
