import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { api } from '@/lib/api';
import { useOutcomePrefs } from '@/features/outcome/store';
import type { OutcomeAsk } from '@/features/outcome/types';
import { TasksCard } from '../TasksCard';
import type { LeadTask } from '../types';
import { OutcomeSettingsCard } from './OutcomeSettingsCard';
import { answers, open } from './testing';

/* «¿Cómo te fue?» en la ficha y en los ajustes (0.92.0). */

const task = (more: Partial<LeadTask> = {}): LeadTask => ({ id: 'ltk_1', kind: 'call', title: 'Llamar a Ana', note: null, status: 'open', source: 'user', due_at: '2027-11-23T15:00:00Z', done_at: null, outcome: null, owner_id: null, ...more });
const again = { answered: '2027-11-24T15:30:00Z', no_answer: '2027-11-24T15:30:00Z', will_tell: '2027-11-26T15:30:00Z', other: '2027-11-24T15:30:00Z' };
const ask: OutcomeAsk = { key: 'task:ltk_1', kind: 'call', title: 'Llamar a Ana', person: { id: 'ct_1', name: 'Ana Ruiz' }, lead: 'ld_1', outcome: null, known: false, misses: 0, again };

beforeEach(() => useOutcomePrefs.setState({ off: false }));

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las tareas de la ficha', () => {
    it('al marcarla hecha pregunta ahí mismo; al desmarcarla, la pregunta se va', async () => {
        const get = answers({ 'leads/outcome?task=ltk_1': { ask } });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(task({ status: 'done' }));
        const user = open(<TasksCard leadId="ld_1" tasks={[task()]} />);
        const box = screen.getByRole('checkbox', { name: 'Marcar «Llamar a Ana» como hecha' });
        await user.click(box);
        const question = await screen.findByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' });
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/leads/tasks/ltk_1', { status: 'done' });
        expect(screen.getByRole('status').textContent).toBe('¿Cómo te fue con Ana Ruiz?');
        await user.click(within(question).getByRole('button', { name: 'Cerrar sin contestar' }));
        expect(screen.queryByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' })).toBeNull();
        expect(document.activeElement).toBe(box);
        expect(get.mock.calls.filter(([url]) => url.includes('/leads/outcome'))).toHaveLength(1);
    });

    it('una tarea hecha dice cómo le fue', () => {
        answers({});
        open(<TasksCard leadId="ld_1" tasks={[task({ status: 'done', outcome: 'no_answer' }), task({ id: 'ltk_2', title: 'Llamada de WhatsApp', status: 'done', source: 'call', outcome: 'answered' })]} />);
        expect(screen.getByText(/· No contestó$/)).toBeTruthy();
        expect(screen.getByText(/· Contestó$/)).toBeTruthy();
    });
});

describe('dejar de preguntar', () => {
    it('quien lo apagó lo vuelve a prender en las tareas de una venta', async () => {
        const get = answers({ 'leads/outcome?task=ltk_1': { ask } });
        vi.spyOn(api, 'patch').mockResolvedValue(task({ status: 'done' }));
        useOutcomePrefs.setState({ off: true });
        const user = open(<TasksCard leadId="ld_1" tasks={[task()]} />);
        await user.click(screen.getByRole('checkbox'));
        expect(get).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: 'Volver a preguntarme cómo me fue' }));
        expect(useOutcomePrefs.getState().off).toBe(false);
        expect(screen.queryByRole('button', { name: 'Volver a preguntarme cómo me fue' })).toBeNull();
    });

    it('quien administra lo apaga para todo el negocio', async () => {
        answers({});
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ask_outcome: false });
        const user = open(<OutcomeSettingsCard on />);
        await user.click(screen.getByRole('switch', { name: 'Preguntar «¿Cómo te fue?»' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/leads/settings', { ask_outcome: false }));
    });
});
