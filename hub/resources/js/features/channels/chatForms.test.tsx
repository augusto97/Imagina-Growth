import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { type ReactNode, useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { summarize } from '@/features/flows/catalog';
import { NodePanel } from '@/features/flows/builder/NodePanel';
import { describeNode } from '@/features/flows/builder/describe';
import type { FlowOptions, GraphNode } from '@/features/flows/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { WaTemplate, WhatsAppForms } from './api';
import { formFromTemplate } from './templates';
import { WaTemplateEditor } from './WaTemplateEditor';

/* Formularios de WhatsApp en el botón de una plantilla y como paso de una automatización (0.81.0). */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageMarketing'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const forms: WhatsAppForms = {
    available: true,
    kinds: [
        { kind: 'booking', reason: null, sources: [{ id: 'svc_1', name: 'Asesoría' }] },
        { kind: 'quote', reason: null, sources: [{ id: 'qc_1', name: 'Pintura de interiores' }] },
        { kind: 'qualify', reason: 'empty', sources: [] },
    ],
};

const wrap = (children: ReactNode) => (
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
        <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
    </QueryClientProvider>
);

beforeEach(() => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: forms });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('en una plantilla', () => {
    it('«Abrir un formulario» pide cuál, no ofrece agendar y lo manda con la plantilla', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: {} });
        render(wrap(<WaTemplateEditor open account="cha_1" template={null} linksBase="https://go.test" onClose={() => undefined} />));
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'cotiza' } });
        fireEvent.change(screen.getByLabelText('Mensaje'), { target: { value: 'Sigue tu cotización' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar botón' }));
        fireEvent.change(screen.getByRole('combobox', { name: 'Botones' }), { target: { value: 'FLOW' } });
        fireEvent.change(screen.getByRole('textbox', { name: 'Texto del botón' }), { target: { value: 'Cotizar' } });
        const picker = await screen.findByRole('combobox', { name: 'Formulario' });
        expect(screen.queryByRole('option', { name: 'Asesoría' })).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Enviar a revisión' }));
        expect(await screen.findByText('Elige el formulario que abre el botón.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();

        fireEvent.change(picker, { target: { value: 'quote|qc_1' } });
        fireEvent.click(screen.getByRole('button', { name: 'Enviar a revisión' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/wa-templates', expect.objectContaining({ buttons: [expect.objectContaining({ type: 'FLOW', text: 'Cotizar', form: { kind: 'quote', source: 'qc_1' } })] })));
    });

    it('al editarla conserva el formulario elegido', () => {
        const template = { form: { kind: 'quote', source: 'qc_1' }, components: [{ type: 'BODY', text: 'Hola' }, { type: 'BUTTONS', buttons: [{ type: 'FLOW', text: 'Cotizar' }] }] } as unknown as WaTemplate;
        expect(formFromTemplate(template, 'https://go.test').buttons[0]).toMatchObject({ type: 'FLOW', form: { kind: 'quote', source: 'qc_1' } });
    });
});

describe('en una automatización', () => {
    const options: FlowOptions = { nodes: [], events: [], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [] };
    let node: GraphNode;
    function Panel() {
        const [n, setN] = useState<GraphNode>({ id: 'f1', type: 'chat_form', config: { form: null, source_id: null } });
        node = n;
        return <NodePanel node={n} options={options} onChange={(config) => setN({ ...n, config })} onDelete={() => undefined} readOnly={false} webhookSecret={null} issues={[]} />;
    }

    it('el paso «Enviar un formulario» elige entre agendar, cotizar y calificar', async () => {
        render(wrap(<Panel />));
        const picker = await screen.findByRole('combobox', { name: 'Formulario' });
        expect(describeNode(i18n.t, node, { options, trigger: null } as never).incomplete).toBe(true);
        fireEvent.change(picker, { target: { value: 'booking|svc_1' } });
        expect(node.config).toEqual({ form: 'booking', source_id: 'svc_1' });
        expect(summarize(i18n.t, node, options)).toBe('Agendar una cita');
        expect(describeNode(i18n.t, node, { options, trigger: null } as never).incomplete).toBe(false);
    });
});
