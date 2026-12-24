import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import { api, ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { AskApprovalDialog } from './AskApprovalDialog';
import { options, request, show } from './testing';
import type { ApprovalRequest, ApprovalShare, AskCampaign, AskOptions } from './types';

/* Pedir la aprobación de una campaña (0.94.0): a quién, qué pasa cuando la apruebe y con qué se le manda. */

let answer: AskOptions;
let post: MockInstance<typeof api.post>;
const onClose = vi.fn();

const open = (props: Partial<Parameters<typeof AskApprovalDialog>[0]> = {}) => show(<AskApprovalDialog campaigns={['cmp_1']} onClose={onClose} {...props} />);
const send = () => screen.getByRole('button', { name: 'Pedir aprobación' });

beforeAll(async () => {
    await loadTexts(['approvals', 'campaigns', 'templates']);
});
beforeEach(() => {
    answer = options();
    onClose.mockReset();
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(answer));
    post = vi.spyOn(api, 'post').mockResolvedValue(request() satisfies ApprovalRequest);
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Pedir la aprobación', () => {
    it('propone a la última persona a la que se le pidió, y al mandarla dice por dónde le llegó', async () => {
        const user = userEvent.setup();
        open();
        expect(await screen.findByRole('radio', { name: /Laura Gómez/ })).toHaveProperty('checked', true);
        expect(screen.getByText('laura@ejemplo.com')).toBeTruthy();
        // Quien es de la agencia lo dice: que apruebe la agencia no es que apruebe el cliente.
        expect(screen.getByRole('radio', { name: /Marta Vélez.*De la agencia/ })).toBeTruthy();
        expect(screen.getByRole('radio', { name: /Que salga sola en su fecha/ })).toHaveProperty('checked', true);
        await user.click(send());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals', { campaigns: ['cmp_1'], to: { name: 'Laura Gómez', channel: 'email', contact: 'laura@ejemplo.com' }, on_approve: 'send' });
        expect(await screen.findByRole('heading', { name: 'Falta que Laura la apruebe' })).toBeTruthy();
        expect(screen.getByText('Le mandamos el enlace a laura@ejemplo.com.')).toBeTruthy();
        expect(screen.getByRole('button', { name: /Copiar enlace/ })).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Listo' }));
        expect(onClose).toHaveBeenCalled();
    });

    it.each([
        ['la dirección de su panel, donde se ve su sesión', { share: request().share && { ...(request().share as ApprovalShare), link: `${window.location.origin}/p/wpk_1/aprobar/clave` } }, true],
        ['el dominio propio del negocio, donde no se ve', {}, false],
        ['su panel, y además aprueba en este negocio', { can_answer: true, share: request().share && { ...(request().share as ApprovalShare), link: `${window.location.origin}/p/wpk_1/aprobar/clave` } }, false],
    ])('dice que quien la pide solo la ve si el enlace es de %s', async (_, over, says) => {
        const user = userEvent.setup();
        post.mockResolvedValue(request(over));
        open();
        await user.click(await screen.findByRole('button', { name: 'Pedir aprobación' }));
        const then = await screen.findByText(/^Cuando responda te avisamos en la app\./);
        expect(then.textContent.includes('Si abres tú el enlace, solo lo ves: quien responde es Laura.')).toBe(says);
    });

    it('a otra persona sin cuenta: su nombre y su WhatsApp, y el mensaje queda listo para mandarlo', async () => {
        const user = userEvent.setup();
        const whatsapp = 'https://wa.me/573001234567?text=Hola';
        post.mockResolvedValue(request({ channel: 'whatsapp', sent_at: null, who: 'Rosa', share: { link: 'https://growth.test/x', contact: '+57 300 123 4567', text: 'Hola, Rosa. Te dejé lista una campaña', whatsapp } }));
        open();
        await user.click(await screen.findByRole('radio', { name: /Otra persona, sin cuenta/ }));
        await user.type(screen.getByLabelText('Su nombre'), 'Rosa Díaz');
        await user.type(screen.getByLabelText('Su WhatsApp'), '300 123 4567');
        await user.click(screen.getByRole('radio', { name: /Que me avise y yo la programo/ }));
        await user.click(send());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals', { campaigns: ['cmp_1'], to: { name: 'Rosa Díaz', channel: 'whatsapp', contact: '300 123 4567' }, on_approve: 'notify' });
        const link = await screen.findByRole('link', { name: /Abrir WhatsApp/ });
        expect(link.getAttribute('href')).toBe(whatsapp);
        expect(link.getAttribute('target')).toBe('_blank');
        expect(screen.getByText('Hola, Rosa. Te dejé lista una campaña')).toBeTruthy();
        expect(screen.getByRole('button', { name: /Copiar mensaje/ })).toBeTruthy();
    });

    it('si falta algo o el contacto no sirve, lo dice en su campo y no se pierde lo escrito', async () => {
        const user = userEvent.setup();
        post.mockRejectedValue(new ApiError(422, 'validation', 'x', { 'to.contact': 'Ese WhatsApp no parece correcto. Escríbelo con el código del país: +57 300 123 4567.' }));
        open();
        await user.click(await screen.findByRole('radio', { name: /Otra persona, sin cuenta/ }));
        await user.click(send());
        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('Escribe el nombre de quien la aprueba.')).toBeTruthy();
        await user.type(screen.getByLabelText('Su nombre'), 'Rosa');
        await user.type(screen.getByLabelText('Su WhatsApp'), '12');
        await user.click(send());
        await waitFor(() => expect(screen.getByLabelText('Su WhatsApp').getAttribute('aria-invalid')).toBe('true'));
        expect(screen.getByText(/Ese WhatsApp no parece correcto/)).toBeTruthy();
        expect(screen.getByLabelText<HTMLInputElement>('Su nombre').value).toBe('Rosa');
    });

    it('avisa si no va a haber recordatorio y si Meta todavía no aprueba el mensaje', async () => {
        answer = options({ campaigns: [{ ...(options().campaigns[0] as AskCampaign), reminder: false, waits_meta: true }] });
        open();
        expect(await screen.findByText(/Falta menos de un día para la fecha: no habrá recordatorio/)).toBeTruthy();
        expect(screen.getByText(/Meta todavía está revisando el mensaje de WhatsApp/)).toBeTruthy();
    });

    it('sin fecha, al aprobarla empieza a salir', async () => {
        answer = options({ campaigns: [{ ...(options().campaigns[0] as AskCampaign), dated: false }] });
        open();
        expect(await screen.findByRole('radio', { name: /Que empiece a salir/ })).toBeTruthy();
        expect(screen.queryByText(/no habrá recordatorio/)).toBeNull();
    });

    it('si a la campaña le falta algo, dice qué y no deja pedirla', async () => {
        answer = options({ campaigns: [{ ...(options().campaigns[0] as AskCampaign), problem: 'La fecha ya pasó. Elige otra.' }] });
        open();
        expect(await screen.findByText('La fecha ya pasó. Elige otra.')).toBeTruthy();
        expect(send()).toHaveProperty('disabled', true);
    });

    it('con la regla prendida solo se le puede pedir a quien aprueba en el negocio', async () => {
        answer = options({ required: true, only_these: true, guests: [], people: [options().people[0] as AskOptions['people'][number]] });
        open();
        expect(await screen.findByRole('radio', { name: /Pedro Páez/ })).toHaveProperty('checked', true);
        expect(screen.queryByRole('radio', { name: /Otra persona/ })).toBeNull();
        expect(screen.getByText('En este negocio las campañas las aprueban estas personas.')).toBeTruthy();
    });

    it('sin nadie más en el equipo, empieza por escribir a quién', async () => {
        answer = options({ guests: [], people: [] });
        open();
        expect(await screen.findByLabelText('Su nombre')).toBeTruthy();
    });

    it('con un equipo grande no llena la pantalla de nombres: se elige de una lista', async () => {
        const user = userEvent.setup();
        answer = options({ guests: [], people: Array.from({ length: 9 }, (_, i) => ({ id: `usr_${i + 2}`, name: `Persona ${i + 2}`, email: `p${i + 2}@cafe.co`, role: 'agent', agency: false })) });
        open();
        await user.click(await screen.findByRole('radio', { name: /Alguien del equipo/ }));
        const list = screen.getByRole('combobox', { name: 'Persona del equipo' });
        expect(within(list).getAllByRole('option')).toHaveLength(9);
        await user.selectOptions(list, 'usr_7');
        await user.click(send());
        expect(post.mock.calls[0]?.[1]).toMatchObject({ to: { user: 'usr_7' } });
    });

    it('si el correo no salió, lo dice y deja el enlace para mandarlo a mano', async () => {
        const user = userEvent.setup();
        post.mockResolvedValue(request({ sent_at: null }));
        open();
        await screen.findByRole('radio', { name: /Laura Gómez/ });
        await user.click(send());
        expect(await screen.findByText('No pudimos mandarle el correo. Copia el enlace y mándaselo tú.')).toBeTruthy();
    });

    it('al cambiar de persona avisa que el enlace de antes deja de servir', async () => {
        open({ changingFrom: 'Laura' });
        expect(await screen.findByText('El enlace que tiene Laura deja de servir.')).toBeTruthy();
        expect(screen.getByRole('heading', { name: 'Pedírsela a otra persona' })).toBeTruthy();
    });
});
