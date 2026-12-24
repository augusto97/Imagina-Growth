import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { BrandTab } from '@/features/agency/BrandTab';
import { TemplatesTab } from '@/features/agency/TemplatesTab';
import { BoardsPage } from '@/features/boards/BoardsPage';
import { NotesPanel } from '@/features/contacts/profile/NotesPanel';
import { ActiveInstructions } from '@/features/inbox/AiChatExtras';
import { LaterBar } from '@/features/inbox/Later';
import { QuickRepliesCard } from '@/features/inbox/QuickReplies';
import type { ConversationDetail } from '@/features/inbox/types';
import { WebhooksTab } from '@/features/integrations/WebhooksTab';
import { QualificationTab } from '@/features/leads/QualificationTab';
import { SettingsTab } from '@/features/leads/SettingsTab';
import { settingsState } from '@/features/sales-quotes/fixtures';
import { SecurityPage } from '@/features/security/SecurityPage';
import { sessionsKey } from '@/features/security/sessions';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';

/*
 * Una sola regla para borrar (0.84.0, U11). Lo que no vuelve pregunta antes con el diálogo de la app: con su nombre, qué deja de
 * funcionar y el verbo en el botón. Lo pequeño (una nota, un vendedor, alguien de un tablero) se hace y ofrece «Deshacer».
 */

vi.mock('@/features/leads/SiteFormsCard', () => ({ SiteFormsCard: () => null }));

const sources = import.meta.glob<string>('../../**/*.{ts,tsx}', { query: '?raw', import: 'default', eager: true });

const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['editContacts', 'manageServices', 'useLeads', 'useInbox', 'manageWorkspace'] } as unknown as Workspace;

const me = { user: { id: 'usr_1', name: 'Laura', email: 'laura@cafe.co', two_factor_enabled: true }, workspaces: [], require_two_factor: true } as unknown as Me;

function mount(node: ReactNode, answers: Record<string, unknown>) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const hit = Object.keys(answers).find((part) => url.includes(part));
        return Promise.resolve((url.endsWith('/me') ? me : hit === undefined ? { data: [] } : answers[hit]) as never);
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity }, mutations: { retry: false } } });
    client.setQueryData(keys.me, me);
    client.setQueryData(sessionsKey, { sessions: [] });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return userEvent.setup({ pointerEventsCheck: 0 });
}

const erased = (answer: unknown = { ok: true }) => vi.spyOn(api, 'delete').mockResolvedValue(answer);
const undoLast = () => {
    const last = useToasts.getState().toasts.at(-1);
    expect(last?.action?.label).toBe('Deshacer');
    last?.action?.onClick();
    return last?.title;
};

const chat = (over: Partial<ConversationDetail> = {}) => ({ id: 'cnv_1', ...over }) as ConversationDetail;
const later = (over: object) => ({ data: { presets: [], max_days: 30, timezone: 'America/Bogota', window: null, reminders: [], scheduled: [], ...over } });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    // La ventana del navegador contesta que sí: si algo la usa, la prueba lo nota porque borra sin nuestro diálogo.
    vi.stubGlobal('confirm', () => true);
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

it('nadie pregunta con la ventana del navegador', () => {
    const using = Object.entries(sources)
        .filter(([file]) => !/\.test\.tsx?$/.test(file))
        .filter(([, code]) => /\bwindow\.(?:confirm|alert|prompt)\(/.test(code))
        .map(([file]) => file.replace('../../', ''));
    expect(using).toEqual([]);
});

describe('lo que no vuelve pregunta con su nombre', () => {
    const lead = { key: 'new', label: 'Nuevo', kind: 'open' };
    const pipeline = (id: string, name: string, main: boolean) => ({ id, name, is_default: main, stages: [lead, { key: 'won', label: 'Ganado', kind: 'won' }, { key: 'lost', label: 'Perdido', kind: 'lost' }], intake: { services: [], origins: [] } });
    const settings = (sellers: unknown[]) => ({
        '/leads/settings': {
            scoring: { points: {}, thresholds: { warm: 40, hot: 70 }, pricing_paths: [], service_cities: [], personal_domains: [], ai_max_points: 20 },
            alerts: {}, assignment: { mode: 'none' }, assistant: {}, sellers, signals: [], free_email_domains: [], whatsapp_templates: [], chat_leads: 'auto', can_manage: true,
            pipelines: [pipeline('lpl_1', 'Ventas', true), pipeline('lpl_2', 'Empresas', false)],
        },
        '/leads/asks': { can_manage: true, max: 8, fields: [], pipelines: [] },
        '/leads/lost-reasons': { on: false, can_manage: true, max: 15, to_group: 0, reasons: [] },
        '/sales-quotes/settings': settingsState(),
    });
    const domain = { id: 'dom_1', host: 'panel.miagencia.com', purpose: 'panel', workspace: null, status: 'verified', verified_at: null, last_error: null, records: [] };
    const branding = { accounts: [{ id: 'ac_1', name: 'Mi agencia', can_manage: true, branding: { brand_name: null, primary_color: null, sender_name: null, sender_email: null }, sender_verified_in: 0, workspaces: [], domains: [domain], cname_target: 'x' }] };
    const hook = { id: 'whk_1', name: 'Make', url: 'https://hook.make.test/x', events: ['order.paid'], include_pii: false, preset: null, status: 'active', consecutive_failures: 0, last_success_at: null, failing_since: null, holding: false, waiting: 0, next_probe_at: null, paused_reason: null, created_at: null };
    const set = { id: 'lqs_1', name: 'Fachadas', pipeline_id: null, services: [], active: true, questions: [{ key: 'q1', text: '¿Para qué es?', type: 'text', required: true }], routing: { rules: [], default: { action: 'owner' } } };

    it.each([
        {
            what: 'un embudo', node: <SettingsTab />, answers: settings([]), path: '/api/w/ws_1/leads/pipelines/lpl_2', title: '¿Borrar el embudo «Empresas»?', does: 'Borrar embudo',
            first: async (user: ReturnType<typeof userEvent.setup>) => {
                const edit = await screen.findAllByRole('button', { name: 'Editar' });
                await user.click(edit[edit.length - 1] as HTMLElement);
                await user.click(screen.getByRole('button', { name: 'Borrar embudo' }));
            },
        },
        {
            what: 'un juego de preguntas', node: <QualificationTab />, answers: { '/leads/qualification': { sets: [set], pipelines: [], links: { catalog: null, booking: '' }, can_manage: true } }, path: '/api/w/ws_1/leads/qualification/lqs_1', title: '¿Borrar las preguntas «Fachadas»?', does: 'Borrar',
            first: async (user: ReturnType<typeof userEvent.setup>) => {
                await user.click(await screen.findByRole('button', { name: 'Editar' }));
                await user.click(screen.getByRole('button', { name: 'Borrar' }));
            },
        },
        {
            what: 'el dominio de la agencia', node: <BrandTab />, answers: { '/agency/branding': branding }, path: '/api/w/ws_1/agency/domains/dom_1', title: '¿Quitar panel.miagencia.com?', does: 'Quitar',
            first: async (user: ReturnType<typeof userEvent.setup>) => user.click(await screen.findByRole('button', { name: 'Quitar' })),
        },
        {
            what: 'una plantilla de la agencia', node: <TemplatesTab />, path: '/api/w/ws_1/agency/templates/atp_1', title: '¿Borrar «Bienvenida» de la biblioteca?', does: 'Borrar',
            answers: { '/agency/templates': { templates: [{ id: 'atp_1', account_id: 'ac_1', kind: 'flow', name: 'Bienvenida', description: null, source_workspace: null, includes: { templates: 0, segments: 0 }, warnings: [], created_at: null, updated_at: null }] } },
            first: async (user: ReturnType<typeof userEvent.setup>) => user.click(await screen.findByRole('button', { name: 'Borrar' })),
        },
        {
            what: 'un webhook', node: <WebhooksTab ws="ws_1" overview={{ events: { chats: [], payments: [] } } as never} />, answers: { '/webhooks': { data: [hook] } }, path: '/api/w/ws_1/webhooks/whk_1', title: '¿Borrar «Make»?', does: 'Borrar',
            first: async (user: ReturnType<typeof userEvent.setup>) => {
                await user.click(await screen.findByRole('button', { name: 'Más opciones de Make' }));
                await user.click(await screen.findByRole('menuitem', { name: 'Borrar' }));
            },
        },
    ])('$what', async ({ node, answers, path, title, does, first }) => {
        const gone = erased();
        const user = mount(node, answers);
        await first(user);
        const dialog = await screen.findByRole('alertdialog', { name: title });
        expect(gone).not.toHaveBeenCalled();
        // El foco empieza en la respuesta que no borra nada, y cancelar no borra.
        expect(within(dialog).getByRole('button', { name: 'Cancelar' })).toHaveFocus();
        await user.click(within(dialog).getByRole('button', { name: 'Cancelar' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
        expect(gone).not.toHaveBeenCalled();

        // Si «Borrar» está en un menú, hay que volver a abrirlo.
        const again = screen.queryAllByRole('button', { name: does }).at(-1);
        await (again ? user.click(again) : first(user));
        await user.click(within(await screen.findByRole('alertdialog', { name: title })).getByRole('button', { name: does }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith(path));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    });

    it('la verificación en dos pasos', async () => {
        const gone = erased();
        const user = mount(<SecurityPage />, {});
        await user.click(await screen.findByRole('button', { name: 'Desactivar' }));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Desactivar la verificación en dos pasos?' });
        expect(gone).not.toHaveBeenCalled();
        await user.click(within(dialog).getByRole('button', { name: 'Desactivar' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/auth/user/two-factor-authentication'));
    });

    it('una respuesta rápida del equipo', async () => {
        const gone = erased();
        const user = mount(<QuickRepliesCard />, { '/quick-replies': { data: [{ id: 'qr_1', shortcut: 'pago', title: 'Datos de pago', body: 'Puedes pagar por transferencia', attachment: null, location: null }] } });
        await user.click(await screen.findByRole('button', { name: 'Borrar /pago' }));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Borrar la respuesta /pago?' });
        expect(gone).not.toHaveBeenCalled();
        await user.click(within(dialog).getByRole('button', { name: 'Borrar' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/inbox/quick-replies/qr_1'));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    });

    it('un mensaje programado: dice cuál es y «Cancelar» no se confunde con salir', async () => {
        const gone = erased();
        const user = mount(<LaterBar c={chat()} />, { '/later': later({ scheduled: [{ id: 'sch_1', type: 'text', at: '2027-01-05T14:00:00Z', local: '2027-01-05T09:00', status: 'scheduled', waiting: null, text: '¿Pudiste revisar la cotización?', file: null, template: null, keep_ai: true, cancel_on_reply: true, by: { id: 'usr_1', name: 'Laura' }, mine: true }] }) });
        await user.click(await screen.findByRole('button', { name: 'Cancelar el mensaje programado' }));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Cancelar el mensaje programado?' });
        expect(within(dialog).getByText('¿Pudiste revisar la cotización?')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Dejarlo programado' }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
        expect(gone).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: 'Cancelar el mensaje programado' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Sí, cancelarlo' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/scheduled/sch_1'));
    });

    it('lo pequeño: quitar un vendedor se hace y se puede deshacer', async () => {
        const gone = erased({ sellers: [], undo: 'cerrado' });
        const back = vi.spyOn(api, 'post').mockResolvedValue({ sellers: [] });
        const user = mount(<SettingsTab />, settings([{ id: 'lsl_1', user: { id: 'usr_2', name: 'Camilo Ruiz' }, phone: '+57 300 *** **33', services: [], active: true, open_leads: 2, last_assigned_at: null }]));
        await user.click(await screen.findByRole('button', { name: 'Quitar vendedor' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/leads/sellers/lsl_1'));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(undoLast()).toContain('Camilo Ruiz');
        await waitFor(() => expect(back).toHaveBeenCalledWith('/api/w/ws_1/leads/sellers/undo', { undo: 'cerrado' }));
    });
});

describe('lo pequeño se hace y ofrece «Deshacer»', () => {
    it('un recordatorio vuelve con su hora, su nota y su condición', async () => {
        const gone = erased();
        const back = vi.spyOn(api, 'post').mockResolvedValue({ data: {} });
        const user = mount(<LaterBar c={chat()} />, { '/later': later({ reminders: [{ id: 'rem_1', at: '2027-01-05T14:00:00Z', local: '2027-01-05T09:00', cancel_on_reply: true, note: 'Llamar' }] }) });
        await user.click(await screen.findByRole('button', { name: 'Quitar el recordatorio' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/reminders/rem_1'));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(undoLast()).toBe('Se quitó el recordatorio');
        await waitFor(() => expect(back).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/reminders', { at: '2027-01-05T09:00', cancel_on_reply: true, note: 'Llamar' }));
    });

    it('una instrucción para la IA de este chat', async () => {
        const gone = erased();
        const back = vi.spyOn(api, 'post').mockResolvedValue({ id: 'nt_2' });
        const user = mount(<ActiveInstructions c={chat({ ai_instructions: [{ id: 'nt_1', body: 'Ofrécele el envío gratis' }] as never })} />, {});
        await user.click(await screen.findByRole('button', { name: 'Quitar' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-instructions/nt_1'));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(undoLast()).toBe('La IA ya no sigue esa instrucción.');
        await waitFor(() => expect(back).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/notes', { body: 'Ofrécele el envío gratis', for_ai: true }));
    });

    it('una nota de la persona, con su botón a la vista en el celular', async () => {
        const gone = erased({ ok: true, undo: 'cerrado' });
        const back = vi.spyOn(api, 'post').mockResolvedValue({ data: [] });
        const user = mount(<NotesPanel contactId="ct_1" />, { '/notes': { data: [{ id: 'nt_1', body: 'Prefiere la tarde', author: 'Laura', mine: true, created_at: '2026-12-15T14:00:00Z' }] } });
        const button = await screen.findByRole('button', { name: 'Borrar la nota' });
        // Con el dedo no hay «pasar por encima»: ahí se ve siempre y se toca en 40 px.
        expect(button.className).toContain('pointer-coarse:opacity-100');
        expect(button.className).toContain('pointer-coarse:after:-inset-2.5');
        await user.click(button);
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/notes/nt_1'));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(undoLast()).toBe('Nota borrada');
        await waitFor(() => expect(back).toHaveBeenCalledWith('/api/w/ws_1/notes/undo', { undo: 'cerrado' }));
    });

    it('alguien que sale de un tablero vuelve a su columna y a su lugar', async () => {
        const card = (id: string, name: string) => ({ id, contact: { id: `ct_${id}`, name, phone: null }, chat: null, moved_at: null, moved_by: null });
        const column = { key: 'precios', label: 'Precios', color: 'yellow', count: 2 };
        const summary = { id: 'brd_1', name: 'Seguimiento', shared: true, mine: true, can_edit: true, total: 2, columns: [column] };
        const gone = erased();
        const back = vi.spyOn(api, 'post').mockResolvedValue({});
        const user = mount(<BoardsPage />, { '/boards/brd_1': { ...summary, columns: [{ ...column, cards: [card('a', 'Ana Gómez'), card('b', 'Luis Díaz')] }] }, '/boards': { data: [summary], limits: { boards: 10, columns: 10, cards: 500 } } });
        await user.click(await screen.findByRole('button', { name: /Luis Díaz/ }));
        await user.click(await screen.findByRole('menuitem', { name: 'Quitar del tablero' }));
        await waitFor(() => expect(gone).toHaveBeenCalledWith('/api/w/ws_1/boards/brd_1/cards/b'));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(undoLast()).toBe('Luis Díaz salió de Seguimiento');
        await waitFor(() => expect(back).toHaveBeenCalledWith('/api/w/ws_1/boards/brd_1/cards', { contact_id: 'ct_b', column: 'precios', index: 1 }));
    });
});
