import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { BulkBar } from '../BulkBar';
import { MoveDialog } from '../MoveDialog';
import type { Stage } from '../types';
import { lostAccepted, lostBody, lostChange, lostLine, lostStart, lostTargets } from './lost';
import { LostReasonsCard } from './LostReasonsCard';
import { LostReportCard } from './LostReportCard';
import { LostWhy } from './LostWhy';
import { answers, open } from './testing';
import type { LostGroups, LostHint, LostReasonList, LostReport } from './types';

/* Por qué se pierden (0.92.0): se elige de una lista corta, ya marcado si se leyó en el chat, y el informe dice cuánto dinero cuesta cada motivo. */

const LOST: Stage = { key: 'lost', label: 'No compró', kind: 'lost' };
const list = (more: Partial<LostReasonList> = {}): LostReasonList => ({
    on: true,
    can_manage: true,
    max: 15,
    to_group: 0,
    reasons: [
        { key: 'price', label: 'Es caro', off: false, used: 4 },
        { key: 'no_answer', label: 'No volvió a contestar', off: false, used: 0 },
        { key: 'other', label: 'Otro', off: false, used: 1 },
        { key: 'too_far', label: 'Estamos lejos', off: true, used: 2 },
    ],
    ...more,
});
const said: LostHint = { key: 'price', label: 'Es caro', quote: 'me quedó muy por encima de lo que tenía', from: 'customer' };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo que se manda', () => {
    it('con la lista va el motivo y aparte el detalle; sin ella, el texto de siempre', () => {
        expect(lostBody({ key: 'price', detail: ' pidió descuento ' }, { on: true })).toEqual({ lost_reason_key: 'price', lost_reason: 'pidió descuento' });
        expect(lostBody({ key: 'price', detail: '' }, { on: false })).toEqual({ lost_reason: null });
        expect(lostStart(said)).toEqual({ key: 'price', detail: '' });
        expect(lostStart(null)).toEqual({ key: null, detail: '' });
        expect(lostLine({ lost_label: 'Es caro', lost_reason: 'pidió descuento' })).toBe('Es caro: pidió descuento');
        expect(lostLine({ lost_label: null, lost_reason: null })).toBeNull();
    });

    it('el cambio frente al periodo anterior solo si antes hubo alguno', () => {
        expect(lostChange(5, 3, true)).toEqual({ key: 'more', count: 2 });
        expect(lostChange(1, 3, true)).toEqual({ key: 'less', count: 2 });
        expect(lostChange(3, 3, true)).toEqual({ key: 'same', count: 0 });
        expect(lostChange(5, 0, false)).toBeNull();
    });
});

describe('al perder uno', () => {
    it('el motivo que se leyó ya viene marcado, con su frase, y se confirma con un toque', async () => {
        answers({ 'leads/lost-reasons': list() });
        const confirm = vi.fn();
        const user = open(<MoveDialog stage={LOST} initialValue={null} lostHint={said} onCancel={() => undefined} onConfirm={confirm} />);
        const dialog = await screen.findByRole('dialog');
        const caro = await within(dialog).findByRole('button', { name: 'Es caro' });
        expect(caro).toHaveAttribute('aria-pressed', 'true');
        expect(within(dialog).getByText('Dijo: «me quedó muy por encima de lo que tenía»')).toBeInTheDocument();
        // El que se quitó de la lista no se ofrece.
        expect(within(dialog).queryByRole('button', { name: 'Estamos lejos' })).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Marcar perdido' }));
        expect(confirm).toHaveBeenCalledWith(expect.objectContaining({ lost_reason_key: 'price', lost_reason: null }));
    });

    it('nunca es obligatorio: tocar el marcado lo quita', async () => {
        answers({ 'leads/lost-reasons': list() });
        const confirm = vi.fn();
        const user = open(<MoveDialog stage={LOST} initialValue={null} lostHint={{ ...said, quote: null, from: 'silence', key: 'no_answer' }} onCancel={() => undefined} onConfirm={confirm} />);
        const chip = await screen.findByRole('button', { name: 'No volvió a contestar' });
        expect(screen.getByText('No ha contestado lo último que le escribiste.')).toBeInTheDocument();
        await user.click(chip);
        expect(chip).toHaveAttribute('aria-pressed', 'false');
        expect(screen.queryByText('No ha contestado lo último que le escribiste.')).toBeNull();
        await user.type(screen.getByLabelText('Detalle'), 'Viaja en enero');
        await user.click(screen.getByRole('button', { name: 'Marcar perdido' }));
        expect(confirm).toHaveBeenCalledWith(expect.objectContaining({ lost_reason_key: null, lost_reason: 'Viaja en enero' }));
    });

    it('con la lista apagada se escribe como siempre', async () => {
        answers({ 'leads/lost-reasons': list({ on: false }) });
        const confirm = vi.fn();
        const user = open(<MoveDialog stage={LOST} initialValue={null} onCancel={() => undefined} onConfirm={confirm} />);
        await user.type(await screen.findByLabelText('Motivo'), 'Muy caro');
        await user.click(screen.getByRole('button', { name: 'Marcar perdido' }));
        expect(confirm.mock.calls[0]?.[0]).not.toHaveProperty('lost_reason_key');
        expect(confirm).toHaveBeenCalledWith(expect.objectContaining({ lost_reason: 'Muy caro' }));
    });

    it('uno que ya está perdido se corrige desde la ficha', async () => {
        answers({ 'leads/lost-reasons': list() });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        const user = open(<LostWhy lead={{ id: 'ld_1', lost_label: 'Es caro', lost_reason: 'pidió descuento', lost_reason_key: 'price' }} />);
        expect(screen.getByText('Es caro: pidió descuento')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Por qué se perdió' }));
        const dialog = await screen.findByRole('dialog');
        await user.click(await within(dialog).findByRole('button', { name: 'Otro' }));
        await user.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/lost-reason', { lost_reason_key: 'other', lost_reason: 'pidió descuento' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });
});

describe('mover varios', () => {
    it('pasan los completos y se ve cuáles quedaron y qué les falta', async () => {
        answers({ 'leads/lost-reasons': list(), 'leads/team': { data: [] } });
        const post = vi
            .spyOn(api, 'post')
            .mockResolvedValueOnce({ changed: 48, selected: 50, won: 0, left: [{ id: 'ld_7', name: 'Andrea Ruiz', missing: ['Presupuesto', 'Ciudad'] }, { id: 'ld_8', name: null, missing: ['Ciudad'] }], left_count: 2 })
            .mockResolvedValueOnce({ changed: 2, selected: 50, won: 0, left: [], left_count: 0 });
        const clear = vi.fn();
        const stages: Stage[] = [{ key: 'new', label: 'Nuevo', kind: 'open' }, { key: 'offer', label: 'Propuesta', kind: 'open' }, LOST];
        const ids = Array.from({ length: 50 }, (_, i) => `ld_${i}`);
        const focus = vi.spyOn(HTMLElement.prototype, 'focus');
        const user = open(<BulkBar selection={{ ids }} count={50} total={50} canSelectAll={false} stages={stages} onSelectAll={() => undefined} onClear={clear} />);
        await user.click(screen.getByRole('button', { name: 'Cambiar etapa' }));
        await user.selectOptions(screen.getByLabelText('Pasar a'), 'offer');
        await user.click(screen.getByRole('button', { name: 'Cambiar 50 leads' }));
        const dialog = await screen.findByRole('dialog', { name: '2 quedaron donde estaban' });
        expect(within(dialog).getByText('Se movieron 48. A los demás les falta un dato que pide «Propuesta».')).toBeInTheDocument();
        expect(within(dialog).getAllByRole('listitem').map((li) => li.textContent)).toEqual(['Andrea RuizLe falta: Presupuesto y Ciudad', expect.stringContaining('Le falta: Ciudad')]);
        // La lista empieza por el primero: el foco llega al botón sin bajarla.
        expect(within(dialog).getByRole('button', { name: 'Dejarlos ahí' })).toHaveFocus();
        expect(focus).toHaveBeenLastCalledWith({ preventScroll: true });
        await user.click(within(dialog).getByRole('button', { name: 'Moverlos sin esos datos' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/bulk', { ids, to_stage: 'offer', lost_reason: null, anyway: true });
        await waitFor(() => expect(clear).toHaveBeenCalled());
        expect(useToasts.getState().toasts).toHaveLength(1);
    });
});

const report = (more: Partial<LostReport> = {}): LostReport => ({
    on: true,
    total: { count: 6, value: '900000.00' },
    no_value: 1,
    before: { count: 2, value: '100000.00' },
    reasons: [
        { key: 'price', label: 'Es caro', count: 4, value: '900000.00', before: { count: 2, value: '100000.00' }, stage: { key: 'offer', label: 'Propuesta', count: 3 }, texts: [{ text: 'pidió descuento', count: 2 }] },
        { key: null, label: 'Sin clasificar', count: 2, value: '0.00', before: { count: 0, value: '0.00' }, stage: null, texts: [] },
    ],
    to_group: 0,
    tip: null,
    days: 30,
    currency: 'COP',
    can_manage: true,
    ...more,
});

describe('el informe', () => {
    it('dice cuánto dinero cuesta cada motivo, de dónde salen y abre esos leads', async () => {
        answers({ 'leads/lost?': report({ tip: { reason: 'no_answer', kind: 'follow_up', count: 4, share: 0.4 } }) });
        open(<LostReportCard days={30} pipeline="" />);
        const card = await screen.findByRole('list', { name: 'Por qué se pierden' });
        const [price, none] = within(card).getAllByRole('link');
        expect(price).toHaveAttribute('href', '/w/ws_1/leads?tab=lista&status=lost&reason=price&closed=30');
        expect(price).toHaveTextContent('4 perdidos · sobre todo desde «Propuesta» · 2 más que en el periodo anterior');
        expect(price).toHaveTextContent('Escribieron: «pidió descuento» (2)');
        expect(none).toHaveAttribute('href', '/w/ws_1/leads?tab=lista&status=lost&reason=none&closed=30');
        expect(screen.getByText(/900\.000 en 6 perdidos/)).toBeInTheDocument();
        expect(screen.getByText('4 más que en el periodo anterior · 1 no tenía valor: puede ser más dinero')).toBeInTheDocument();
        expect(screen.getByText(/^El 40\s?% no volvió a contestar/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver el seguimiento' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=atiende&parte=seguimiento');
    });

    it('lo escrito a mano se agrupa ahí mismo, sin ir a Ajustes', async () => {
        answers({
            'leads/lost?': report({ to_group: 9 }),
            'leads/lost-reasons': list({ to_group: 9 }),
            'leads/lost-reasons/groups': { total: 9, groups: [{ key: 'price', label: 'Es caro', count: 9, texts: [{ text: 'muy caro', count: 9 }] }], rest: [], rest_more: 0, batches: [] },
        });
        const user = open(<LostReportCard days={30} pipeline="" />);
        await user.click(await screen.findByRole('button', { name: 'Agruparlos' }));
        const dialog = await screen.findByRole('dialog', { name: 'Motivos escritos a mano' });
        expect(await within(dialog).findByRole('button', { name: 'Agrupar 9' })).toBeInTheDocument();
    });

    it('apagada, invita a usar la lista y no muestra barras', async () => {
        answers({ 'leads/lost?': report({ on: false, reasons: [{ key: null, label: 'Sin clasificar', count: 6, value: '0.00', before: { count: 0, value: '0.00' }, stage: null, texts: [{ text: 'Muy caro', count: 3 }] }] }) });
        const put = vi.spyOn(api, 'put').mockResolvedValue(list());
        const user = open(<LostReportCard days={30} pipeline="" />);
        await user.click(await screen.findByRole('button', { name: 'Usar la lista' }));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/leads/lost-reasons', { on: true });
        expect(screen.queryByRole('list', { name: 'Por qué se pierden' })).toBeNull();
        expect(screen.getByText('Escribieron: «Muy caro» (3)')).toBeInTheDocument();
    });
});

describe('la lista en Ajustes', () => {
    it('se cambia el nombre, se quita y se agrega; «Otro» se queda', async () => {
        answers({ 'leads/lost-reasons': list() });
        const put = vi.spyOn(api, 'put').mockResolvedValue(list());
        const user = open(<LostReasonsCard />);
        const first = await screen.findByLabelText('Motivo 1');
        await user.clear(first);
        await user.type(first, 'Se le salió del presupuesto');
        await user.click(screen.getByRole('button', { name: 'Quitar «No volvió a contestar»' }));
        await user.click(screen.getByRole('button', { name: 'Agregar un motivo' }));
        expect(screen.getByLabelText('Motivo 2')).toHaveFocus();
        await user.type(screen.getByLabelText('Motivo 2'), 'Quería entrega hoy');
        expect(screen.getByRole('button', { name: 'Quitar «Otro»' })).toBeDisabled();
        await user.click(screen.getByText('1 que ya no se elige'));
        await user.click(screen.getByRole('button', { name: 'Volver a usar «Estamos lejos»' }));
        await user.click(screen.getByRole('button', { name: 'Guardar la lista' }));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/leads/lost-reasons', {
            on: true,
            reasons: [{ key: 'price', label: 'Se le salió del presupuesto' }, { label: 'Quería entrega hoy' }, { key: 'too_far', label: 'Estamos lejos' }, { key: 'other', label: 'Otro' }],
        });
    });

    const groups: LostGroups = {
        total: 9,
        groups: [{ key: 'price', label: 'Es caro', count: 6, texts: [{ text: 'muy caro', count: 5 }, { text: 'no vio el precio', count: 1 }] }],
        rest: [{ text: 'se fue de viaje', count: 3 }],
        rest_more: 0,
        batches: [],
    };

    it('lo escrito a mano se agrupa cuando alguien dice que sí, y se deshace', async () => {
        answers({ 'leads/lost-reasons': list({ to_group: 9 }), 'leads/lost-reasons/groups': groups });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...groups, total: 1, groups: [], rest: [{ text: 'no vio el precio', count: 1 }], batches: [{ id: '01B', count: 8, at: '2027-11-23T15:00:00Z' }], changed: 8 });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ...groups, changed: 8 });
        const user = open(<LostReasonsCard />);
        await user.click(await screen.findByRole('button', { name: 'Revisar y agrupar' }));
        const dialog = await screen.findByRole('dialog', { name: 'Motivos escritos a mano' });
        // Uno que se leyó mal se deja como está; otro que no se parecía a ninguno se elige.
        await user.click(await within(dialog).findByRole('button', { name: /^Motivo de «no vio el precio»/ }));
        await user.click(await screen.findByRole('menuitemradio', { name: 'Dejarlo como está' }));
        await user.click(within(dialog).getByRole('button', { name: /^Motivo de «se fue de viaje»/ }));
        await user.click(await screen.findByRole('menuitemradio', { name: 'Otro' }));
        await user.click(within(dialog).getByRole('button', { name: 'Agrupar 8' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/lost-reasons/groups', {
            groups: [
                { key: 'price', texts: ['muy caro'] },
                { key: 'other', texts: ['se fue de viaje'] },
            ],
        });
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('8 ya tienen su motivo'));
        await user.click(await within(dialog).findByRole('button', { name: /^Deshacer: 8 el / }));
        expect(remove).toHaveBeenCalledWith('/api/w/ws_1/leads/lost-reasons/groups/01B');
    });

    it('cada texto empieza en el motivo propuesto', () => {
        const to = lostTargets(groups);
        expect(to).toEqual({ 'muy caro': 'price', 'no vio el precio': 'price' });
        expect(lostAccepted(groups, to)).toEqual({ groups: [{ key: 'price', texts: ['muy caro', 'no vio el precio'] }], count: 6 });
    });
});
