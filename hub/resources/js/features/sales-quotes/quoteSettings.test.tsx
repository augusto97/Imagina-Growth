import { cleanup, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useToasts } from '@/stores/toast';
import { type Call, fakeHub, refuse, show } from './harness';
import { QuoteSettingsCard } from './QuoteSettingsCard';
import type { QuoteSettings, QuoteSettingsState, TemplateStatus } from './types';

/* Embudo → Ajustes → Cotizaciones (0.92.0): los impuestos y las condiciones se eligen una vez. */

const template = (more: Partial<TemplateStatus> = {}): TemplateStatus => ({ status: 'approved', number: '300 555 0000', template: { id: 'tpl_1', name: 'tu_cotizacion_esta_lista' }, reason: null, advice: null, ...more });
const state = (settings: Partial<QuoteSettings> = {}, more: Partial<QuoteSettingsState> = {}): QuoteSettingsState => ({
    settings: { taxes: 'none', tax_rate: null, first_number: 1001, verify: false, win_on_accept: false, pay_by_hand: null, terms: null, ...settings }, next_number: 1001, last_number: null, template: template(), gateway: null, can_edit: true, ...more,
});
const open = (first: QuoteSettingsState, answers: Record<string, (call: Call) => unknown> = {}) => {
    const hub = fakeHub({ 'GET sales-quotes/settings': () => first, ...answers });
    show(<QuoteSettingsCard />, { at: '/w/ws_1/leads?tab=ajustes' });
    return hub;
};

afterEach(() => {
    cleanup();
    useToasts.setState({ toasts: [] });
    vi.restoreAllMocks();
});

describe('los ajustes', () => {
    it('sumar el impuesto pide cuánto antes de guardar', async () => {
        const hub = open(state(), { 'PUT sales-quotes/settings': (c) => state(c.body as Partial<QuoteSettings>) });
        const user = userEvent.setup();
        const save = await screen.findByRole('button', { name: 'Guardar' });
        expect(save).toBeDisabled();
        await user.click(screen.getByRole('radio', { name: /Se suman aparte/ }));
        await user.click(save);
        expect(screen.getByText('Escribe qué porcentaje se suma.')).toBeInTheDocument();
        expect(hub.of('PUT sales-quotes/settings')).toHaveLength(0);
        await user.type(screen.getByLabelText(/Porcentaje/), '19');
        await user.type(screen.getByLabelText('Condiciones de siempre'), 'Pago a 30 días');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toEqual(['Ajustes guardados']));
        // El número no se tocó: no se manda, para no correrle la numeración a quien mandó una mientras tanto.
        expect(hub.of('PUT sales-quotes/settings')[0]?.body).toEqual({ taxes: 'added', tax_rate: '19', terms: 'Pago a 30 días', pay_by_hand: null, verify: false, win_on_accept: false });
    });

    it('seguir la numeración que ya llevaba, sin repetir un número', async () => {
        const hub = open(state({}, { next_number: 1043, last_number: 1042 }), { 'PUT sales-quotes/settings': () => state({}, { next_number: 2000, last_number: 1042 }) });
        const user = userEvent.setup();
        const field = await screen.findByLabelText('La siguiente es la');
        await user.clear(field);
        await user.type(field, '1040');
        expect(screen.getByText('La última fue la 1042: escribe un número mayor.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(hub.of('PUT sales-quotes/settings')).toHaveLength(0);
        await user.clear(field);
        await user.type(field, '2000');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(hub.of('PUT sales-quotes/settings')[0]?.body).toMatchObject({ first_number: 2000 }));
        expect(await screen.findByDisplayValue('2000')).toBeInTheDocument();
    });

    it('lo que dice el hub sale en su campo', async () => {
        open(state(), { 'PUT sales-quotes/settings': () => refuse(422, 'Revisa los datos', {}, { tax_rate: 'El impuesto no pasa del 100 %.' }) });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('radio', { name: /Se suman aparte/ }));
        await user.type(screen.getByLabelText(/Porcentaje/), '30');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByText('El impuesto no pasa del 100 %.')).toBeInTheDocument();
        expect(useToasts.getState().toasts).toEqual([]);
    });

    it('quien no los puede cambiar los lee', async () => {
        open(state({ taxes: 'included', tax_rate: '19.00', terms: 'Pago a 30 días' }, { can_edit: false }));
        expect(await screen.findByText('Los cambia quien administra el embudo.')).toBeInTheDocument();
        expect(screen.getByLabelText('Condiciones de siempre')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Guardar' })).toBeNull();
    });

    it('la aprobación del mensaje la pide una persona, que antes lo puede leer', async () => {
        const hub = open(state({}, { template: template({ status: 'missing', template: null }) }), { 'POST sales-quotes/settings/template': () => state({}, { template: template({ status: 'pending' }) }) });
        const user = userEvent.setup();
        expect(await screen.findByText(/WhatsApp solo deja mandarle un mensaje aprobado por Meta/)).toBeInTheDocument();
        expect(hub.of('POST sales-quotes/settings/template')).toHaveLength(0);
        await user.click(screen.getByRole('button', { name: 'Pedir la aprobación' }));
        expect(await screen.findByText(/Meta está revisando el mensaje/)).toBeInTheDocument();
        expect(useToasts.getState().toasts.map((t) => t.title)).toEqual(['Lo enviamos a Meta para que lo apruebe']);
    });
});
