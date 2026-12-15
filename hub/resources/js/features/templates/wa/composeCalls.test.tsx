import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { VariableGroup, WaCompose } from '../api';
import { bubbleButtons, callsOff, canAddButton, composeButtonTypes, usesCalling, withButtonType, withPermission, writtenWaBubble } from './calls';
import { EMPTY_COMPOSE, WaComposer, type WaComposeValue } from './WaComposer';

/* Llamadas de WhatsApp en el editor de una sola pantalla (0.36.0): la lógica pura y el editor con su burbuja. */

const voice = { type: 'VOICE_CALL' as const, text: 'Llámanos', ttl_days: 7 };
const reply = { type: 'QUICK_REPLY' as const, text: 'Sí, quiero' };
const link = { type: 'URL' as const, text: 'Ver la tienda', url: 'https://tienda.co' };

describe('writtenWaBubble (vista previa del asistente de campañas)', () => {
    it('un WhatsApp escrito se ve con el texto ya armado, su pie y sus botones, nunca con {{1}}', () => {
        const compose: WaCompose = { footer: 'Responde BAJA', buttons: [link], call_permission: false };
        expect(writtenWaBubble({ text: 'Hola Laura, te regalamos VUELVE-7K2Q', wa_compose: compose }, 'Permitir llamadas')).toEqual({
            body: 'Hola Laura, te regalamos VUELVE-7K2Q',
            footer: 'Responde BAJA',
            buttons: [{ text: 'Ver la tienda', url: true, call: false }],
        });
    });

    it('una plantilla aprobada de Meta (sin wa_compose) o sin texto se arma con sus partes', () => {
        expect(writtenWaBubble({ text: 'Hola', wa_compose: null }, 'x')).toBeNull();
        expect(writtenWaBubble({ text: '  ', wa_compose: { footer: null, buttons: [], call_permission: false } }, 'x')).toBeNull();
    });
});

describe('reglas del botón de llamar y del permiso', () => {
    it('«Llamar por WhatsApp» solo se ofrece con las llamadas activas, una vez, o si el botón ya lo es', () => {
        expect(composeButtonTypes(EMPTY_COMPOSE, false)).toEqual(['QUICK_REPLY', 'URL']);
        expect(composeButtonTypes(EMPTY_COMPOSE, true)).toEqual(['QUICK_REPLY', 'URL', 'VOICE_CALL']);
        const withVoice: WaCompose = { footer: null, buttons: [voice, reply] };
        expect(composeButtonTypes(withVoice, true, 'QUICK_REPLY')).toEqual(['QUICK_REPLY', 'URL']);
        expect(composeButtonTypes(withVoice, true, 'VOICE_CALL')).toContain('VOICE_CALL');
        // Con las llamadas apagadas, el que ya lo era se puede dejar (o cambiar).
        expect(composeButtonTypes(withVoice, false, 'VOICE_CALL')).toEqual(['QUICK_REPLY', 'URL', 'VOICE_CALL']);
    });

    it('cambiar a llamar le pone su texto y los 7 días de Meta; volver a otro tipo quita los días', () => {
        expect(withButtonType(link, 'VOICE_CALL', 'Llamar por WhatsApp')).toEqual({ type: 'VOICE_CALL', text: 'Ver la tienda', ttl_days: 7 });
        expect(withButtonType({ type: 'QUICK_REPLY', text: '' }, 'VOICE_CALL', 'Llamar por WhatsApp').text).toBe('Llamar por WhatsApp');
        expect(withButtonType({ type: 'QUICK_REPLY', text: 'Un texto de más de veinte letras' }, 'VOICE_CALL', 'Llamar').text).toBe('Llamar');
        expect(withButtonType(voice, 'QUICK_REPLY', 'x')).toEqual({ type: 'QUICK_REPLY', text: 'Llámanos' });
    });

    it('pedir permiso quita los demás botones y no deja agregar más', () => {
        const compose: WaCompose = { footer: 'Pinturas', buttons: [reply, link] };
        const on = withPermission(compose, true);
        expect(on).toEqual({ footer: 'Pinturas', buttons: [], call_permission: true });
        expect(canAddButton(on)).toBe(false);
        expect(canAddButton(withPermission(on, false))).toBe(true);
        expect(canAddButton({ footer: null, buttons: [reply, link, voice] })).toBe(false);
    });

    it('sabe cuándo la plantilla trae llamadas que ya no se ofrecen', () => {
        expect(usesCalling({ buttons: [voice] })).toBe(true);
        expect(usesCalling({ buttons: [], call_permission: true })).toBe(true);
        expect(callsOff({ footer: null, buttons: [voice] }, false)).toBe(true);
        expect(callsOff({ footer: null, buttons: [voice] }, true)).toBe(false);
        expect(callsOff({ footer: null, buttons: [reply] }, false)).toBe(false);
    });

    it('la burbuja muestra los botones como los ve el cliente', () => {
        expect(bubbleButtons({ footer: null, buttons: [reply, link, voice, { type: 'QUICK_REPLY', text: ' ' }] }, 'Aceptar llamadas')).toEqual([
            { text: 'Sí, quiero', kind: 'reply' },
            { text: 'Ver la tienda', kind: 'url' },
            { text: 'Llámanos', kind: 'call' },
        ]);
        expect(bubbleButtons({ footer: null, buttons: [], call_permission: true }, 'Aceptar llamadas')).toEqual([{ text: 'Aceptar llamadas', kind: 'call' }]);
    });
});

const groups: VariableGroup[] = [{ key: 'contacto', label: 'Contacto', items: [{ expr: '{{ contacto.nombre }}', label: 'Nombre', example: 'Laura' }] }];

function workspace(calls: { enabled: boolean } | null): Workspace {
    return {
        id: 'ws_1',
        name: 'Pinturas del Eje',
        slug: 'pinturas-del-eje',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        industry: null,
        legal_name: null,
        privacy_policy_url: null,
        settings: {},
        status: 'active',
        role: 'marketing',
        abilities: ['viewWorkspace', 'manageMarketing', 'useAi'] as Ability[],
        requires_two_factor: false,
        calls,
    };
}

let last: WaComposeValue | null = null;

function Harness({ initial, calls }: { initial: WaCompose; calls?: boolean }) {
    const [value, setValue] = useState<WaComposeValue>({ body_text: 'Hola, ¿te ayudamos con tu pintura?', category: 'marketing', wa_compose: initial });
    return (
        <WaComposer
            value={value}
            calls={calls}
            onChange={(patch) =>
                setValue((v) => {
                    last = { ...v, ...patch };
                    return last;
                })
            }
        />
    );
}

function wrap(node: React.ReactNode, calls: { enabled: boolean } | null = { enabled: true }) {
    const ws = workspace(calls);
    const me: Me = {
        user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@pinturas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
        workspaces: [ws],
        require_two_factor: false,
    };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['ws', 'ws_1', 'templates', 'variables'], { groups });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('el editor de WhatsApp con llamadas (0.36.0)', () => {
    beforeEach(() => {
        last = null;
        vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/templates/preview')) return Promise.resolve({ ok: true, text: 'Hola, ¿te ayudamos con tu pintura?', contact: null, checks: [] } as never);
            if (path.endsWith('/copilot/content/whatsapp')) {
                return Promise.resolve({ id: 'x', body: 'Hola {{1}}, ¿te llamamos?', text: 'Hola {{ contacto.nombre }}, ¿te llamamos?', variables: [], category: 'marketing', problems: [] } as never);
            }
            return Promise.reject(new Error(`sin respuesta para ${path}`));
        });
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('con las llamadas activas ofrece el botón con sus días y la burbuja lo muestra con el teléfono', async () => {
        wrap(<Harness initial={{ footer: null, buttons: [{ type: 'QUICK_REPLY', text: '' }] }} calls />);
        const type = await screen.findByLabelText<HTMLSelectElement>('Tipo de botón');
        expect(within(type).getByRole('option', { name: 'Llamar por WhatsApp' })).toBeTruthy();
        fireEvent.change(type, { target: { value: 'VOICE_CALL' } });
        expect(last?.wa_compose.buttons[0]).toEqual({ type: 'VOICE_CALL', text: 'Llamar por WhatsApp', ttl_days: 7 });
        fireEvent.change(screen.getByLabelText('Días que sirve el botón 1'), { target: { value: '30' } });
        expect(last?.wa_compose.buttons[0]?.ttl_days).toBe(30);
        expect(screen.getByLabelText<HTMLInputElement>('Texto del botón 1').maxLength).toBe(20);
        // La burbuja, como la ve el cliente.
        await waitFor(() => expect(screen.getAllByText('Llamar por WhatsApp').some((el) => el.tagName === 'P')).toBe(true));
    });

    it('«Pedir permiso para llamar» quita los botones y la burbuja muestra el de Meta', async () => {
        wrap(<Harness initial={{ footer: null, buttons: [{ type: 'QUICK_REPLY', text: 'Sí' }] }} calls />);
        fireEvent.click(await screen.findByLabelText('Pedir permiso para llamar'));
        expect(last?.wa_compose).toEqual({ footer: null, buttons: [], call_permission: true });
        expect(screen.queryByRole('button', { name: /Agregar un botón/ })).toBeNull();
        expect(screen.getByText('Aceptar llamadas')).toBeTruthy();
    });

    it('sin llamadas (o con solo WhatsApp no oficial) no se ofrece; si la plantilla ya lo trae, avisa que no sale', async () => {
        wrap(<Harness initial={{ footer: null, buttons: [{ type: 'QUICK_REPLY', text: '' }] }} />, null);
        const type = await screen.findByLabelText<HTMLSelectElement>('Tipo de botón');
        expect(within(type).queryByRole('option', { name: 'Llamar por WhatsApp' })).toBeNull();
        expect(screen.queryByLabelText('Pedir permiso para llamar')).toBeNull();
        cleanup();

        wrap(<Harness initial={{ footer: null, buttons: [voice] }} calls={false} />, { enabled: true });
        expect(await screen.findByText(/Las llamadas de WhatsApp no están activas en tu número oficial/)).toBeTruthy();
    });

    it('sin `calls`, usa lo del espacio de trabajo', async () => {
        wrap(<Harness initial={{ footer: null, buttons: [] }} />, { enabled: true });
        expect(await screen.findByLabelText('Pedir permiso para llamar')).toBeTruthy();
    });

    it('«Escribir con IA» solo cambia el texto: nunca agrega el botón de llamar ni el permiso', async () => {
        wrap(<Harness initial={{ footer: null, buttons: [reply] }} calls />);
        fireEvent.click(await screen.findByRole('button', { name: /Escribir con IA/ }));
        fireEvent.change(screen.getByLabelText('¿Qué quieres lograr?'), { target: { value: 'Ofrecer una llamada de asesoría' } });
        fireEvent.click(screen.getByRole('button', { name: /^Escribir$/ }));
        await waitFor(() => expect(last?.body_text).toBe('Hola {{ contacto.nombre }}, ¿te llamamos?'));
        expect(last?.wa_compose).toEqual({ footer: null, buttons: [reply] });
        if (!last) throw new Error('el editor no cambió');
        expect(usesCalling(last.wa_compose)).toBe(false);
    });
});
