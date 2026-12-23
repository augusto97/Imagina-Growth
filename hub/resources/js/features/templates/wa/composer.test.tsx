import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { TemplateSummary, VariableGroup } from '../api';
import { LiquidField } from '../editor/EmailFields';
import { SmsEditor } from '../editor/SmsEditor';
import { safeReturn, withReturn } from '../returnTo';
import { waStateOf } from '../WaStatus';
import { EMPTY_COMPOSE, WaComposer, type WaComposeValue } from './WaComposer';
import { WaRejection } from './WaRejection';

const groups: VariableGroup[] = [
    { key: 'contacto', label: 'Contacto', items: [{ expr: "{{ contacto.nombre | default: 'hola' }}", label: 'Nombre (con respaldo)', example: 'Laura' }] },
    {
        key: 'tienda',
        label: 'Tu negocio',
        items: [
            { expr: '{{ tienda.nombre }}', label: 'Nombre del negocio', example: 'Pinturas del Eje' },
            { expr: '{{ tienda.url }}', label: 'Página del negocio', example: 'https://pinturas.co' },
        ],
    },
];

const workspace = (abilities: Ability[]): Workspace => ({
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
    abilities,
    requires_two_factor: false,
});

function wrap(node: React.ReactNode, abilities: Ability[] = ['viewWorkspace', 'manageMarketing', 'useAi']) {
    const ws = workspace(abilities);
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

function Harness({ initial, onBody }: { initial: string; onBody: (b: string) => void }) {
    const [value, setValue] = useState<WaComposeValue>({ body_text: initial, category: 'marketing', wa_compose: EMPTY_COMPOSE });
    return (
        <>
            <WaComposer
                value={value}
                onChange={(patch) =>
                    setValue((v) => {
                        const next = { ...v, ...patch };
                        onBody(next.body_text);
                        return next;
                    })
                }
            />
            <button type="button" onClick={() => setValue((v) => ({ ...v, body_text: '{{ tienda.nombre }} te espera.' }))}>
                desde afuera
            </button>
        </>
    );
}

describe('editor de WhatsApp (0.28.0)', () => {
    beforeEach(() => {
        vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/templates/preview')) {
                return Promise.resolve({ ok: true, text: 'Hola Andrea, te esperamos.', contact: { id: 'ct_1', name: 'Andrea Ríos' }, checks: [] } as never);
            }
            return Promise.reject(new Error(`sin respuesta para ${path}`));
        });
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('muestra los datos como fichas legibles y guarda el Liquid', () => {
        const onBody = vi.fn();
        wrap(<Harness initial="Hola {{ contacto.nombre | default: 'hola' }}, te esperamos." onBody={onBody} />);
        const box = screen.getByLabelText<HTMLTextAreaElement>('Texto del mensaje');
        expect(box.value).toBe('Hola [Nombre del cliente], te esperamos.');
        expect(screen.getAllByText('Nombre del cliente').length).toBeGreaterThan(0);
        fireEvent.change(box, { target: { value: 'Hola [Nombre del cliente], ¡ya llegó! [Nombre del negocio]' } });
        expect(onBody).toHaveBeenLastCalledWith("Hola {{ contacto.nombre | default: 'hola' }}, ¡ya llegó! {{ tienda.nombre }}");
        // Termina con un dato: Meta lo rechaza.
        expect(screen.getByText('No termines con un dato: agrega una palabra o un signo después.')).toBeTruthy();
    });

    it('un cambio de afuera (la IA) vuelve a armar las fichas', () => {
        wrap(<Harness initial="Hola" onBody={vi.fn()} />);
        fireEvent.click(screen.getByText('desde afuera'));
        expect(screen.getByLabelText<HTMLTextAreaElement>('Texto del mensaje').value).toBe('[Nombre del negocio] te espera.');
    });

    it('el enlace de un botón se lee con el nombre del dato y se guarda en Liquid (0.84.0)', () => {
        const onChange = vi.fn();
        function Link() {
            const [value, setValue] = useState<WaComposeValue>({ body_text: 'Hola.', category: 'marketing', wa_compose: { footer: null, buttons: [{ type: 'URL', text: 'Ver', url: '{{ tienda.url }}/ofertas' }] } });
            return (
                <WaComposer
                    value={value}
                    onChange={(patch) => {
                        onChange(patch.wa_compose?.buttons[0]?.url);
                        setValue((v) => ({ ...v, ...patch }));
                    }}
                />
            );
        }
        wrap(<Link />);
        const url = screen.getByLabelText<HTMLInputElement>('Enlace del botón 1');
        expect(url.value).toBe('[Página del negocio]/ofertas');
        expect(document.body.textContent).not.toContain('{{');
        // Con los datos de ejemplo, a dónde lleva.
        expect(screen.getByText('https://pinturas.co/ofertas')).toBeTruthy();

        fireEvent.change(url, { target: { value: '[Página del negocio]/nuevo' } });
        expect(onChange).toHaveBeenLastCalledWith('{{ tienda.url }}/nuevo');
        fireEvent.change(url, { target: { value: 'https://otra.co/' } });
        expect(onChange).toHaveBeenLastCalledWith('https://otra.co/');

        // El selector del enlace solo ofrece direcciones (un nombre ahí no abre nada).
        fireEvent.keyDown(screen.getByRole('button', { name: 'Usar un enlace de tus datos en el botón 1' }), { key: 'Enter' });
        expect(screen.getAllByRole('menuitem').map((m) => m.textContent)).toEqual([expect.stringContaining('Página del negocio')]);
    });

    it('el botón de los datos se llama igual a la vista y para el lector de pantalla (0.84.0)', () => {
        wrap(<Harness initial="Hola" onBody={vi.fn()} />);
        const button = screen.getByRole('button', { name: 'Agregar un dato' });
        expect(button.textContent).toBe('Agregar un dato');
    });

    it('la burbuja usa los datos de un cliente real del negocio', async () => {
        wrap(<Harness initial="Hola {{ contacto.nombre | default: 'hola' }}, te esperamos." onBody={vi.fn()} />);
        await waitFor(() => expect(screen.getByText('Con los datos de Andrea Ríos, un cliente real')).toBeTruthy());
        expect(screen.getByText('Hola Andrea, te esperamos.')).toBeTruthy();
    });

    it('el rechazo de Meta en palabras y «Corregir con IA» deja el texto nuevo en el editor', async () => {
        vi.mocked(api.post).mockImplementation((path: string, body?: unknown) => {
            expect(path).toContain('/copilot/content/whatsapp');
            expect(body).toMatchObject({ fix_text: 'Hola {{ contacto.nombre }}', fix_reason: 'El tipo de mensaje no corresponde', with_sources: true });
            return Promise.resolve({ id: 'x', body: 'Hola {{1}}, ¿cómo vas?', text: 'Hola {{ contacto.nombre }}, ¿cómo vas?', variables: [], category: 'utility', problems: [] } as never);
        });
        const onFix = vi.fn();
        const template = { wa_rejected_reason: 'INCORRECT_CATEGORY', wa_rejected_text: 'El tipo de mensaje no corresponde', wa_rejected_advice: 'Cámbiala a marketing.' } as Pick<TemplateSummary, 'wa_rejected_text' | 'wa_rejected_advice' | 'wa_rejected_reason'>;
        wrap(<WaRejection template={template} bodyText="Hola {{ contacto.nombre }}" category="utility" canEdit onFix={onFix} />);
        expect(screen.getByText('Meta la rechazó: El tipo de mensaje no corresponde')).toBeTruthy();
        expect(screen.getByText('Cámbiala a marketing.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: /Corregir con IA/ }));
        await waitFor(() => expect(onFix).toHaveBeenCalledWith('Hola {{ contacto.nombre }}, ¿cómo vas?'));
    });
});

describe('los datos se leen con su nombre en todos los campos (0.84.0)', () => {
    afterEach(cleanup);

    it('en el SMS y en el asunto de un correo, y se guardan en Liquid', () => {
        const sms = vi.fn();
        wrap(<SmsEditor text="{{ tienda.nombre }}: tu pedido salió" allowMultipart={false} limits={null} canEdit onChange={sms} />);
        const text = screen.getByLabelText<HTMLTextAreaElement>('Mensaje');
        expect(text.value).toBe('[Nombre del negocio]: tu pedido salió');
        fireEvent.change(text, { target: { value: '[Nombre del negocio]: hola, [Nombre del cliente]' } });
        expect(sms).toHaveBeenLastCalledWith({ body_text: "{{ tienda.nombre }}: hola, {{ contacto.nombre | default: 'hola' }}" });
        cleanup();

        const subject = vi.fn();
        wrap(<LiquidField id="asunto" label="Asunto" value="¡Gracias, {{ contacto.nombre }}!" onChange={subject} disabled={false} max={80} />);
        const input = screen.getByLabelText<HTMLInputElement>('Asunto');
        expect(input.value).toBe('¡Gracias, [Nombre del cliente]!');
        // Se escribió sin el respaldo del catálogo: al guardar queda como estaba.
        fireEvent.change(input, { target: { value: '¡Gracias por venir, [Nombre del cliente]!' } });
        expect(subject).toHaveBeenLastCalledWith('¡Gracias por venir, {{ contacto.nombre }}!');
    });
});

describe('estado de un WhatsApp escrito en el editor', () => {
    const base = { channel: 'whatsapp' as const, wa_status: null, library_key: null };
    it('sin texto falta escribirlo; con texto va a Meta, espera el número o sale tal cual', () => {
        expect(waStateOf({ ...base, excerpt: null }, true)).toBe('write');
        expect(waStateOf({ ...base, excerpt: 'Hola' }, true)).toBe('submit');
        expect(waStateOf({ ...base, excerpt: 'Hola' }, false)).toBe('connect');
        expect(waStateOf({ ...base, excerpt: 'Hola' }, true, true)).toBe('text_only');
        expect(waStateOf({ ...base, excerpt: 'Hola', wa_status: 'REJECTED' }, true)).toBe('rejected');
        // Sin `excerpt` (quien llama como antes), igual que antes.
        expect(waStateOf(base, true)).toBe('choose');
    });
});

describe('volver a donde se vino', () => {
    it('solo vuelve a rutas del panel', () => {
        expect(safeReturn('/w/ws_1/automatizaciones/flw_1')).toBe('/w/ws_1/automatizaciones/flw_1');
        expect(safeReturn('https://otro.com')).toBeNull();
        expect(safeReturn('//otro.com/w/')).toBeNull();
        expect(safeReturn(null)).toBeNull();
        expect(withReturn('/w/ws_1/plantillas/tpl_1', '/w/ws_1/automatizaciones/flw_1?paso=2')).toBe('/w/ws_1/plantillas/tpl_1?volver=%2Fw%2Fws_1%2Fautomatizaciones%2Fflw_1%3Fpaso%3D2');
        expect(withReturn('/w/ws_1/plantillas/tpl_1', null)).toBe('/w/ws_1/plantillas/tpl_1');
    });
});
