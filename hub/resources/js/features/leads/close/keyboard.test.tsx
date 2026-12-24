import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { Board } from '../Board';
import type { BoardColumn, BoardResponse, LeadRow, Stage } from '../types';
import { open } from './testing';
import type { Asks } from './types';

/* Mover con el teclado (0.92.0): la tarjeta se pinta de nuevo en su otra columna, y el foco se va con ella en vez de volver al comienzo. */

const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'offer', label: 'Propuesta', kind: 'open' },
    { key: 'lost', label: 'No compró', kind: 'lost' },
];
const lead: LeadRow = {
    id: 'ld_1', stage: 'new', pipeline_id: null, contact: { id: 'ct_1', name: 'Andrea Ruiz', city: null }, service: null, value: null, currency: 'COP', owner: null, score: 40, temperature: 'warm',
    origin: 'form', channel: null, channel_label: null, next_step: null, next_step_at: null, stage_changed_at: null, first_response_at: null, last_activity_at: null, won_at: null, lost_at: null, lost_reason: null, created_at: null,
};
const board = (stage: string): BoardResponse => {
    const columns: BoardColumn[] = STAGES.map((s) => ({ ...s, count: s.key === stage ? 1 : 0, value: '0.00', leads: s.key === stage ? [{ ...lead, stage }] : [] }));
    return { pipeline: { id: 'lpl_1', name: 'Ventas', is_default: true, stages: STAGES }, currency: 'COP', columns };
};
const asks: Asks = { stage: 'offer', label: 'Propuesta', kind: 'open', fields: [{ key: 'city', label: 'Ciudad', type: 'text', options: [], must: true, value: null, at: null, quote: null, from: null }] };
const needs = () => new ApiError(422, 'validation', 'Falta la ciudad.', { asks: 'Falta la ciudad.' }, { asks });

const column = (name: string) => screen.getByRole('region', { name });
const mover = (inside: HTMLElement) => within(inside).findByRole('button', { name: /^Mover a Andrea Ruiz/ });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

/** El tablero que contesta el hub: donde quedó el lead la última vez que se movió. */
function show(...answers: (() => Promise<unknown>)[]) {
    let at = 'new';
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/leads/board') ? board(at) : { data: [] }));
    vi.spyOn(api, 'post').mockImplementation((_url: string, body?: unknown) => {
        const next = answers.shift();
        if (next) return next();
        at = (body as { stage: string }).stage;
        return Promise.resolve({ ...lead, stage: at });
    });
    return open(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />);
}

describe('mover con el teclado', () => {
    it('el foco sigue a la tarjeta a su nueva columna', async () => {
        const user = show();
        (await mover(await screen.findByRole('region', { name: 'Nuevo' }))).focus();
        await user.keyboard('{Enter}');
        await user.keyboard('Pro{Enter}');
        const there = await mover(column('Propuesta'));
        await waitFor(() => expect(there).toHaveFocus());
    });

    it('si falta un dato, al cerrar la hoja vuelve a su tarjeta, y al confirmar se va con ella', async () => {
        const user = show(() => Promise.reject(needs()), () => Promise.reject(needs()));
        (await mover(await screen.findByRole('region', { name: 'Nuevo' }))).focus();
        await user.keyboard('{Enter}');
        await user.keyboard('Pro{Enter}');
        await screen.findByRole('dialog');
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        await waitFor(async () => expect(await mover(column('Nuevo'))).toHaveFocus());

        await user.keyboard('{Enter}');
        await user.keyboard('Pro{Enter}');
        await screen.findByRole('dialog');
        await user.keyboard('Cali{Enter}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        await waitFor(async () => expect(await mover(column('Propuesta'))).toHaveFocus());
    });

    it('al perderla también', async () => {
        const user = show();
        (await mover(await screen.findByRole('region', { name: 'Nuevo' }))).focus();
        await user.keyboard('{Enter}');
        await user.keyboard('No{Enter}');
        await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Marcar perdido' }));
        await waitFor(async () => expect(await mover(column('No compró'))).toHaveFocus());
    });
});
