import { cleanup, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import { api, ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ApprovalRuleCard } from './ApprovalRuleCard';
import { show } from './testing';
import type { ApprovalRule } from './rule';

/* «Toda campaña necesita aprobación», y de quién (0.94.0). */

let rule: ApprovalRule;
let put: MockInstance<typeof api.put>;
const person = (id: string, name: string, over: Partial<ApprovalRule['people'][number]> = {}) => ({ id, name, email: `${id}@cafe.co`, role: 'marketing', agency: false, approves: false, always: false, ...over });

beforeAll(async () => {
    await loadTexts(['approvals', 'consent']);
});
beforeEach(() => {
    rule = { required: false, can_manage: true, can_approve: true, approvers: ['Camila Rojas'], guest: null, people: [person('usr_1', 'Camila Rojas', { role: 'owner', approves: true, always: true }), person('usr_2', 'Pedro Páez'), person('usr_3', 'Marta Vélez', { agency: true })] };
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(rule));
    put = vi.spyOn(api, 'put');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});
const save = () => screen.getByRole('button', { name: 'Guardar cambios' });

describe('exigir la aprobación', () => {
    it('viene apagada; al prenderla se dice de quién y queda guardada', async () => {
        const user = userEvent.setup();
        show(<ApprovalRuleCard />);
        const toggle = await screen.findByRole('switch', { name: 'Toda campaña necesita aprobación' });
        expect(toggle.getAttribute('aria-checked')).toBe('false');
        expect(screen.queryByRole('checkbox', { name: /Pedro Páez/ })).toBeNull();

        await user.click(toggle);
        // La dueña aprueba siempre: no se puede quitar.
        const owner = screen.getByRole<HTMLInputElement>('checkbox', { name: /Camila Rojas/ });
        expect(owner.checked && owner.disabled).toBe(true);
        await user.click(screen.getByRole('checkbox', { name: /Pedro Páez/ }));
        await user.click(screen.getByRole('checkbox', { name: /Alguien sin cuenta/ }));
        await user.type(screen.getByLabelText('Su nombre'), 'Laura Gómez');
        await user.type(screen.getByLabelText('Su WhatsApp'), '300 123 4567');
        put.mockResolvedValue({ ...rule, required: true });
        await user.click(save());
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/approvals/rule', { required: true, users: ['usr_2'], guest: { name: 'Laura Gómez', channel: 'whatsapp', contact: '300 123 4567' } });
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Desde ahora toda campaña necesita aprobación'));
    });

    it('lo que esté mal se dice en su campo', async () => {
        const user = userEvent.setup();
        rule = { ...rule, required: true };
        show(<ApprovalRuleCard />);
        await user.click(await screen.findByRole('checkbox', { name: /Alguien sin cuenta/ }));
        await user.click(save());
        expect(put).not.toHaveBeenCalled();
        expect(screen.getByText('Escribe el nombre de quien la aprueba.')).toBeTruthy();
        put.mockRejectedValue(new ApiError(422, 'validation', 'x', { 'to.contact': 'Ese WhatsApp no parece correcto.' }));
        await user.type(screen.getByLabelText('Su nombre'), 'Laura');
        await user.type(screen.getByLabelText('Su WhatsApp'), '12');
        await user.click(save());
        expect(await screen.findByText('Ese WhatsApp no parece correcto.')).toBeTruthy();
    });

    it('al apagarla no se pierde a quién se había elegido', async () => {
        const user = userEvent.setup();
        rule = { ...rule, required: true, people: rule.people.map((p) => (p.id === 'usr_2' ? { ...p, approves: true } : p)), guest: { name: 'Laura Gómez', channel: 'email', contact: 'laura@ejemplo.com' } };
        put.mockResolvedValue({ ...rule, required: false });
        show(<ApprovalRuleCard />);
        await user.click(await screen.findByRole('switch', { name: 'Toda campaña necesita aprobación' }));
        await user.click(save());
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/approvals/rule', { required: false, users: ['usr_2'], guest: { name: 'Laura Gómez', channel: 'email', contact: 'laura@ejemplo.com' } });
    });

    it('quien no administra la ve sin poder cambiarla, con quién aprueba', async () => {
        rule = { ...rule, required: true, can_manage: false, approvers: ['Camila Rojas', 'Laura Gómez'], people: [] };
        show(<ApprovalRuleCard />);
        expect(await screen.findByText('Toda campaña necesita la aprobación de Camila Rojas o Laura Gómez.')).toBeTruthy();
        expect(screen.queryByRole('switch')).toBeNull();
        expect(screen.getByText('La cambia quien administra el negocio.')).toBeTruthy();
    });

    it('un equipo grande no llena la pantalla: primero quien aprueba, y el resto al pedirlo', async () => {
        const user = userEvent.setup();
        rule = { ...rule, required: true, people: [rule.people[0] as ApprovalRule['people'][number], ...Array.from({ length: 12 }, (_, i) => person(`usr_${i + 10}`, `Persona ${i + 1}`, { approves: i === 11 }))] };
        show(<ApprovalRuleCard />);
        expect(await screen.findByRole('checkbox', { name: /Persona 12/ })).toBeTruthy();
        expect(screen.queryByRole('checkbox', { name: /Persona 9/ })).toBeNull();
        await user.click(screen.getByRole('button', { name: /Ver todo el equipo/ }));
        expect(screen.getByRole('checkbox', { name: /Persona 9/ })).toBeTruthy();
    });
});
