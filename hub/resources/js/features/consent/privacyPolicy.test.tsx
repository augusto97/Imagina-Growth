import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ChannelAccount, ChannelsResponse } from '@/features/channels/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { PrivacyPolicyGuide } from './PrivacyPolicyGuide';
import { contactProblem, defaultPurposes, hostingLine, policyChannels, policyLaw, policyProcessors, policySections, policyText, policyTitle, type PolicyInput } from './privacyPolicy';

/*
 * La política de privacidad guiada (0.34.0, revisión de módulos M13): un texto base con lo que hace la plataforma, por
 * país y según lo que el negocio usa, para revisar con un abogado. Los textos reales de es-CO: una clave que falta sale
 * tal cual y la prueba lo nota.
 */

const t = i18n.t.bind(i18n);

const input = (over: Partial<PolicyInput> = {}): PolicyInput => ({
    business: 'Moda Andina S.A.S.',
    platform: 'Imagina Growth',
    country: 'CO',
    contact: 'datos@modaandina.co',
    purposes: { whatsapp: true, email: true, sms: false, analytics: true, ads: false, ai: true },
    date: '2026-12-11',
    locale: 'es-CO',
    hosting: { provider: 'netcup', country: 'Alemania' },
    ...over,
});

const all = (sections: ReturnType<typeof policySections>) => sections.flatMap((s) => [s.title, ...s.paragraphs, ...(s.items ?? [])]).join('\n');

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const acc = (channel: ChannelAccount['channel'], provider: ChannelAccount['provider'], over: Partial<ChannelAccount> = {}) =>
    ({ channel, provider, status: 'active', region: null, ...over }) as Pick<ChannelAccount, 'channel' | 'provider' | 'status' | 'region'>;

describe('el texto de la política', () => {
    it('en Colombia cita la Ley 1581, la Ley 2300 y los plazos, con el responsable y su contacto', () => {
        const sections = policySections(t, input());
        const text = all(sections);
        expect(policyTitle(t, 'CO')).toBe('Política de tratamiento de datos personales');
        expect(sections.map((s) => s.key)).toEqual([
            'responsible',
            'data',
            'purposes',
            'consent',
            'processors',
            'transfer',
            'rights',
            'exercise',
            'retention',
            'validity',
        ]);
        expect(text).toContain('Moda Andina S.A.S. es responsable del tratamiento');
        expect(text).toContain('escríbenos a datos@modaandina.co');
        expect(text).toContain('Ley 1581 de 2012');
        expect(text).toContain('Superintendencia de Industria y Comercio');
        expect(text).toContain('Ley 2300 de 2023');
        expect(text).toContain('10 días hábiles');
        expect(text).toContain('fuera de Colombia');
        expect(text).toContain('Vigente desde el 11 de diciembre de 2026');
        expect(text).toContain('la plataforma Imagina Growth, operada por Imagina La Web S.A.S.');
        expect(all(policySections(t, input({ platform: 'Agencia Norte' })))).toContain('la plataforma Agencia Norte');
        // Ninguna clave sin texto.
        expect(text).not.toMatch(/consent\.policyGuide/);
    });

    it('solo nombra lo que el negocio marcó, con sus proveedores', () => {
        const base = all(policySections(t, input()));
        expect(base).toContain('por WhatsApp, solo si lo autorizas');
        expect(base).not.toContain('SMS');
        expect(base).not.toContain('TikTok');
        expect(base).toContain('Anthropic');
        expect(base).toContain('Amazon Web Services');
        const minimal = policySections(t, input({ purposes: { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false } }));
        expect(minimal.find((s) => s.key === 'processors')?.items).toEqual(['netcup: alojamiento y copias de seguridad (Alemania).']);
        expect(minimal.find((s) => s.key === 'purposes')?.paragraphs).toHaveLength(1);
        expect(all(minimal)).not.toContain('las páginas que ves');
    });

    it('con llamadas de WhatsApp dice qué se guarda, que no se graban y nombra a Meta (0.35.0)', () => {
        const none = { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false };
        const withCalls = all(policySections(t, input({ purposes: none, calls: true })));
        expect(withCalls).toContain('No grabamos ni transcribimos las llamadas.');
        expect(withCalls).toContain(t('consent.policyGuide.processor.meta'));
        expect(all(policySections(t, input()))).not.toContain('No grabamos');
        expect(policyProcessors(none, true)).toEqual(['hosting', 'meta']);
    });

    it('los proveedores según el uso: Meta con WhatsApp o anuncios; Google y TikTok solo con anuncios', () => {
        const none = { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false };
        expect(policyProcessors(none)).toEqual(['hosting']);
        expect(policyProcessors({ ...none, ads: true })).toEqual(['hosting', 'meta', 'google', 'tiktok']);
        expect(policyProcessors({ ...none, whatsapp: true, sms: true })).toEqual(['hosting', 'meta', 'twilio']);
    });

    it('el correo y los SMS con los proveedores de sus cuentas, cada uno con su país (0.58.0)', () => {
        const none = { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false };
        const on = { ...none, email: true, sms: true };
        // Sin cuentas: los de la plataforma.
        expect(policyChannels(undefined)).toEqual({ email: null, sms: null, receives: false });
        expect(policyProcessors(on, false, policyChannels([]))).toEqual(['hosting', 'amazon_ses', 'twilio']);
        // Con sus cuentas: esos, en el orden de la lista; Mailgun según la región; las desconectadas no cuentan.
        const channels = policyChannels([
            acc('email', 'brevo'),
            acc('email', 'mailgun', { region: 'eu' }),
            acc('email', 'ses', { status: 'disconnected' }),
            acc('sms', 'bulkgate'),
            acc('sms', 'infobip', { status: 'pending' }),
            acc('whatsapp', 'meta_cloud'),
        ]);
        expect(channels).toEqual({ email: ['brevo', 'mailgun_eu'], sms: ['bulkgate', 'infobip'], receives: false });
        expect(policyProcessors(on, false, channels)).toEqual(['hosting', 'brevo', 'mailgun_eu', 'infobip', 'bulkgate']);
        expect(policyProcessors(none, false, channels)).toEqual(['hosting']);
        expect(policyProcessors(on, false, policyChannels([acc('email', 'mailgun'), acc('email', 'postmark'), acc('email', 'resend'), acc('email', 'sendgrid')]))).toEqual([
            'hosting',
            'mailgun',
            'postmark',
            'resend',
            'sendgrid',
            'twilio',
        ]);
        // Solo su servidor SMTP: no se nombra a Amazon SES.
        expect(policyProcessors(on, false, policyChannels([acc('email', 'smtp')]))).toEqual(['hosting', 'twilio']);
        const text = all(policySections(t, input({ purposes: on, channels })));
        expect(text).toContain('Brevo: envío de correos (Francia).');
        expect(text).toContain('Mailgun: envío de correos (Unión Europea).');
        expect(text).toContain('Infobip: envío de mensajes de texto (Croacia).');
        expect(text).toContain('BulkGate: envío de mensajes de texto (República Checa).');
        expect(text).not.toContain('Amazon Web Services');
        expect(text).not.toContain('Twilio');
        for (const k of ['mailgun', 'postmark', 'resend', 'sendgrid'] as const) {
            expect(t(`consent.policyGuide.processor.${k}`)).toContain('(Estados Unidos)');
        }
    });

    it('si recibe los correos de sus clientes, nombra a quien los recibe, aunque no mande ofertas por correo (0.96.0)', () => {
        const none = { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false };
        const boxes = { ready: true, via: 'amazon' as const, max: 10, auto_assign: true, data: [{ status: 'active' }] };
        expect(policyProcessors(none, false, policyChannels([acc('email', 'brevo')], boxes))).toEqual(['hosting', 'amazon_in']);
        expect(policyProcessors({ ...none, email: true }, false, policyChannels([], boxes))).toEqual(['hosting', 'amazon_ses', 'amazon_in']);
        const text = all(policySections(t, input({ purposes: none, channels: policyChannels([], boxes) })));
        expect(text).toContain('Amazon Web Services: recepción de los correos que nos escribes (Estados Unidos).');
        // Sin ninguna dirección, o si la plataforma recibe por otro servicio, no.
        expect(policyChannels([], { ...boxes, data: [] }).receives).toBe(false);
        expect(policyChannels([], { ...boxes, via: 'door' }).receives).toBe(false);
    });

    it('en México es el aviso de privacidad, con derechos ARCO y las finalidades secundarias', () => {
        const text = all(policySections(t, input({ country: 'MX' })));
        expect(policyTitle(t, 'MX')).toBe('Aviso de privacidad');
        expect(text).toContain('derechos ARCO');
        expect(text).toContain('son secundarias');
        expect(text).not.toContain('Ley 2300');
        expect(text).toContain('fuera de México');
    });

    it('en Venezuela cita el artículo 28 y para otro país no cita leyes', () => {
        expect(all(policySections(t, input({ country: 'VE' })))).toContain('artículo 28 de la Constitución');
        expect(policyTitle(t, 'VE')).toBe('Política de privacidad');
        const other = all(policySections(t, input({ country: 'PE' })));
        expect(policyLaw('PE')).toBe('other');
        expect(other).not.toMatch(/Ley|Constitución/);
        expect(other).toContain('15 días hábiles');
    });

    it('el contacto es un correo o un número', () => {
        expect(contactProblem('')).toBe('missing');
        expect(contactProblem('datos@tienda.co')).toBeNull();
        expect(contactProblem('+57 300 123 4567')).toBeNull();
        expect(contactProblem('(300) 123-4567')).toBeNull();
        expect(contactProblem('escríbenos')).toBe('invalid');
        expect(contactProblem('a@b')).toBe('invalid');
    });

    it('lo marcado al abrir: la IA solo si el plan la trae', () => {
        expect(defaultPurposes(null)).toMatchObject({ whatsapp: true, email: true, analytics: true, sms: false, ads: false, ai: true });
        expect(defaultPurposes(['inbox']).ai).toBe(false);
        expect(defaultPurposes(['ai_agent']).ai).toBe(true);
    });

    it('el texto para copiar lleva el título, las secciones y los proveedores con guiones', () => {
        const sections = policySections(t, input());
        const text = policyText('Política', sections);
        expect(text.startsWith('Política\n\nQuién es el responsable\n')).toBe(true);
        expect(text).toContain('\n- netcup: alojamiento y copias de seguridad (Alemania).');
    });

    it('el alojamiento nombra el proveedor y el país que da el servidor, sin un nombre fijo en la SPA', () => {
        expect(hostingLine(t, { provider: 'OVHcloud', country: 'Francia' })).toBe('OVHcloud: alojamiento y copias de seguridad (Francia).');
        expect(hostingLine(t, { provider: 'OVHcloud', country: null })).toBe('OVHcloud: alojamiento y copias de seguridad.');
        expect(hostingLine(t, { provider: ' ', country: 'Francia' })).toBe('El proveedor de los servidores de la plataforma: alojamiento y copias de seguridad.');
        expect(hostingLine(t, undefined)).toBe(t('consent.policyGuide.processor.hostingUnknown'));
        const text = all(policySections(t, input({ hosting: { provider: 'OVHcloud', country: 'Francia' } })));
        expect(text).toContain('OVHcloud: alojamiento y copias de seguridad (Francia).');
        expect(text).not.toMatch(/netcup|hetzner/i);
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    legal_name: 'Moda Andina S.A.S.',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageWorkspace'],
    modules: ['inbox'],
    requires_two_factor: false,
    hosting: { provider: 'netcup', country: 'Alemania', where: 'la Unión Europea (Alemania)' },
} as unknown as Workspace;
const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(children: ReactNode, accounts: Partial<ChannelAccount>[] = []) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const channels = { data: accounts as ChannelAccount[], meta: {} as ChannelsResponse['meta'] };
    vi.spyOn(api, 'get').mockResolvedValue(channels);
    return (
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>
    );
}

describe('PrivacyPolicyGuide', () => {
    it('pide el contacto, avisa que es un borrador para el abogado y arma el texto según lo marcado', async () => {
        const user = userEvent.setup();
        render(wrap(<PrivacyPolicyGuide emphasize />));
        await user.click(screen.getByRole('button', { name: 'Armar la política con una guía' }));
        const dialog = screen.getByRole('dialog');
        expect(within(dialog).getByText('Borrador para revisar con un abogado')).toBeTruthy();
        expect(within(dialog).getByLabelText<HTMLInputElement>('Nombre o razón social del responsable').value).toBe('Moda Andina S.A.S.');
        // Sin contacto no hay texto ni botón de copiar.
        expect(within(dialog).getByText('Completa el nombre y el contacto para ver el texto.')).toBeTruthy();
        expect(within(dialog).queryByRole('button', { name: 'Copiar el texto' })).toBeNull();
        await user.type(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'), 'nada');
        expect(within(dialog).getByText('Escribe un correo o un número de teléfono.')).toBeTruthy();
        await user.clear(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'));
        await user.type(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'), 'datos@modaandina.co');
        const preview = within(dialog).getByTestId('policy-preview');
        expect(within(preview).getByText('Política de tratamiento de datos personales')).toBeTruthy();
        // El plan no trae IA: el asistente no aparece hasta que se marca.
        expect(preview.textContent).not.toContain('Anthropic');
        await user.click(within(dialog).getByRole('switch', { name: 'Atender con un asistente de IA' }));
        expect(within(dialog).getByTestId('policy-preview').textContent).toContain('Anthropic');
        // El alojamiento con el proveedor y el país que manda el servidor (`workspace.hosting`).
        expect(preview.textContent).toContain('netcup: alojamiento y copias de seguridad (Alemania).');
        expect(within(dialog).getByRole('button', { name: 'Copiar el texto' })).toBeTruthy();
    });

    it('nombra los proveedores de correo y SMS de las cuentas conectadas (0.58.0)', async () => {
        const user = userEvent.setup();
        render(wrap(<PrivacyPolicyGuide />, [{ channel: 'email', provider: 'resend', status: 'active' }, { channel: 'sms', provider: 'infobip', status: 'active' }]));
        await user.click(screen.getByRole('button', { name: 'Armar la política con una guía' }));
        const dialog = screen.getByRole('dialog');
        await user.type(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'), 'datos@modaandina.co');
        await user.click(within(dialog).getByRole('switch', { name: t('consent.policyGuide.purpose.sms') }));
        const preview = within(dialog).getByTestId('policy-preview');
        await within(preview).findByText('Resend: envío de correos (Estados Unidos).');
        expect(preview.textContent).toContain('Infobip: envío de mensajes de texto (Croacia).');
        expect(preview.textContent).not.toContain('Amazon Web Services');
    });
});
