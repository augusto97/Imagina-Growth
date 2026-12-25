import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { SettingsSectionCard } from './SettingsSectionCard';
import type { ReceptionStep, SettingField, SettingsSection } from './settings-api';

/* Plataforma → Ajustes → Correo que entra (0.96.0): quien administra la deja lista sin abrir la consola de Amazon y sabe qué falta. */

const t = i18n.getFixedT('es-CO');
const workspace = { id: 'ws_1', name: 'Clínica del Eje', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', email: 'admin@imagina.test', is_platform_admin: true }, workspaces: [workspace] } as unknown as Me;

function field(key: string, patch: Partial<SettingField> = {}): SettingField {
    return { key, type: 'text', options: null, min: null, max: null, generate: null, value: null, fallback: null, source: null, configured: false, hint: null, ...patch };
}

const KEYS = ['keys', 'region', 'domain', 'identity', 'bucket', 'topic', 'subscription', 'rule', 'mx'];
const steps = (patch: Record<string, Partial<ReceptionStep>> = {}): ReceptionStep[] => KEYS.map((key) => ({ key, status: 'ok', detail: `Bien: ${key}`, permission: null, records: [], ...patch[key] }));

function inbound(info: Partial<SettingsSection['info']> = {}, values: Record<string, string> = {}): SettingsSection {
    const fields = [
        field('via', { type: 'enum', options: ['amazon', 'door'], fallback: 'amazon', source: 'server' }),
        field('domain'),
        field('region', { type: 'enum', options: ['us-east-1', 'us-east-2'] }),
        field('alias'),
    ].map((f) => (values[f.key] ? { ...f, value: values[f.key] ?? null, source: 'panel' as const, configured: true } : f));
    return {
        key: 'inbound',
        fields,
        info: {
            configured: false,
            via: 'amazon',
            region: 'us-east-1',
            suggested_domain: 'entra.imagina.cloud',
            setup: null,
            door: { configured: false, last_at: null, refused: null },
            addresses: 0,
            guide: { iam_policy: '{ "Statement": [] }', webhook_url: 'https://growth.imagina.cloud/webhooks/ses/inbound', worker: 'const worker = {};' },
            ...info,
        },
    };
}

const setup = (list: ReceptionStep[], status: 'ready' | 'incomplete') => ({ status, steps: list, permissions: list.flatMap((s) => (s.permission ? [s.permission] : [])), domain: 'entra.imagina.cloud', region: 'us-east-1', changed: false, checked_at: '2026-12-01T15:00:00+00:00' });

function show(section: SettingsSection) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <SettingsSectionCard section={section} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const label = (key: string) => t(`platformSettings.fields.inbound.${key}.label`);

beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('El correo que entra en los ajustes de la plataforma', () => {
    it('propone el subdominio y, sin guardarlo, no deja preparar', () => {
        show(inbound());
        fireEvent.click(screen.getByRole('button', { name: t('platformSettings.inbound.useSuggested', { domain: 'entra.imagina.cloud' }) }));
        expect(screen.getByLabelText(label('domain'))).toHaveValue('entra.imagina.cloud');
        expect(screen.getByRole('button', { name: t('platformSettings.inbound.setup') })).toBeDisabled();
        expect(screen.getByText(t('platformSettings.inbound.saveFirst'))).toBeVisible();
    });

    it('cada vía pide lo suyo: la región con Amazon, la dirección fija con otro servicio', () => {
        show(inbound());
        expect(screen.getByLabelText(label('region'))).toBeVisible();
        expect(screen.queryByLabelText(label('alias'))).toBeNull();
        fireEvent.change(screen.getByLabelText(label('via')), { target: { value: 'door' } });
        expect(screen.queryByLabelText(label('region'))).toBeNull();
        expect(screen.getByLabelText(label('alias'))).toBeVisible();
    });

    it('dice el permiso exacto que falta con la política, y el registro para copiar', async () => {
        const list = steps({
            bucket: { status: 'missing', detail: 'A la llave le falta el permiso s3:CreateBucket.', permission: 's3:CreateBucket' },
            rule: { status: 'waiting', detail: 'Se revisa cuando lo de arriba esté listo.' },
            mx: { status: 'missing', detail: 'Pon este registro en el DNS.', records: [{ type: 'MX', name: 'entra.imagina.cloud', value: '10 inbound-smtp.us-east-1.amazonaws.com' }] },
        });
        const section = inbound({ setup: setup(list, 'incomplete') }, { domain: 'entra.imagina.cloud' });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sections: [section], result: setup(list, 'incomplete') });
        show(section);
        const items = screen.getAllByRole('listitem');
        const bucket = items.find((li) => li.textContent?.includes('s3:CreateBucket')) as HTMLElement;
        expect(within(bucket).getByText(t('platformSettings.inbound.steps.bucket'))).toBeVisible();
        expect(bucket).toHaveTextContent(t('platformSettings.inbound.status.missing'));
        // La política se abre sola cuando falta un permiso.
        expect(screen.getByText('{ "Statement": [] }')).toBeVisible();
        expect(screen.getByText('10 inbound-smtp.us-east-1.amazonaws.com')).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: t('platformSettings.inbound.setupAgain') }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/settings/inbound/setup', {}));
    });

    it('lista, lo dice en una línea y deja los pasos detrás de su nombre', () => {
        show(inbound({ configured: true, setup: setup(steps(), 'ready'), addresses: 3 }, { domain: 'entra.imagina.cloud' }));
        expect(screen.getByText(t('platformSettings.inbound.ready', { domain: 'entra.imagina.cloud' }))).toBeVisible();
        expect(screen.getByText(t('platformSettings.inbound.addresses', { count: 3 }))).toBeVisible();
        expect(screen.getByText('Bien: bucket')).not.toBeVisible();
    });

    it('por otro servicio: la dirección y el secreto se ven una vez, y cambiarlos se confirma', async () => {
        const section = inbound({ via: 'door', door: { configured: true, last_at: null, refused: { reason: 'signature', at: '2026-12-01T15:00:00+00:00' } } }, { via: 'door', domain: 'correo.imagina.cloud', alias: 'entra' });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sections: [section], door: { url: 'https://growth.imagina.cloud/webhooks/mail/abc', secret: 'f00d' } });
        show(section);
        expect(screen.getByRole('alert')).toHaveTextContent(t('platformSettings.inbound.door.refused.signature'));
        expect(screen.getByText('const worker = {};')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: t('platformSettings.inbound.door.change') }));
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: t('platformSettings.inbound.door.change') }));
        expect(await screen.findByDisplayValue('f00d')).toBeVisible();
        expect(screen.getByDisplayValue('https://growth.imagina.cloud/webhooks/mail/abc')).toBeVisible();
        expect(screen.getByText(t('platformSettings.inbound.door.once'))).toBeVisible();
    });

    it('si a nadie le llega nada, lo dice con desde cuándo y qué revisar, aunque la preparación esté bien', () => {
        const values = { domain: 'entra.imagina.cloud' };
        const { unmount } = show(inbound({ configured: true, setup: setup(steps(), 'ready'), addresses: 3, silent_since: '2026-12-01T05:00:00+00:00' }, values));
        expect(screen.getByRole('alert')).toHaveTextContent('Desde el 1 de dic de 2026 no le llega nada a nadie');
        expect(screen.getByRole('alert')).toHaveTextContent('MX de entra.imagina.cloud');
        expect(screen.queryByText(t('platformSettings.inbound.ready', values))).toBeNull(); // no dice también que ya pueden recibir
        unmount();
        show(inbound({ configured: true, setup: setup(steps(), 'ready'), addresses: 3, silent_since: null }, values));
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('cambiar el dominio con negocios recibiendo pregunta antes, y solo entonces lo guarda', async () => {
        const section = inbound({ addresses: 2 }, { domain: 'entra.imagina.cloud' });
        const put = vi.spyOn(api, 'put').mockRejectedValueOnce(new ApiError(422, 'validation', '2 direcciones de los negocios ya reciben.', {}, { needs_confirm: true, message: '2 direcciones de los negocios ya reciben.' })).mockResolvedValue({ sections: [section] });
        show(section);
        fireEvent.change(screen.getByLabelText(label('domain')), { target: { value: 'otro.imagina.cloud' } });
        fireEvent.click(screen.getByRole('button', { name: t('platformSettings.save') }));
        const dialog = await screen.findByRole('alertdialog');
        expect(dialog).toHaveTextContent('2 direcciones de los negocios ya reciben.');
        fireEvent.click(within(dialog).getByRole('button', { name: t('platformSettings.confirm.go') }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/platform/settings/inbound', { values: { domain: 'otro.imagina.cloud' }, confirm: true }));
    });
});
