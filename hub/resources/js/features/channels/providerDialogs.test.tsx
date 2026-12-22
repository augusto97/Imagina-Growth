import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { EmailSheet, SmsSheet } from '@/features/connections/Sheets';
import { AccountCard } from './AccountCard';
import type { ApiEmailResponse, ChannelAccount, ChannelsResponse, DnsRecord } from './api';
import { EmailDialog } from './dialogs/EmailDialog';
import { SmsDialog } from './dialogs/SmsDialog';

/*
 * Conectar más proveedores de SMS y correo (0.58.0) en Conexiones: elegir el proveedor, sus pasos cortos (dónde se crea
 * la clave y con qué permisos), los cuerpos que se mandan y, después de conectar, el dominio, el DMARC y la URL del
 * webhook para copiar solo si el hub dice `needs_manual`.
 */

const workspace = { id: 'ws_1', name: 'Moda Andina', locale: 'es-CO', role: 'owner', abilities: ['viewWorkspace', 'manageWorkspace', 'manageMarketing'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const meta = (over: Partial<ChannelsResponse['meta']> = {}): ChannelsResponse['meta'] => ({
    embedded_signup: { configured: false, missing: [] },
    zender_caps: { hourly: 30, daily: 200 },
    platform_email: true,
    providers: { email: ['ses', 'brevo', 'mailgun', 'postmark', 'resend', 'sendgrid', 'smtp'], sms: ['twilio', 'infobip', 'bulkgate'] },
    ...over,
});

const account = (over: Partial<ChannelAccount>): ChannelAccount => ({
    id: 'cha_9',
    channel: 'email',
    provider: 'mailgun',
    display_name: 'Moda Andina',
    identity: 'modaandina.co',
    status: 'pending',
    is_default: true,
    quality_rating: null,
    messaging_limit_tier: null,
    last_error: null,
    risk_accepted_at: null,
    from_email: 'hola@modaandina.co',
    from_name: 'Moda Andina',
    reply_to: null,
    domain: 'modaandina.co',
    warmup: null,
    caps: null,
    capabilities: { official: true, marketing: true, templates: false, free_text: true, media: true, buttons: false, rate_per_second: 10 },
    webhook_url: null,
    created_at: null,
    ...over,
});

const dmarc: DnsRecord = { type: 'TXT', name: '_dmarc.modaandina.co', value: 'v=DMARC1; p=none; rua=mailto:dmarc@modaandina.co', purpose: 'dmarc', required: true, ok: false };

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function renderWith(children: ReactNode, channelsMeta = meta()) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    vi.spyOn(api, 'get').mockResolvedValue({ data: [], meta: channelsMeta } satisfies ChannelsResponse);
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('Conectar el correo con un proveedor', () => {
    it('Mailgun: pasos cortos, sus campos (con el subdominio de envío) y el cuerpo; después el dominio y el DMARC', async () => {
        const user = userEvent.setup();
        const response: ApiEmailResponse = {
            data: account({}),
            dns: [dmarc],
            provider_domain: { verified: false, message: 'El dominio sigue sin verificar en Mailgun.' },
            webhook: { registered: true, url: 'https://go.test/webhooks/email/mailgun/cha_9', needs_manual: false, problem: null },
        };
        const post = vi.spyOn(api, 'post').mockResolvedValue(response);
        renderWith(<EmailDialog open dnsFor={null} onClose={vi.fn()} />);
        const dialog = screen.getByRole('dialog');

        // Los siete, con SES elegido de entrada.
        await waitFor(() => expect(within(dialog).getAllByRole('radio')).toHaveLength(7));
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Amazon SES/ }).checked).toBe(true);
        await user.click(within(dialog).getByRole('radio', { name: 'Mailgun' }));

        const steps = within(dialog).getByRole('list', { name: 'Así lo conectas' });
        expect(steps.textContent).toContain('«Account Settings → API keys» → «Create key», con el rol «Developer»');
        expect(within(dialog).getByText(/Settings → API Security/)).toBeTruthy();
        const submit = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Continuar' });
        expect(submit.disabled).toBe(true);

        await user.type(within(dialog).getByLabelText('Correo remitente'), 'hola@modaandina.co');
        await user.type(within(dialog).getByLabelText('Clave de API'), ' key-123 ');
        await user.type(within(dialog).getByLabelText('HTTP webhook signing key'), 'firma-456');
        await user.selectOptions(within(dialog).getByLabelText('Región de tu cuenta'), 'eu');
        await user.type(within(dialog).getByLabelText('Dominio de envío en Mailgun (opcional)'), 'MG.modaandina.co');
        expect(submit.disabled).toBe(false);
        await user.click(submit);

        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/email/api', {
                provider: 'mailgun',
                api_key: 'key-123',
                from_email: 'hola@modaandina.co',
                from_name: 'Moda Andina',
                region: 'eu',
                signing_key: 'firma-456',
                sending_domain: 'mg.modaandina.co',
            }),
        );
        // El dominio en Mailgun, con dónde verificarlo y lo que dijo Mailgun.
        expect(await within(dialog).findByText('Falta verificar modaandina.co en Mailgun')).toBeTruthy();
        expect(within(dialog).getByText('En Mailgun: «Send → Domains».')).toBeTruthy();
        expect(within(dialog).getByText('El dominio sigue sin verificar en Mailgun.')).toBeTruthy();
        // El DMARC con su botón de copiar.
        expect(within(dialog).getByText('Agrega el DMARC en tu DNS')).toBeTruthy();
        expect(within(dialog).getByText('_dmarc.modaandina.co')).toBeTruthy();
        // El hub registró el aviso con la clave: no hay nada que pegar.
        expect(within(dialog).queryByText(/Último paso/)).toBeNull();
    });

    it('Resend con una clave «Sending access»: la URL para crear el webhook allá y dónde pegar su «Signing secret»', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) =>
            Promise.resolve(
                url.endsWith('/webhook-secret')
                    ? { data: account({ provider: 'resend', webhook_ready: true }) }
                    : ({
                          data: account({ provider: 'resend' }),
                          dns: [dmarc],
                          provider_domain: { verified: true, message: null },
                          webhook: { registered: false, url: 'https://go.test/webhooks/email/resend/cha_9', needs_manual: true, problem: null },
                      } satisfies ApiEmailResponse),
            ),
        );
        renderWith(<EmailDialog open dnsFor={null} onClose={vi.fn()} />);
        const dialog = screen.getByRole('dialog');
        await user.click(await within(dialog).findByRole('radio', { name: 'Resend' }));
        await user.type(within(dialog).getByLabelText('Correo remitente'), 'hola@modaandina.co');
        await user.type(within(dialog).getByLabelText('Clave de API'), 're_123');
        await user.click(within(dialog).getByRole('button', { name: 'Continuar' }));

        expect(await within(dialog).findByText('Último paso: pega este webhook en Resend')).toBeTruthy();
        expect(within(dialog).getByText(/«Webhooks» → «Add Webhook»/)).toBeTruthy();
        expect(within(dialog).getByDisplayValue('https://go.test/webhooks/email/resend/cha_9')).toBeTruthy();
        const save = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Guardar' });
        await user.type(within(dialog).getByLabelText('Signing secret de Resend'), 'sin-prefijo-1234567890');
        expect(save.disabled).toBe(true);
        expect(within(dialog).getByText(/Empieza por whsec_/)).toBeTruthy();
        await user.clear(within(dialog).getByLabelText('Signing secret de Resend'));
        await user.type(within(dialog).getByLabelText('Signing secret de Resend'), ' whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw ');
        await user.click(save);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_9/webhook-secret', { secret: 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw' }));
    });

    it('si el hub registró el webhook solo (`needs_manual: false`), no se habla de webhook', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'post').mockResolvedValue({
            data: account({ provider: 'brevo', status: 'active' }),
            dns: [{ ...dmarc, ok: true }],
            provider_domain: { verified: true, message: null },
            webhook: { registered: true, url: null, needs_manual: false, problem: null },
        } satisfies ApiEmailResponse);
        renderWith(<EmailDialog open dnsFor={null} onClose={vi.fn()} />);
        const dialog = screen.getByRole('dialog');
        await user.click(await within(dialog).findByRole('radio', { name: 'Brevo' }));
        expect(within(dialog).getByRole('list', { name: 'Así lo conectas' }).textContent).toContain('«Settings → SMTP & API → API Keys»');
        // Brevo no pide región, firma ni flujo de marketing.
        expect(within(dialog).queryByLabelText('Región de tu cuenta')).toBeNull();
        expect(within(dialog).queryByLabelText('HTTP webhook signing key')).toBeNull();
        await user.type(within(dialog).getByLabelText('Correo remitente'), 'hola@modaandina.co');
        await user.type(within(dialog).getByLabelText('Clave de API'), 'xkeysib-1');
        await user.click(within(dialog).getByRole('button', { name: 'Continuar' }));

        expect(await within(dialog).findByText('Brevo ya verificó modaandina.co.')).toBeTruthy();
        expect(within(dialog).getByText('Dominio verificado: ya puedes enviar.')).toBeTruthy();
        expect(within(dialog).queryByText(/Último paso/)).toBeNull();
        expect(within(dialog).queryByText(/webhook/i)).toBeNull();
    });

    it('si no se pudo registrar el webhook, dice el motivo y cómo reintentarlo', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'post').mockResolvedValue({
            data: account({ provider: 'sendgrid' }),
            dns: [dmarc],
            provider_domain: null,
            webhook: { registered: false, url: null, needs_manual: false, problem: 'A la clave le falta el permiso de Mail Settings.' },
        } satisfies ApiEmailResponse);
        renderWith(<EmailDialog open dnsFor={null} onClose={vi.fn()} />);
        const dialog = screen.getByRole('dialog');
        await user.click(await within(dialog).findByRole('radio', { name: 'SendGrid' }));
        expect(within(dialog).getByRole('list', { name: 'Así lo conectas' }).textContent).toContain('«Mail Send» y «Mail Settings» en «Full Access»');
        await user.type(within(dialog).getByLabelText('Correo remitente'), 'hola@modaandina.co');
        await user.type(within(dialog).getByLabelText('Clave de API'), 'SG.1');
        await user.click(within(dialog).getByRole('button', { name: 'Continuar' }));

        expect(await within(dialog).findByText('No pudimos registrar el aviso de entregas y rebotes en SendGrid')).toBeTruthy();
        expect(within(dialog).getByText('A la clave le falta el permiso de Mail Settings.')).toBeTruthy();
        expect(within(dialog).getByText(/«Comprobar conexión»/)).toBeTruthy();
        // Sin `provider_domain`: dónde se verifica el dominio en SendGrid.
        expect(within(dialog).getByText('Verifica tu dominio en SendGrid')).toBeTruthy();
    });

    it('Postmark pide el flujo de marketing (por defecto «broadcast») y su clave se llama Server API token', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: account({ provider: 'postmark' }), dns: [dmarc], provider_domain: null, webhook: null } satisfies ApiEmailResponse);
        renderWith(<EmailDialog open dnsFor={null} onClose={vi.fn()} />);
        const dialog = screen.getByRole('dialog');
        await user.click(await within(dialog).findByRole('radio', { name: 'Postmark' }));
        expect(within(dialog).getByLabelText<HTMLInputElement>('ID del flujo de marketing (Broadcast)').value).toBe('broadcast');
        await user.type(within(dialog).getByLabelText('Correo remitente'), 'hola@modaandina.co');
        await user.type(within(dialog).getByLabelText('Server API token'), 'pm-1');
        await user.click(within(dialog).getByRole('button', { name: 'Continuar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/email/api', expect.objectContaining({ provider: 'postmark', api_key: 'pm-1', marketing_stream: 'broadcast' })));
    });

    it('sin SES en el plan: sale apagado y se elige el primer proveedor', async () => {
        renderWith(<EmailDialog open dnsFor={null} onClose={vi.fn()} />, meta({ platform_email: false, providers: { email: ['brevo', 'resend', 'smtp'], sms: ['twilio'] } }));
        const dialog = screen.getByRole('dialog');
        await waitFor(() => expect(within(dialog).getAllByRole('radio')).toHaveLength(4));
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Amazon SES/ }).disabled).toBe(true);
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: 'Brevo' }).checked).toBe(true);
        expect(within(dialog).queryByRole('radio', { name: 'Mailgun' })).toBeNull();
    });
});

describe('Conectar SMS con Twilio, Infobip o BulkGate', () => {
    it('Infobip: la URL base con su pista, el cuerpo y después el webhook con el menú del número', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            data: account({ channel: 'sms', provider: 'infobip', identity: 'ModaAndina' }),
            webhook: { url: 'https://go.test/webhooks/infobip/cha_9/tok123', needs_manual: true },
        });
        const onClose = vi.fn();
        renderWith(<SmsDialog open onClose={onClose} />);
        const dialog = screen.getByRole('dialog');
        await user.click(await within(dialog).findByRole('radio', { name: 'Infobip' }));
        expect(within(dialog).getByRole('list', { name: 'Infobip' }).textContent).toContain('«Developer Tools → API Keys» → «Create API key»');
        expect(within(dialog).getByText(/La ves arriba en el inicio de tu cuenta de Infobip y en «API Keys»\. Si tu cuenta está fuera de Europa/)).toBeTruthy();

        await user.type(within(dialog).getByLabelText('URL base de tu cuenta'), 'https://portal.infobip.com');
        await user.type(within(dialog).getByLabelText('Clave de API'), 'App-1');
        await user.type(within(dialog).getByLabelText('Remitente'), 'Moda Andina');
        await user.click(within(dialog).getByRole('button', { name: 'Conectar' }));
        // No se manda: la URL y el remitente no sirven, y lo dice.
        expect(within(dialog).getByText('Revisa la URL: es como https://xxxxx.api.infobip.com (o con la región, como xxxxx.api-us.infobip.com), sin nada después.')).toBeTruthy();
        expect(within(dialog).getByText('Escribe un número (+57…), un código corto o un nombre de 3 a 11 letras y números.')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        await user.clear(within(dialog).getByLabelText('URL base de tu cuenta'));
        await user.type(within(dialog).getByLabelText('URL base de tu cuenta'), 'abc123.api.infobip.com/');
        await user.clear(within(dialog).getByLabelText('Remitente'));
        await user.type(within(dialog).getByLabelText('Remitente'), 'ModaAndina');
        await user.click(within(dialog).getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/sms/infobip', { base_url: 'https://abc123.api.infobip.com', api_key: 'App-1', from: 'ModaAndina' }));

        expect(await within(dialog).findByText('Último paso: pega este webhook en Infobip')).toBeTruthy();
        expect(within(dialog).getByText(/«Inbound configuration»: acción «Forward to HTTP»/)).toBeTruthy();
        expect(within(dialog).getByDisplayValue('https://go.test/webhooks/infobip/cha_9/tok123')).toBeTruthy();
        expect(onClose).not.toHaveBeenCalled();
    });

    it('BulkGate: el ID y el token de la API y el remitente con su valor', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            data: account({ channel: 'sms', provider: 'bulkgate' }),
            webhook: { url: 'https://go.test/webhooks/bulkgate/cha_9/tok', needs_manual: true },
        });
        renderWith(<SmsDialog open onClose={vi.fn()} />);
        const dialog = screen.getByRole('dialog');
        await user.click(await within(dialog).findByRole('radio', { name: 'BulkGate' }));
        expect(within(dialog).getByRole('list', { name: 'BulkGate' }).textContent).toContain('«Modules & APIs» → «Advanced API» → «Create API»');
        await user.type(within(dialog).getByLabelText('Application ID'), '39238');
        await user.type(within(dialog).getByLabelText('Application token'), 'tok-1');
        // El del sistema no pide valor; un nombre, sí.
        expect(within(dialog).queryByLabelText('Nombre del remitente')).toBeNull();
        await user.selectOptions(within(dialog).getByLabelText('Remitente'), 'gText');
        const submit = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Conectar' });
        expect(submit.disabled).toBe(true);
        await user.type(within(dialog).getByLabelText('Nombre del remitente'), 'ModaAndina');
        await user.click(submit);
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/sms/bulkgate', { application_id: '39238', application_token: 'tok-1', sender_id: 'gText', sender_value: 'ModaAndina' }),
        );
        expect(await within(dialog).findByText(/«Settings → Web hooks» → «Delivery reports»/)).toBeTruthy();
        expect(within(dialog).getByDisplayValue('https://go.test/webhooks/bulkgate/cha_9/tok')).toBeTruthy();
    });

    it('Twilio: el remitente se revisa antes de mandar y después queda la URL para las respuestas con su menú', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            data: account({ channel: 'sms', provider: 'twilio' }),
            webhook: { url: 'https://go.test/webhooks/twilio/cha_9', needs_manual: true },
        });
        const onClose = vi.fn();
        renderWith(<SmsDialog open onClose={onClose} />);
        const dialog = screen.getByRole('dialog');
        await within(dialog).findByRole('radio', { name: 'Twilio' });
        await user.type(within(dialog).getByLabelText('Account SID'), 'AC123');
        await user.type(within(dialog).getByLabelText('Auth token'), 'secreto');
        await user.type(within(dialog).getByLabelText('Remitente'), 'Moda Andina');
        await user.click(within(dialog).getByRole('button', { name: 'Conectar' }));
        expect(within(dialog).getByText('Escribe un número (+57…), un código corto o un nombre de 3 a 11 letras y números.')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        await user.clear(within(dialog).getByLabelText('Remitente'));
        await user.type(within(dialog).getByLabelText('Remitente'), 'ModaAndina');
        await user.click(within(dialog).getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/sms/twilio', { account_sid: 'AC123', auth_token: 'secreto', from: 'ModaAndina' }));

        expect(await within(dialog).findByText('Último paso: pega este webhook en Twilio')).toBeTruthy();
        expect(within(dialog).getByText(/«Messaging Configuration» → «A message comes in»: elige «Webhook»/)).toBeTruthy();
        expect(within(dialog).getByDisplayValue('https://go.test/webhooks/twilio/cha_9')).toBeTruthy();
        expect(onClose).not.toHaveBeenCalled();
    });

    it('un hub de antes de la 0.58.0 solo ofrece Twilio, sin elegir', () => {
        renderWith(<SmsDialog open onClose={vi.fn()} />, meta({ providers: undefined }));
        const dialog = screen.getByRole('dialog');
        expect(within(dialog).queryByRole('radio')).toBeNull();
        expect(within(dialog).getByLabelText('Account SID')).toBeTruthy();
    });
});

describe('La tarjeta de la cuenta', () => {
    it('Infobip: la URL del webhook para copiar, con dónde pegarla', () => {
        renderWith(<AccountCard account={account({ channel: 'sms', provider: 'infobip', status: 'active', webhook_url: 'https://go.test/webhooks/infobip/cha_9/tok' })} onTest={vi.fn()} onDns={vi.fn()} />);
        expect(screen.getByText('Infobip · modaandina.co')).toBeTruthy();
        expect(screen.getByText('Webhook de Infobip')).toBeTruthy();
        expect(screen.getByDisplayValue('https://go.test/webhooks/infobip/cha_9/tok')).toBeTruthy();
    });

    it('Infobip: quien administra regenera la URL del webhook (0.67.0); la de antes deja de servir', async () => {
        const user = userEvent.setup();
        const infobip = account({ channel: 'sms', provider: 'infobip', status: 'active', webhook_url: 'https://go.test/webhooks/infobip/cha_9/tok' });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { ...infobip, webhook_url: 'https://go.test/webhooks/infobip/cha_9/nuevo' }, webhook: { url: 'https://go.test/webhooks/infobip/cha_9/nuevo', needs_manual: true } });
        renderWith(<AccountCard account={infobip} onTest={vi.fn()} onDns={vi.fn()} />);
        await user.click(screen.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Regenerar la URL del webhook' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText(/La URL de ahora deja de funcionar en el momento/)).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: 'Regenerar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(`/api/w/ws_1/channels/${infobip.id}/webhook-token`));
    });

    it('BulkGate: cuándo llegó el último aviso y el saldo en créditos', () => {
        const seen = new Date(Date.now() - 5 * 60_000).toISOString();
        renderWith(
            <AccountCard
                account={account({ channel: 'sms', provider: 'bulkgate', status: 'active', webhook_url: 'https://go.test/webhooks/bulkgate/cha_9/tok', webhook_ready: true, webhook_seen_at: seen, sms_balance: { amount: 1250.5, currency: 'credits' } })}
                onTest={vi.fn()}
                onDns={vi.fn()}
            />,
        );
        expect(screen.getByText(/^Último aviso de BulkGate: .+ · Saldo en BulkGate: 1\.250,5 créditos\.$/)).toBeTruthy();
    });

    it('Twilio: «Comprobar conexión» y el aviso de que queda poco saldo (0.80.0)', async () => {
        const user = userEvent.setup();
        const twilio = account({ channel: 'sms', provider: 'twilio', status: 'active', webhook_url: 'https://go.test/webhooks/twilio/cha_9', webhook_ready: true, sms_balance: { amount: 3.2, currency: 'USD', low: true } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: twilio, templates: 0 });
        renderWith(<AccountCard account={twilio} onTest={vi.fn()} onDns={vi.fn()} />);
        expect(screen.getByText('Saldo en Twilio: 3,2 USD.')).toBeTruthy();
        expect(screen.getByText(/Queda menos de lo que gastas en una semana\. Recárgalo en Twilio/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Comprobar conexión' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(`/api/w/ws_1/channels/${twilio.id}/sync`));
    });

    it('correo por API sin webhook en Resend: la URL y dónde pegar el «Signing secret»', () => {
        renderWith(<AccountCard account={account({ provider: 'resend', status: 'active', webhook_ready: false, webhook_url: 'https://go.test/webhooks/email/resend/cha_9' })} onTest={vi.fn()} onDns={vi.fn()} />);
        expect(screen.getByText('Webhook de Resend')).toBeTruthy();
        expect(screen.getByDisplayValue('https://go.test/webhooks/email/resend/cha_9')).toBeTruthy();
        expect(screen.getByLabelText('Signing secret de Resend')).toBeTruthy();
    });

    it('correo por API sin webhook en SendGrid: sin URL para pegar, porque solo sirve el que crea el hub', () => {
        renderWith(<AccountCard account={account({ provider: 'sendgrid', status: 'active', webhook_ready: false, webhook_url: 'https://go.test/webhooks/email/sendgrid/cha_9' })} onTest={vi.fn()} onDns={vi.fn()} />);
        expect(screen.getByRole('button', { name: 'Volver a intentar' })).toBeTruthy();
        expect(screen.queryByText('Webhook de SendGrid')).toBeNull();
        expect(screen.queryByDisplayValue('https://go.test/webhooks/email/sendgrid/cha_9')).toBeNull();
    });

    it('correo por API sin webhook: el aviso y «Volver a intentar», que lo registra de nuevo', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: account({ provider: 'resend', status: 'active', webhook_ready: true }), templates: 0 });
        renderWith(<AccountCard account={account({ provider: 'resend', status: 'active', webhook_ready: false })} onTest={vi.fn()} onDns={vi.fn()} />);
        expect(screen.getByText('Falta el aviso de entregas y rebotes: sin él no vemos entregas, rebotes ni quejas.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Volver a intentar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_9/sync'));
    });

    it('correo por API con el webhook listo: nada de webhook', () => {
        renderWith(<AccountCard account={account({ provider: 'postmark', status: 'active', webhook_ready: true })} onTest={vi.fn()} onDns={vi.fn()} />);
        expect(screen.getByText('Postmark · modaandina.co · hola@modaandina.co')).toBeTruthy();
        expect(screen.queryByText(/webhook|aviso de entregas/i)).toBeNull();
    });
});

describe('Conexiones → Correo y SMS', () => {
    it('la hoja del correo nombra los proveedores que el hub deja conectar; la de SMS abre los tres', async () => {
        const user = userEvent.setup();
        renderWith(<EmailSheet accounts={[]} meta={meta()} />);
        expect(screen.getByText('Con tu cuenta de un proveedor de correo')).toBeTruthy();
        expect(screen.getByText('Brevo, Mailgun, Postmark, Resend o SendGrid: pegas una clave y verificas tu dominio en su panel. El envío lo pagas allá.')).toBeTruthy();
        cleanup();
        renderWith(<EmailSheet accounts={[]} meta={meta({ providers: undefined })} />, meta({ providers: undefined }));
        expect(screen.queryByText('Con tu cuenta de un proveedor de correo')).toBeNull();
        cleanup();
        renderWith(<SmsSheet accounts={[]} />);
        await user.click(screen.getByRole('button', { name: 'Conectar SMS' }));
        const dialog = screen.getByRole('dialog');
        await waitFor(() => expect(within(dialog).getAllByRole('radio').map((r) => r.getAttribute('value'))).toEqual(['twilio', 'infobip', 'bulkgate']));
    });
});
