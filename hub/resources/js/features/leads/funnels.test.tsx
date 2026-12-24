import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { settingsState } from '@/features/sales-quotes/fixtures';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { MoveFunnelDialog } from './FunnelFields';
import NewLeadDialog from './NewLeadDialog';
import { SettingsTab } from './SettingsTab';
import type { Pipeline } from './types';

vi.mock('@/features/contacts/ContactPicker', () => ({
    ContactPicker: ({ onChange }: { onChange: (c: unknown) => void }) => (
        <button type="button" onClick={() => onChange({ id: 'ct_1', name: 'Ana', email: null, phone: null })}>
            elegir
        </button>
    ),
}));
vi.mock('./SiteFormsCard', () => ({ SiteFormsCard: () => null }));

const workspace = { id: 'ws_1', name: 'Asesorías', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['useLeads', 'manageServices'] } as unknown as Workspace;
const stages = (extra: string): Pipeline['stages'] => [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: extra, label: extra === 'demo' ? 'Demo' : 'Contactado', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
    { key: 'lost', label: 'Perdido', kind: 'lost' },
];
const main: Pipeline = { id: 'lpl_1', name: 'Ventas', is_default: true, stages: stages('contacted') };
const b2b: Pipeline = { id: 'lpl_2', name: 'Empresas', is_default: false, stages: stages('demo'), intake: { services: ['Empresarial'], origins: ['quote'] } };

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('más de un embudo (0.78.0)', () => {
    it('al crear un lead se elige el embudo y la etapa por la que entra; viene marcado el que se mira', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ld_1' });
        const user = userEvent.setup();
        render(wrap(<NewLeadDialog open onOpenChange={() => undefined} onCreated={() => undefined} pipelines={[main, b2b]} pipeline="lpl_2" />));
        expect(screen.getByLabelText<HTMLSelectElement>('Embudo').value).toBe('lpl_2');
        // Solo etapas abiertas.
        expect([...screen.getByLabelText<HTMLSelectElement>('Etapa de llegada').options].map((o) => o.text)).toEqual(['Nuevo', 'Demo']);
        await user.selectOptions(screen.getByLabelText('Etapa de llegada'), 'demo');
        await user.click(screen.getByText('elegir'));
        await user.click(screen.getByRole('button', { name: 'Crear lead' }));
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[1]).toMatchObject({ contact_id: 'ct_1', pipeline: 'lpl_2', stage: 'demo' });
    });

    it('con un solo embudo no pregunta ni manda nada nuevo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ld_1' });
        const user = userEvent.setup();
        render(wrap(<NewLeadDialog open onOpenChange={() => undefined} onCreated={() => undefined} pipelines={[main]} />));
        expect(screen.queryByLabelText('Embudo')).toBeNull();
        await user.click(screen.getByText('elegir'));
        await user.click(screen.getByRole('button', { name: 'Crear lead' }));
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[1]).not.toHaveProperty('pipeline');
    });

    it('pasar a otro embudo pide la etapa de llegada', async () => {
        const confirm = vi.fn();
        const user = userEvent.setup();
        render(wrap(<MoveFunnelDialog pipelines={[b2b]} loading={false} onCancel={() => undefined} onConfirm={confirm} />));
        await user.selectOptions(screen.getByLabelText('Etapa de llegada'), 'demo');
        await user.click(screen.getByRole('button', { name: 'Pasar al embudo' }));
        expect(confirm).toHaveBeenCalledWith(b2b, 'demo');
    });

    it('cada embudo propio dice qué leads recibe y se cambia al editarlo', async () => {
        const rules = { points: {}, thresholds: { warm: 40, hot: 70 }, pricing_paths: [], service_cities: [], personal_domains: [], ai_max_points: 20 };
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(
                url.includes('/leads/settings')
                    ? { scoring: rules, alerts: {}, assignment: { mode: 'none' }, assistant: {}, sellers: [], signals: [], free_email_domains: [], whatsapp_templates: [], chat_leads: 'auto', pipelines: [main, b2b], can_manage: true }
                    : url.includes('/leads/asks')
                      ? { can_manage: true, max: 8, fields: [], pipelines: [] }
                      : url.includes('/leads/lost-reasons')
                        ? { on: false, can_manage: true, max: 15, to_group: 0, reasons: [] }
                        : url.includes('/sales-quotes/settings')
                          ? settingsState()
                          : { data: [] },
            ),
        );
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        const user = userEvent.setup();
        render(wrap(<SettingsTab />));
        expect(await screen.findByText('Recibe: Empresarial, Cotización.')).toBeInTheDocument();
        expect(screen.getByText('Recibe los leads que ningún otro embudo pide.')).toBeInTheDocument();
        const edit = screen.getAllByRole('button', { name: 'Editar' });
        await user.click(edit[edit.length - 1] as HTMLElement);
        await user.click(screen.getByRole('button', { name: 'Formulario de Google Ads' }));
        const name = screen.getByLabelText('Nombre');
        await user.click(name.closest('form')?.querySelector('button[type=submit]') as HTMLElement);
        await waitFor(() => expect(put).toHaveBeenCalled());
        expect(put.mock.calls[0]?.[1]).toMatchObject({ name: 'Empresas', intake: { services: ['Empresarial'], origins: ['quote', 'google_lead_form'] } });
    });
});
