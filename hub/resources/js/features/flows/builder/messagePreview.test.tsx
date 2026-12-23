import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n, { loadTexts } from '@/lib/i18n';
import type { FlowOptions, GraphNode, TemplateOption } from '../types';
import { describeNode } from './describe';
import { FlowOutlineList } from './MobileFlowView';
import { backPath, editorPath, messageExcerpt, messageParts, metaState, newTemplateInput, stepTemplate, varLabel, withTemplate } from './messagePreview';
import { NodePanel } from './NodePanel';
import { StepMessage } from './StepMessage';

/* El mensaje en cada paso de la automatización (M3 de la revisión de diciembre). */

const t = i18n.t.bind(i18n);

const wa: TemplateOption = {
    id: 'tpl_wa',
    name: 'Segunda compra',
    channel: 'whatsapp',
    category: 'marketing',
    library_key: 'wa_second_purchase',
    status: 'ready',
    subject: null,
    preview: "Hola {{ contacto.nombre | default: 'hola' }}, en {{ tienda.nombre }} te guardamos el cupón {{ cupon.codigo }}.{% if x %}{% endif %}",
    wa_status: 'REJECTED',
    wa_rejected_reason: 'la categoría no corresponde al contenido',
};
const mail: TemplateOption = { id: 'tpl_mail', name: 'Carrito 1', channel: 'email', category: 'marketing', library_key: 'abandoned_cart_1', status: 'ready', subject: 'Olvidaste algo en tu carrito', preview: 'Tus productos te esperan', wa_status: null };

const options: FlowOptions = {
    nodes: [],
    events: [],
    templates: [wa, mail],
    segments: [],
    flows: [],
    date_attributes: [],
    threshold_metrics: [],
    whatsapp: { name: 'Moda Andina', provider: 'meta_cloud', official: true, marketing: true, templates: true, buttons: true, media: true },
};

const node = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 's1', type, config });

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageMarketing'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

function wrap(children: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

afterEach(cleanup);

describe('el mensaje del paso en palabras', () => {
    it('encuentra la plantilla por su ID o por la clave de la biblioteca, solo del canal del paso', () => {
        expect(stepTemplate(node('send_whatsapp', { template_id: 'tpl_wa' }), options.templates)?.id).toBe('tpl_wa');
        expect(stepTemplate(node('send_whatsapp', { template_key: 'wa_second_purchase' }), options.templates)?.id).toBe('tpl_wa');
        expect(stepTemplate(node('send_email', { template_id: 'tpl_wa' }), options.templates)).toBeUndefined();
        expect(stepTemplate(node('tag', {}), options.templates)).toBeUndefined();
    });

    it('las variables se leen en palabras y las etiquetas de Liquid no se muestran', () => {
        expect(varLabel(t, "contacto.nombre | default: 'hola'")).toBe('nombre');
        expect(varLabel(t, 'tienda.nombre')).toBe('tu negocio');
        expect(varLabel(t, 'algo.raro_nuevo')).toBe('raro nuevo');
        const parts = messageParts(t, wa.preview ?? '');
        expect(parts.filter((p) => p.kind === 'var').map((p) => p.label)).toEqual(['nombre', 'tu negocio', 'cupón']);
        expect(parts.some((p) => p.kind === 'text' && p.text.includes('{%'))).toBe(false);
        expect(messageExcerpt(t, wa.preview)).toBe('Hola [nombre], en [tu negocio] te guardamos el cupón [cupón].');
        expect(messageExcerpt(t, 'a'.repeat(200), 20)).toHaveLength(20);
        expect(messageExcerpt(t, '   ')).toBeNull();
    });

    it('dice en qué va Meta y arma la vuelta al paso', () => {
        expect(metaState(wa)).toBe('rejected');
        expect(metaState({ channel: 'whatsapp', wa_status: null })).toBe('notSent');
        expect(metaState({ channel: 'whatsapp', wa_status: 'APPROVED' })).toBe('approved');
        expect(metaState({ channel: 'whatsapp', wa_status: 'DISABLED' })).toBe('disabled');
        expect(metaState(mail)).toBeNull();
        const back = backPath('ws_1', 'flw_1', 's1');
        expect(back).toBe('/w/ws_1/flujos/flw_1?paso=s1');
        expect(editorPath('ws_1', 'tpl_wa', back)).toBe('/w/ws_1/plantillas/tpl_wa?volver=%2Fw%2Fws_1%2Fflujos%2Fflw_1%3Fpaso%3Ds1');
    });

    it('crea el mensaje con el canal y el tipo del paso, y el paso deja de pedirlo por la clave', () => {
        expect(newTemplateInput('whatsapp', 'Recupera carritos · WhatsApp', 'utility')).toEqual({ channel: 'whatsapp', name: 'Recupera carritos · WhatsApp', category: 'utility' });
        expect(newTemplateInput('email', 'x', 'raro')).toMatchObject({ channel: 'email', category: 'marketing', subject: '' });
        expect(newTemplateInput('sms', 'x'.repeat(200), 'marketing').name).toHaveLength(100);
        expect(withTemplate({ template_key: 'wa_second_purchase', kind: 'marketing' }, 'tpl_9')).toEqual({ template_id: 'tpl_9', template_key: null, kind: 'marketing' });
    });

    it('el lienzo y la lista del celular muestran el comienzo del mensaje', () => {
        expect(describeNode(t, node('send_whatsapp', { template_key: 'wa_second_purchase' }), { options }).message).toContain('[nombre]');
        expect(describeNode(t, node('send_email', { template_id: 'tpl_mail' }), { options }).message).toBe('Olvidaste algo en tu carrito');
        expect(describeNode(t, node('send_sms', {}), { options }).message).toBeNull();

        const graph = { nodes: [{ id: 'trigger', type: 'trigger', config: {} }, { id: 's1', type: 'send_whatsapp', config: { template_id: 'tpl_wa' } }], edges: [{ from: 'trigger', to: 's1' }] };
        render(<FlowOutlineList graph={graph} options={options} goal={null} issues={{}} trigger={{ type: 'event', event: 'order.paid', filters: [] }} />);
        expect(screen.getByText(/te guardamos el cupón \[cupón\]/)).toBeTruthy();
    });
});

describe('el panel del paso', () => {
    it('muestra la burbuja con fichas, el rechazo de Meta y edita la plantilla', async () => {
        const onEdit = vi.fn();
        render(<StepMessage channel="whatsapp" template={wa} official readOnly={false} onEdit={onEdit} onCreate={() => undefined} />);
        const section = screen.getByRole('region', { name: 'Mensaje' });
        expect(within(section).getByText('nombre').hasAttribute('data-var')).toBe(true);
        expect(within(section).getByText(/Meta no lo aprobó\. Motivo: la categoría no corresponde al contenido/)).toBeTruthy();
        await userEvent.click(within(section).getByRole('button', { name: 'Editar mensaje' }));
        expect(onEdit).toHaveBeenCalledWith('tpl_wa');
    });

    it('el asunto del correo también va en palabras, no con el código del dato (0.84.0)', () => {
        render(<StepMessage channel="email" template={{ ...mail, subject: '¡Gracias por tu compra, {{ contacto.nombre }}!' }} official={false} readOnly />);
        const section = screen.getByRole('region', { name: 'Mensaje' });
        expect(section.textContent).toContain('¡Gracias por tu compra, nombre!');
        expect(section.textContent).not.toContain('{{');
    });

    it('sin plantilla ofrece crearla; sin permiso no hay botones; con WhatsApp no oficial no habla de Meta', async () => {
        const onCreate = vi.fn();
        const { rerender } = render(<StepMessage channel="sms" template={undefined} official={false} readOnly={false} onCreate={onCreate} />);
        await userEvent.click(screen.getByRole('button', { name: 'Crear mensaje' }));
        expect(onCreate).toHaveBeenCalledOnce();
        rerender(<StepMessage channel="whatsapp" template={wa} official={false} readOnly />);
        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.queryByText(/Meta/)).toBeNull();
    });

    it('el panel del paso de envío lo trae y pide crear con el canal y el tipo', async () => {
        const onCreate = vi.fn();
        render(
            wrap(
                <NodePanel
                    node={node('send_email', { template_id: 'tpl_mail', kind: 'utility' })}
                    options={options}
                    issues={[]}
                    readOnly={false}
                    webhookSecret={null}
                    onChange={() => undefined}
                    onDelete={() => undefined}
                    onEditTemplate={() => undefined}
                    onCreateTemplate={onCreate}
                />,
            ),
        );
        expect(screen.getByText('Olvidaste algo en tu carrito')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Crear uno nuevo' }));
        expect(onCreate).toHaveBeenCalledWith('email', 'utility');
    });

    it('con varios números de WhatsApp el paso deja elegir desde cuál sale; con uno no cambia nada (0.77.0)', async () => {
        await loadTexts(['templates']);
        const onChange = vi.fn();
        const numbers = [
            { id: 'cha_1', name: 'Ventas', phone: null, is_default: true },
            { id: 'cha_2', name: 'Soporte', phone: null, is_default: false },
        ];
        const step = node('send_whatsapp', { template_id: 'tpl_wa', kind: 'marketing' });
        const panel = (whatsapp_numbers: FlowOptions['whatsapp_numbers']) =>
            wrap(<NodePanel node={step} options={{ ...options, whatsapp_numbers }} issues={[]} readOnly={false} webhookSecret={null} onChange={onChange} onDelete={() => undefined} />);
        const { rerender } = render(panel(numbers.slice(0, 1)));
        expect(screen.queryByLabelText('¿Desde qué número sale?')).toBeNull();
        rerender(panel(numbers));
        await userEvent.selectOptions(screen.getByLabelText('¿Desde qué número sale?'), 'cha_2');
        expect(onChange).toHaveBeenCalledWith({ template_id: 'tpl_wa', kind: 'marketing', channel_account_id: 'cha_2' });
        const chosen = describeNode(t, node('send_whatsapp', { template_id: 'tpl_wa', channel_account_id: 'cha_2' }), { options: { ...options, whatsapp_numbers: numbers }, trigger: null, goal: null } as never);
        expect(chosen.details).toContain('Desde «Soporte»');
    });
});
