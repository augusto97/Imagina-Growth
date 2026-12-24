import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n, { loadTexts } from '@/lib/i18n';
import type { FlowOptions, GraphNode, TemplateOption } from '../types';
import { describeNode } from './describe';
import { NodePanel } from './NodePanel';

/* «Con el chat abierto, como mensaje del chat» en el paso de WhatsApp (0.94.0): apagado, con el motivo cuando la plantilla no puede. */

const t = i18n.t.bind(i18n);
const NAME = 'Con el chat abierto, como mensaje del chat';
const OFFICIAL = { name: 'Ventas', provider: 'meta_cloud', official: true, marketing: true, templates: true, buttons: true, media: true };

const template = (id: string, chat_fits: boolean | null): TemplateOption => ({ id, name: id, channel: 'whatsapp', category: 'marketing', library_key: null, status: 'ready', preview: 'Hola', wa_status: 'APPROVED', chat_fits });
const options = (whatsapp: FlowOptions['whatsapp']) =>
    ({ nodes: [], events: [], templates: [template('tpl_si', true), template('tpl_no', false)], segments: [], flows: [], date_attributes: [], threshold_metrics: [], whatsapp }) as FlowOptions;

const workspace = { id: 'ws_1', name: 'Tenis del Eje', slug: 'eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageMarketing'], requires_two_factor: false } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const step = (config: Record<string, unknown> = {}): GraphNode => ({ id: 'w1', type: 'send_whatsapp', config: { template_id: 'tpl_si', kind: 'marketing', ...config } });
let last: Record<string, unknown> = {};

function Panel({ config, whatsapp = OFFICIAL }: { config?: Record<string, unknown>; whatsapp?: FlowOptions['whatsapp'] }) {
    const [node, setNode] = useState(step(config));
    return (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <NodePanel
                        node={node}
                        options={options(whatsapp)}
                        issues={[]}
                        readOnly={false}
                        webhookSecret={null}
                        onChange={(next) => {
                            last = next;
                            setNode({ ...node, config: next });
                        }}
                        onDelete={() => undefined}
                    />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeAll(() => loadTexts(['flows', 'campaigns-pace', 'templates', 'campaigns', 'channels']));

afterEach(() => {
    cleanup();
    last = {};
});

describe('con el chat abierto, como mensaje del chat', () => {
    it('viene apagado y se prende con un toque; el paso lo dice', async () => {
        const user = userEvent.setup();
        render(<Panel />);
        const option = screen.getByRole('switch', { name: NAME });
        expect(option).not.toBeChecked();
        expect(screen.getByText(/Si el chat ya se cerró cuando va a salir, sale la plantilla/)).toBeInTheDocument();
        await user.click(option);
        expect(last).toMatchObject({ chat_when_open: true, template_id: 'tpl_si' });
        expect(describeNode(t, step({ chat_when_open: true }), { options: options(OFFICIAL) }).details).toContain(NAME);
        expect(describeNode(t, step(), { options: options(OFFICIAL) }).details).not.toContain(NAME);
    });

    it('con una plantilla que no puede dice por qué y no deja prenderlo', () => {
        render(<Panel config={{ template_id: 'tpl_no' }} />);
        expect(screen.getByRole('switch', { name: NAME })).toBeDisabled();
        expect(screen.getByText(/Este mensaje siempre sale como plantilla/)).toBeInTheDocument();
        expect(describeNode(t, step({ template_id: 'tpl_no', chat_when_open: true }), { options: options(OFFICIAL) }).details).not.toContain(NAME);
    });

    it('sin un número oficial no aparece: no usa plantillas', () => {
        render(<Panel whatsapp={{ ...OFFICIAL, provider: 'zender', official: false, templates: false }} />);
        expect(screen.queryByRole('switch', { name: NAME })).toBeNull();
    });
});
