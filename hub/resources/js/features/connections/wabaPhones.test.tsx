import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import type { Connection, WabaPhone, WabaPhones } from './api';
import { WabaPhonesDialog } from './WabaPhonesDialog';
import { WhatsAppOneClick } from './WhatsAppOneClick';
import { addableCount, canAdd, otherAppNames, phoneLabel, phoneTone, warnsDoubleReply } from './wabaPhones';

/**
 * «Agregar otro número» (0.69.0): los números que Imagina Growth ve en la cuenta conectada, con lo que se puede hacer con
 * cada uno. Desde la 0.69.2 también se abre al volver de la ventana de Meta.
 */
const t = i18n.t.bind(i18n);
const workspace = { id: 'ws_1', name: 'Imagina La Web', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {}, modules: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const phone = (id: string, state: WabaPhone['state'], extra: Partial<WabaPhone> = {}): WabaPhone => ({
    id,
    display_phone_number: `+57 310 ${id}`,
    verified_name: 'Imagina La Web',
    quality_rating: 'GREEN',
    state,
    account_status: state === 'connected' ? 'active' : null,
    ...extra,
});

const result: WabaPhones = {
    waba_id: '106075122243201',
    data: [phone('4533574', 'on_api'), phone('7635248', 'connected'), phone('1111111', 'elsewhere')],
    other_apps: [{ id: '99', name: 'Otro CRM' }],
};

const connection = { id: 'oac_01J0000000000000000000WABA', whatsapp: { waba_id: '106075122243201', coexistence: false } } as unknown as Connection;

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica de los números de una cuenta (0.69.0)', () => {
    it('se agregan los nuevos, los activos con otra app y los de la app; no los conectados ni los de otro negocio', () => {
        expect(canAdd(phone('1', 'new'))).toBe(true);
        expect(canAdd(phone('1', 'on_api'))).toBe(true);
        expect(canAdd(phone('1', 'in_app'))).toBe(true);
        expect(canAdd(phone('1', 'connected'))).toBe(false);
        expect(canAdd(phone('1', 'elsewhere'))).toBe(false);
        expect(addableCount(result.data)).toBe(1);
    });

    it('el color dice si está listo, con aviso o con problema', () => {
        expect(phoneTone(phone('1', 'connected'))).toBe('success');
        expect(phoneTone(phone('1', 'connected', { account_status: 'error' }))).toBe('danger');
        expect(phoneTone(phone('1', 'connected', { account_status: 'paused' }))).toBe('warning');
        expect(phoneTone(phone('1', 'connected', { account_status: 'reconnecting' }))).toBe('warning');
        expect(phoneTone(phone('1', 'on_api'))).toBe('warning');
        expect(phoneTone(phone('1', 'in_app'))).toBe('warning');
        expect(phoneTone(phone('1', 'new'))).toBe('neutral');
        expect(phoneTone(phone('1', 'elsewhere'))).toBe('neutral');
    });

    it('sin número con formato muestra el ID; las apps sin nombre, por su ID', () => {
        expect(phoneLabel({ id: '444', display_phone_number: null })).toBe('444');
        expect(otherAppNames({ other_apps: [{ id: '1', name: null }, { id: '2', name: 'CRM' }] })).toEqual(['1', 'CRM']);
        expect(otherAppNames({ other_apps: null })).toEqual([]);
        expect(otherAppNames(undefined)).toEqual([]);
    });

    it('avisa de la doble respuesta solo si hay otra app y un número que ya funciona', () => {
        expect(warnsDoubleReply(result)).toBe(true);
        expect(warnsDoubleReply({ ...result, other_apps: [] })).toBe(false);
        expect(warnsDoubleReply({ ...result, other_apps: null })).toBe(false);
        expect(warnsDoubleReply({ ...result, data: [phone('1', 'new')] })).toBe(false);
        expect(warnsDoubleReply(undefined)).toBe(false);
    });
});

describe('diálogo «Agregar otro número» (0.69.0)', () => {
    function renderDialog(onAdded?: (account: unknown) => void) {
        const get = vi.spyOn(api, 'get').mockResolvedValue(result);
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 'cha_1', status: 'active', identity: '+57 310 4533574', display_name: 'Imagina La Web' } });
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <WabaPhonesDialog connection={connection} onClose={() => {}} onAdded={onAdded} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        return { get, post };
    }

    it('muestra todos los números con su estado, el aviso de la otra app y conecta el que se elige', async () => {
        const { get, post } = renderDialog();
        expect(await screen.findByText('+57 310 4533574')).toBeInTheDocument();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_01J0000000000000000000WABA/whatsapp-phones', expect.anything());
        expect(screen.getByText(t('connections.wabaPhones.state.on_api'))).toBeInTheDocument();
        expect(screen.getByText(t('connections.wabaPhones.state.connected'))).toBeInTheDocument();
        expect(screen.getByText(t('connections.wabaPhones.state.elsewhere'))).toBeInTheDocument();
        expect(screen.getByText(t('connections.wabaPhones.otherApps', { apps: 'Otro CRM' }))).toBeInTheDocument();

        // Solo el que se puede agregar tiene «Conectar».
        const buttons = screen.getAllByRole('button', { name: t('connections.wabaPhones.add') });
        expect(buttons).toHaveLength(1);
        fireEvent.click(buttons[0] as HTMLElement);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/connections/oac_01J0000000000000000000WABA/whatsapp-number', { phone_number_id: '4533574' }));
    });

    it('al volver de la ventana de Meta, entrega el número conectado a la tarjeta (0.69.2)', async () => {
        const onAdded = vi.fn();
        renderDialog(onAdded);
        fireEvent.click(await screen.findByRole('button', { name: t('connections.wabaPhones.add') }));
        await waitFor(() => expect(onAdded).toHaveBeenCalledWith(expect.objectContaining({ id: 'cha_1', status: 'active' })));
    });
});

describe('tarjeta de WhatsApp con un clic (0.69.3)', () => {
    it('dice qué hacer si el número no aparece en la ventana de Meta', () => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <WhatsAppOneClick configured onConnected={() => undefined} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        expect(screen.getByText(t('connections.whatsapp.hiddenNumbers'))).toBeTruthy();
        // 0.69.3: la ventana muestra un portafolio a la vez y el dueño de la app sale en gris (se conecta a mano).
        expect(t('connections.whatsapp.hiddenNumbers')).toContain('Portafolio comercial');
        expect(t('connections.whatsapp.hiddenNumbers')).toContain(t('channels.wa.manual'));
        expect(t('connections.whatsapp.linkedNoNumber')).toContain(t('connections.actions.addNumber'));
    });
});
