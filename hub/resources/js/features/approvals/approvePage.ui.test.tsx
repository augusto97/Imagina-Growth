import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import { api, ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ApprovePage } from './ApprovePage';
import { copy, request, show } from './testing';
import type { ApprovalRequest } from './types';

/* Aprobar dentro de la app (0.94.0): quien aprueba ve lo mismo que en el enlace y responde ahí mismo; quien la pidió, en qué va. */

let data: ApprovalRequest;
let post: MockInstance<typeof api.post>;
const open = (abilities?: Parameters<typeof show>[1]) => show(<ApprovePage />, { at: '/w/ws_1/aprobar/apq_1', ...abilities });
const mine = (over: Partial<ApprovalRequest> = {}) => request({ channel: 'app', to_me: true, can_answer: true, share: null, ...over });
const finger = (n: number) => String(n).repeat(64);
const second = copy({ id: 'aqi_2', campaign: { id: 'cmp_2', name: 'Correo del 12', status: 'draft' }, fingerprint: finger(2) });

beforeAll(async () => {
    await loadTexts(['approvals', 'campaigns', 'templates', 'contacts']);
});
beforeEach(() => {
    data = mine();
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(data));
    post = vi.spyOn(api, 'post');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Aprobar en la app', () => {
    it('muestra el mensaje, a cuántas personas, cuándo y cuánto cuesta, y al aprobar manda la huella de lo que se ve', async () => {
        const user = userEvent.setup();
        open();
        expect(await screen.findByRole('heading', { name: '¿Apruebas esta campaña?' })).toBeTruthy();
        expect(screen.getByText(/Camila Rojas te la pidió/)).toBeTruthy();
        expect(screen.getByText('Unas 1.240 personas')).toBeTruthy();
        expect(screen.getByText('Unos $248.000')).toBeTruthy();
        expect(screen.getByText('rebajas').tagName).toBe('STRONG');
        expect(screen.getByRole('img', { name: 'Imagen del mensaje' }).getAttribute('src')).toBe('https://ejemplo.com/foto.jpg');
        expect(screen.getByText('El botón «Ver la tienda» lleva a ejemplo.com/tienda')).toBeTruthy();
        expect(screen.getByText('Al aprobarla, sale sola en su fecha.')).toBeTruthy();

        const done = mine({ can_answer: false, items: [copy({ status: 'approved', fingerprint: null, answered_at: '2027-01-05T15:00:00Z', answered_name: 'Camila Rojas', outcome: 'scheduled' })] });
        post.mockResolvedValue({ ...done, results: { aqi_1: 'done' } });
        await user.click(screen.getByRole('button', { name: 'Aprobar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals/apq_1/answer', { approve: { aqi_1: 'f'.repeat(64) } });
        expect(await screen.findByText('Camila Rojas la aprobó')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Aprobar' })).toBeNull();
        expect(useToasts.getState().toasts[0]?.title).toBe('Listo, quedó aprobada');
    });

    it('sin fecha dice que empieza a salir, aunque el grupo o el texto tengan números', async () => {
        data = mine({ items: [copy({ dated: false, facts: [{ key: 'when', label: 'Cuándo', value: 'Apenas la apruebes', notes: ['Hoy entre las 8:00 a. m. y las 8:00 p. m.'] }] })] });
        open();
        expect(await screen.findByText('Al aprobarla, empieza a salir.')).toBeTruthy();
    });

    it('pedir un cambio exige decir cuál', async () => {
        const user = userEvent.setup();
        open();
        await user.click(await screen.findByRole('button', { name: 'Pedir un cambio' }));
        const dialog = within(screen.getByRole('dialog'));
        await user.click(dialog.getByRole('button', { name: 'Pedir el cambio' }));
        expect(post).not.toHaveBeenCalled();
        expect(dialog.getByText('Escribe qué quieres cambiar.')).toBeTruthy();
        post.mockResolvedValue({ ...mine({ can_answer: false, items: [copy({ status: 'changes', fingerprint: null, comment: 'Que diga 20 %', answered_at: '2027-01-05T15:00:00Z', answered_name: 'Camila Rojas' })] }), results: { aqi_1: 'done' } });
        await user.type(dialog.getByLabelText('¿Qué quieres cambiar?'), 'Que diga 20 %');
        await user.click(dialog.getByRole('button', { name: 'Pedir el cambio' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals/apq_1/answer', { change: 'aqi_1', seen: 'f'.repeat(64), comment: 'Que diga 20 %' });
        expect(await screen.findByText('«Que diga 20 %»')).toBeTruthy();
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('varias juntas: cada una con lo suyo, y las que faltan de una vez', async () => {
        const user = userEvent.setup();
        data = mine({ items: [copy({ fingerprint: finger(1) }), second, copy({ id: 'aqi_3', campaign: { id: 'cmp_3', name: 'Ya aprobada', status: 'scheduled' }, status: 'approved', fingerprint: null, answered_at: '2027-01-05T15:00:00Z', answered_name: 'Camila Rojas' })] });
        open();
        expect(await screen.findByRole('heading', { name: '2 campañas esperan tu aprobación' })).toBeTruthy();
        expect(screen.getAllByRole('button', { name: /^Aprobar «/ })).toHaveLength(2);
        post.mockResolvedValue({ ...data, results: { aqi_1: 'done', aqi_2: 'done' } });
        await user.click(screen.getByRole('button', { name: 'Aprobar las 2 que faltan' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals/apq_1/answer', { approve: { aqi_1: finger(1), aqi_2: finger(2) } });
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Listo, quedaron aprobadas'));
    });

    it('después de responder una pasa a la siguiente que espera', async () => {
        const user = userEvent.setup();
        data = mine({ items: [copy({ fingerprint: finger(1) }), second] });
        open();
        const after = mine({ items: [copy({ status: 'approved', fingerprint: null, answered_at: '2027-01-05T15:00:00Z', answered_name: 'Camila Rojas', outcome: 'scheduled' }), second] });
        post.mockResolvedValue({ ...after, results: { aqi_1: 'done' } });
        await user.click((await screen.findAllByRole('button', { name: /^Aprobar «/ }))[0] as HTMLElement);
        await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('heading', { name: 'Correo del 12' })));
    });

    it('si la cambiaron mientras la veía, no queda aprobada y se le dice', async () => {
        const user = userEvent.setup();
        post.mockResolvedValue({ ...mine({ can_answer: false, items: [copy({ status: 'outdated', fingerprint: null, changed: 'el mensaje' })] }), results: { aqi_1: 'changed' } });
        open();
        await user.click(await screen.findByRole('button', { name: 'Aprobar' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Cambiaron esta campaña mientras la veías: no quedó aprobada'));
        expect(await screen.findByText(/Cambió el mensaje después de pedirla/)).toBeTruthy();
    });

    it('quien la pidió ve en qué va y la puede volver a mandar, sin botones para aprobarla', async () => {
        data = request();
        open();
        expect(await screen.findByRole('heading', { name: 'Falta que Laura la apruebe' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Aprobar' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Volver a mandar' })).toBeTruthy();
    });

    it('un pedido que ya no existe, o que es de otra persona, lo dice y no deja la pantalla vacía', async () => {
        vi.spyOn(api, 'get').mockRejectedValue(new ApiError(404, 'not_found', 'x'));
        open();
        expect(await screen.findByRole('heading', { name: 'Este pedido ya no está' })).toBeTruthy();
        cleanup();
        vi.spyOn(api, 'get').mockRejectedValue(new ApiError(403, 'forbidden', 'x'));
        open({ abilities: ['viewWorkspace'] });
        expect(await screen.findByRole('heading', { name: 'Se la pidieron a otra persona' })).toBeTruthy();
    });
});
