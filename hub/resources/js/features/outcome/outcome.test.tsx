import { act, cleanup, screen, waitFor, within } from '@testing-library/react';
import i18n from 'i18next';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { api, ApiError } from '@/lib/api';
import { toast, useToasts } from '@/stores/toast';
import { answers, open, workspace } from '@/features/leads/close/testing';
import { missedInARow, questionOf, whenText } from './logic';
import { OutcomeHost } from './OutcomeHost';
import { OutcomeQuestions } from './OutcomeQuestions';
import { askHowItWent, useOutcome, useOutcomePrefs } from './store';
import type { OutcomeAsk } from './types';

const t = i18n.t.bind(i18n);
const NOW = new Date('2027-11-23T15:30:00Z'); // martes, 10:30 a. m. en Bogotá
const again = { answered: '2027-11-24T15:30:00Z', no_answer: '2027-11-24T15:30:00Z', will_tell: '2027-11-26T15:30:00Z', other: '2027-11-24T15:30:00Z' };

function ask(more: Partial<OutcomeAsk> = {}): OutcomeAsk {
    return { key: 'task:ltk_1', kind: 'call', title: 'Llamar a Ana', person: { id: 'ct_1', name: 'Ana Ruiz' }, lead: 'ld_1', outcome: null, known: false, misses: 0, again, ...more };
}

const told = (next: string | null = null) => ({ task: { id: 'ltk_1' }, next: next === null ? null : { id: 'ltk_2', due_at: next } });

beforeEach(() => {
    vi.useFakeTimers({ now: NOW, shouldAdvanceTime: true });
    useOutcome.setState({ open: null, busy: false, told: false, skipped: 0, said: '' });
    useOutcomePrefs.setState({ off: false });
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('¿Cómo te fue?', () => {
    it('dice la fecha como la diría una persona', () => {
        const when = (iso: string) => whenText(iso, 'es-CO', 'America/Bogota', NOW, t).replace(/\s/g, ' ');
        expect(when('2027-11-23T20:00:00Z')).toBe('hoy, 3:00 p. m.');
        expect(when('2027-11-24T15:30:00Z')).toBe('mañana, 10:30 a. m.');
        expect(when('2027-11-29T15:30:00Z')).toBe('el lunes 29, 10:30 a. m.');
        // A las 8 p. m. de Bogotá ya es otro día en UTC: «mañana» es el del negocio.
        expect(whenText('2027-11-24T14:00:00Z', 'es-CO', 'America/Bogota', new Date('2027-11-24T01:00:00Z'), t).replace(/\s/g, ' ')).toBe('mañana, 9:00 a. m.');
    });

    it('cuenta las veces seguidas sin respuesta, y de una llamada de WhatsApp dice si contestaron', () => {
        expect(missedInARow('no_answer', 1)).toBe(2);
        expect(missedInARow('answered', 4)).toBe(0);
        expect(missedInARow(null, 4)).toBe(0);
        expect(questionOf(ask(), t)).toBe('¿Cómo te fue con Ana Ruiz?');
        expect(questionOf(ask({ person: { id: 'ct_1', name: null } }), t)).toBe('¿Cómo te fue con esta persona?');
        expect(questionOf(ask({ known: true, outcome: 'no_answer' }), t)).toBe('Ana Ruiz no contestó');
        expect(questionOf(ask({ known: true, outcome: 'answered' }), t)).toBe('Hablaste con Ana Ruiz');
    });

    it('empieza con una sola pregunta: qué sigue sale al contestarla, y el lector de pantalla lo dice', async () => {
        vi.spyOn(api, 'post').mockResolvedValue(told());
        const user = open(<OutcomeQuestions ask={ask()} titleId="q" onClose={vi.fn()} />);
        expect(screen.queryByRole('group', { name: '¿Qué sigue?' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Contestó' }));
        expect(within(screen.getByRole('group', { name: '¿Qué sigue?' })).getAllByRole('button').map((b) => b.textContent.replace(/\s/g, ' '))).toEqual([
            'Volver a llamar mañana, 10:30 a. m.',
            'Otra hora',
            'Escribirle',
            'Agendar',
            'Nada más',
        ]);
        expect(useOutcome.getState().said).toBe('¿Qué sigue?');
        cleanup();
        // De una llamada ya se sabe si contestaron.
        open(<OutcomeQuestions ask={ask({ known: true, outcome: 'no_answer' })} titleId="q" onClose={vi.fn()} />);
        expect(screen.getByRole('group', { name: '¿Qué sigue?' })).toBeTruthy();
    });

    it('en dos toques queda dicho cómo le fue y cuándo volver a llamar, con «Deshacer»', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(told(again.no_answer));
        const undo = vi.spyOn(toast, 'undo');
        const close = vi.fn();
        const user = open(<OutcomeQuestions ask={ask()} titleId="q" onClose={close} />);
        await user.click(screen.getByRole('button', { name: 'No contestó' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/outcome', { key: 'task:ltk_1', outcome: 'no_answer' });
        expect(close).not.toHaveBeenCalled();
        await user.click(await screen.findByRole('button', { name: /^Volver a llamar mañana, 10:30/ }));
        await waitFor(() => expect(close).toHaveBeenCalledTimes(1));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/outcome', { key: 'task:ltk_1', outcome: 'no_answer', next: 'call', at: again.no_answer });
        expect(String(undo.mock.calls[0]?.[0])).toMatch(/^La llamada quedó para mañana, 10:30/);
        act(() => undo.mock.calls[0]?.[2]());
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/outcome', { key: 'task:ltk_1', next: 'none' }));
    });

    it('a quien quedó de avisar se le propone más adelante, y se puede poner otra hora', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(told());
        const user = open(<OutcomeQuestions ask={ask()} titleId="q" onClose={vi.fn()} />);
        await user.click(screen.getByRole('button', { name: 'Quedó de avisar' }));
        expect(await screen.findByRole('button', { name: /^Volver a llamar el viernes 26, 10:30/ })).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Otra hora' }));
        const day = screen.getByLabelText<HTMLInputElement>('Día');
        expect(day.value).toBe('2027-11-26');
        await user.clear(day);
        await user.type(day, '2027-11-30');
        await user.clear(screen.getByLabelText('Hora'));
        await user.type(screen.getByLabelText('Hora'), '15:00');
        await user.click(screen.getByRole('button', { name: 'Dejarla a esa hora' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/outcome', { key: 'task:ltk_1', outcome: 'will_tell', next: 'call', at: '2027-11-30T20:00:00Z' }));
    });

    it('una hora que ya pasó no se puede elegir', async () => {
        const user = open(<OutcomeQuestions ask={ask({ outcome: 'answered' })} titleId="q" onClose={vi.fn()} />);
        await user.click(screen.getByRole('button', { name: 'Otra hora' }));
        await user.clear(screen.getByLabelText('Día'));
        await user.type(screen.getByLabelText('Día'), '2027-11-23');
        await user.clear(screen.getByLabelText('Hora'));
        await user.type(screen.getByLabelText('Hora'), '08:00');
        expect(screen.getByText('Esa hora ya pasó.')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Dejarla a esa hora' }).disabled).toBe(true);
    });

    it('si ya van varias sin contestar, primero propone escribirle, con el mensaje listo', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) =>
            Promise.resolve(
                url.endsWith('/today/suggest')
                    ? { text: 'Hola Ana, te llamé hoy. ¿A qué hora te sirve?', source: 'ai', reach: { mode: 'text', channel: 'whatsapp', reason: null } }
                    : url.endsWith('/today/send')
                      ? { status: 'queued', mode: 'text', channel: 'whatsapp', until: null, reason: null }
                      : told(),
            ),
        );
        const close = vi.fn();
        const user = open(<OutcomeQuestions ask={ask({ misses: 1 })} titleId="q" onClose={close} />);
        const next = () => within(screen.getByRole('group', { name: '¿Qué sigue?' })).getAllByRole('button').map((b) => b.textContent);
        await user.click(screen.getByRole('button', { name: 'Quedó de avisar' }));
        expect(next()[0]).toMatch(/^Volver a llamar/);
        await user.click(screen.getByRole('button', { name: 'No contestó' }));
        expect(next()[0]).toBe('Escribirle');
        expect(screen.getByText('Ya van 2 veces seguidas sin contestar: un mensaje puede servir más.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Escribirle' }));
        const box = await screen.findByLabelText<HTMLTextAreaElement>('Mensaje');
        await waitFor(() => expect(box.value).toContain('te llamé hoy'));
        await user.click(screen.getByRole('button', { name: 'Enviar por WhatsApp' }));
        await waitFor(() => expect(close).toHaveBeenCalled());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/today/send', expect.objectContaining({ key: 'task:ltk_1', text: 'Hola Ana, te llamé hoy. ¿A qué hora te sirve?' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/outcome', { key: 'task:ltk_1', outcome: 'no_answer', next: 'write' }));
    });

    it('de una llamada de WhatsApp solo pregunta qué sigue; cerrar sin contestar no guarda nada', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(told());
        const close = vi.fn();
        const user = open(<OutcomeQuestions ask={ask({ key: 'call:call_1', title: null, known: true, outcome: 'answered' })} titleId="q" onClose={close} />);
        expect(screen.queryByRole('button', { name: 'Contestó' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Cerrar sin contestar' }));
        expect(close).toHaveBeenCalledTimes(1);
        expect(post).not.toHaveBeenCalled();
    });

    it('si no se pudo guardar, vuelve a como estaba y lo dice', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(500, 'server', 'x'));
        const error = vi.spyOn(toast, 'error');
        const user = open(<OutcomeQuestions ask={ask()} titleId="q" onClose={vi.fn()} />);
        await user.click(screen.getByRole('button', { name: 'Contestó' }));
        await waitFor(() => expect(error).toHaveBeenCalled());
        expect(screen.getByRole('button', { name: 'Contestó' }).getAttribute('aria-pressed')).toBe('false');
    });

    it('marcar varias seguidas deja la última, y no le borra a nadie lo que está escribiendo', async () => {
        let first: (v: unknown) => void = () => undefined;
        vi.spyOn(api, 'get').mockImplementation((url: string) => (url.endsWith('ltk_1') ? new Promise((done) => (first = done)) : Promise.resolve({ ask: ask({ key: 'task:ltk_2' }) })));
        const one = askHowItWent('ws_1', 'task=ltk_1');
        expect(await askHowItWent('ws_1', 'task=ltk_2')).toBe(true);
        first({ ask: ask() });
        expect(await one).toBe(false);
        expect(useOutcome.getState().open?.ask.key).toBe('task:ltk_2');
        useOutcome.getState().setBusy(true);
        expect(await askHowItWent('ws_1', 'task=ltk_3')).toBe(false);
    });

    it('sin red no estorba, y «No preguntarme más» deja de pedirlo hasta que se vuelva a prender', async () => {
        const get = vi.spyOn(api, 'get').mockRejectedValue(new ApiError(0, 'network', 'x'));
        expect(await askHowItWent('ws_1', 'task=ltk_1')).toBe(false);
        expect(get).toHaveBeenCalledTimes(1);
        const undo = vi.spyOn(toast, 'undo');
        const close = vi.fn();
        const user = open(<OutcomeQuestions ask={ask()} titleId="q" onClose={close} />);
        await user.click(screen.getByRole('button', { name: 'No preguntarme más' }));
        expect(close).toHaveBeenCalled();
        expect(undo.mock.calls[0]?.[3]).toBe('Lo vuelves a prender en las tareas de cualquier venta.');
        expect(await askHowItWent('ws_1', 'task=ltk_1')).toBe(false);
        expect(get).toHaveBeenCalledTimes(1);
        act(() => undo.mock.calls[0]?.[2]());
        expect(useOutcomePrefs.getState().off).toBe(false);
    });

    it('la ventana de la esquina no le quita el foco a nadie: se llega con F8 y al cerrarla se vuelve', async () => {
        answers({ 'leads/outcome?task=ltk_1': { ask: ask() } });
        const user = open(
            <>
                <button type="button">Hecho</button>
                <OutcomeHost />
            </>,
        );
        const done = screen.getByRole('button', { name: 'Hecho' });
        done.focus();
        await act(async () => {
            await askHowItWent('ws_1', 'task=ltk_1');
        });
        await screen.findByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' });
        expect(document.activeElement).toBe(done);
        await waitFor(() => expect(screen.getByRole('status').textContent).toBe('¿Cómo te fue con Ana Ruiz? Con F8 llegas a la pregunta.'));
        await user.keyboard('{F8}');
        expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Contestó' }));
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' })).toBeNull();
        expect(document.activeElement).toBe(done);
        expect(screen.getByRole('status').textContent).toBe('');
    });

    it('a quien la cierra varias veces sin contestar le ofrece dejar de preguntar, una vez', async () => {
        vi.spyOn(api, 'post').mockResolvedValue(told());
        const undo = vi.spyOn(toast, 'undo');
        const user = open(<OutcomeHost />);
        const next = async (n: number) => {
            act(() => void useOutcome.getState().show('ws_1', ask({ key: `task:ltk_${n}` })));
            await screen.findByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' });
        };
        const shut = () => user.click(screen.getByRole('button', { name: 'Cerrar sin contestar' }));
        // Marcar otra sin contestar la anterior también cuenta.
        await next(1);
        await next(2);
        await shut();
        expect(undo).not.toHaveBeenCalled();
        await next(3);
        await shut();
        expect(undo).toHaveBeenCalledTimes(1);
        expect(undo.mock.calls[0]?.[0]).toBe('¿Dejamos de preguntarte cómo te fue?');
        act(() => undo.mock.calls[0]?.[2]());
        expect(useOutcomePrefs.getState().off).toBe(true);
        await next(4);
        await shut();
        expect(undo.mock.calls.filter((c) => c[0] === '¿Dejamos de preguntarte cómo te fue?')).toHaveLength(1);
    });

    it('a quien contesta no se le ofrece', async () => {
        vi.spyOn(api, 'post').mockResolvedValue(told());
        const undo = vi.spyOn(toast, 'undo');
        const user = open(<OutcomeHost />);
        for (const n of [1, 2, 3, 4]) {
            act(() => void useOutcome.getState().show('ws_1', ask({ key: `task:ltk_${n}` })));
            await screen.findByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' });
            await user.click(screen.getByRole('button', { name: 'Contestó' }));
            await user.click(screen.getByRole('button', { name: 'Cerrar' }));
        }
        expect(undo).not.toHaveBeenCalled();
    });

    it('en «Hoy» sale del lado de la lista, no encima de «Hecho»', async () => {
        const rect = vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({ left: 240, right: 1366, top: 0, bottom: 650, width: 1126, height: 650, x: 240, y: 0, toJSON: () => ({}) });
        vi.spyOn(api, 'get').mockResolvedValue({ ask: ask() });
        open(
            <main id="igr-main">
                <OutcomeHost />
            </main>,
        );
        await act(async () => {
            await askHowItWent('ws_1', 'task=ltk_1', 'start');
        });
        const box = await screen.findByRole('region', { name: '¿Cómo te fue con Ana Ruiz?' });
        expect(box.style.getPropertyValue('--igr-start')).toBe('272px');
        expect(box.style.getPropertyValue('--igr-lift')).toBe('0px');
        rect.mockRestore();
    });

    it('en otro negocio no sale', async () => {
        useOutcome.setState({ open: { ws: 'ws_2', ask: ask(), side: 'end' } });
        open(<OutcomeHost />, workspace);
        await act(() => Promise.resolve());
        expect(screen.queryByRole('region')).toBeNull();
    });
});

