import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { aiFixNow } from '@/features/inbox/AiReply';
import { ChatMessages } from '@/features/inbox/ChatMessages';
import type { ChatMessage, ConversationDetail } from '@/features/inbox/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import {
    baseText,
    basisKey,
    basisLink,
    checkBlocked,
    checkOutcome,
    type Correction,
    type CorrectionCheck,
    type CorrectionProposal,
    type CorrectionTests,
    costText,
    notRun,
    type ReplyBasis,
    testsToRun,
} from './reply';
import type { ProposalChange } from './types';

/*
 * «En qué se basó» y «Corregir» una respuesta de la IA desde el chat (0.87.0, inteligencia.md §6.25): en palabras y sin nada interno, con
 * el antes y el después a la vista, diciendo antes cuántas pruebas gasta, el resultado en una frase y «Deshacer».
 */

const TURN = 'agt_01JQ8W0Z5Y6X7V8T9S0R1Q2P3N';
const base = (abilities: string[]) =>
    ({
        id: 'ws_1', name: 'Pinturas La 14', slug: 'pinturas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
        abilities, capabilities: { store: true, services: false }, requires_two_factor: false,
    }) as unknown as Workspace;
const owner = base(['viewWorkspace', 'useInbox', 'manageInbox']);
const agent = base(['viewWorkspace', 'useInbox']);

const message = (over: Partial<ChatMessage>): ChatMessage => ({
    id: 'msg_1', direction: 'out', kind: 'service', source: 'inbox', type: 'text', text: 'No hacemos envíos a Cali.', edited: false, template: null, status: 'sent', author: { kind: 'ai', name: 'Agente con IA' },
    attachments: [], failed_reason: null, media_url: null, at: '2026-12-21T15:00:00Z', delivered_at: null, read_at: null, ...over,
});
const chat = (messages: ChatMessage[]): ConversationDetail =>
    ({
        id: 'cnv_1', contact: { id: 'ct_1', name: 'Laura Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'auto', ai_hold: null,
        unread_count: 0, last_message_at: null, window_open: true, has_more: false, notes: [], events: [], messages,
    }) as unknown as ConversationDetail;

const basisOf = (over: Partial<ReplyBasis> = {}): ReplyBasis => ({
    id: TURN, customer: '¿Hacen envíos a Cali?', reply: 'No hacemos envíos a Cali.', fixed: false, handoff_reason: null, items: [{ kind: 'source', name: 'Envíos a otras ciudades', id: 'kns_1' }],
    memory: { facts: [], forgotten: 0 }, base: { profile: true, instructions: true, rules: 4 }, can_manage: true, ...over,
});
const tests: CorrectionTests = { others: 5, own: false, per_run: 25, runs_left: 20, ai: true };
const change: ProposalChange = { op: 'edit', ref: 'profile:shipping', type: 'profile', label: 'Envíos', question: null, before: 'Enviamos solo a Bogotá.', after: 'Enviamos a Bogotá y a Cali.' };
const proposalOf = (over: Partial<CorrectionProposal> = {}, changes = [change], text = 'Lo pongo en los envíos de tu ficha.'): CorrectionProposal => ({
    message: { id: 'atm_1', role: 'agent', text, ask: null, changes, change_status: changes.length > 0 ? 'pending' : null, origin: 'ai', created_at: null }, can_manage: true, tests, ...over,
});
const checkOf = (over: Partial<CorrectionCheck> = {}): CorrectionCheck => ({ id: 'atr_1', status: 'done', total: 6, done: 6, own: { status: 'pass', reply: 'Sí, enviamos a Cali.', why: null }, broken: [], still: [], first: [], errors: 0, ...over });
const correctionOf = (over: Partial<Correction> = {}): Correction => ({
    id: 'atm_1', status: 'applied', mine: true, by: 'Dueño', at: '2026-12-21T15:05:00Z', undone_by: null, undone_at: null, changes: [change], can_undo: true, test: { id: 'atc_1', name: '¿Hacen envíos a Cali?' }, check: null,
    tests: { ...tests, own: true }, ...over,
});

/** Lo que responde el hub en `agent/turns/{turno}/…`: cada paso, lo que se le diga. */
function hub(answers: { basis?: ReplyBasis; correction?: Correction | null | (() => Correction | null); propose?: unknown; apply?: unknown; check?: unknown; undo?: unknown }) {
    const give = (v: unknown) => (v instanceof Error ? Promise.reject(v) : Promise.resolve(typeof v === 'function' ? (v as () => unknown)() : v));
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/basis')) return give(answers.basis ?? basisOf());
        if (url.endsWith('/correction')) return give(typeof answers.correction === 'function' ? { correction: answers.correction() } : { correction: answers.correction ?? null });
        return Promise.resolve({ data: [] });
    });
    const post = vi.spyOn(api, 'post').mockImplementation((url: string) => {
        const step = url.split('/').pop() ?? '';
        if (step === 'correction') return give(answers.propose ?? proposalOf());
        if (step === 'dismiss') return Promise.resolve({ dismissed: true });
        return give(answers[step as 'apply' | 'check' | 'undo']);
    });
    return { get, post };
}

const url = `/api/w/ws_1/agent/turns/${TURN}`;
function Where() {
    const { pathname, search } = useLocation();
    return <output data-testid="where">{pathname + search}</output>;
}
const where = () => screen.getByTestId('where').textContent;
function wrap(node: ReactNode, workspace: Workspace, at: string) {
    const me = { user: { id: 'usr_1', name: 'Dueño', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };
    return (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[at]}>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        {node}
                        <Where />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>
    );
}
const openChat = (over: Partial<ChatMessage> = {}, workspace = owner, at = '/w/ws_1/bandeja/cnv_1') => render(wrap(<ChatMessages c={chat([message({ ai_turn: TURN, ...over })])} />, workspace, at));
const box = () => screen.findByRole('dialog', undefined, { timeout: 5000 });
/** Abre «Corregir», escribe y pide el cambio. */
async function correct(user: ReturnType<typeof userEvent.setup>, text = 'Sí enviamos a Cali.') {
    await user.click(screen.getByRole('button', { name: 'Corregir' }));
    const dialog = await box();
    await user.type(within(dialog).getByLabelText('¿Qué debió responder?'), text);
    await user.click(within(dialog).getByRole('button', { name: 'Ver el cambio' }));
    return dialog;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('la lógica', () => {
    const t = i18n.t;
    const say = (item: Parameters<typeof basisKey>[0]) => {
        const key = basisKey(item);
        return key === null ? null : t(`agentReply.items.${key}`, { name: item.name, count: item.count ?? 1 });
    };

    it('dice cada cosa en palabras', () => {
        expect(say({ kind: 'source', name: 'Envíos a otras ciudades' })).toBe('Leyó: Envíos a otras ciudades');
        expect(say({ kind: 'search', name: 'tenis rojos', count: 3 })).toBe('Buscó en tu tienda: tenis rojos (3 resultados)');
        expect(say({ kind: 'search', name: 'tenis rojos', count: 1 })).toBe('Buscó en tu tienda: tenis rojos (1 resultado)');
        expect(say({ kind: 'search', name: 'tenis rojos', count: 0 })).toBe('Buscó en tu tienda: tenis rojos (no encontró nada)');
        expect(say({ kind: 'search', state: 'failed', name: 'tenis' })).toBe('Quiso buscar en tu tienda y no le respondió');
        expect(say({ kind: 'order', name: '10683' })).toBe('Consultó el pedido 10683');
        expect(say({ kind: 'order', name: '99', state: 'missing' })).toBe('Buscó el pedido 99 y no lo encontró');
        expect(say({ kind: 'procedure', name: 'Cambios' })).toBe('Siguió el procedimiento Cambios');
        expect(say({ kind: 'photos', name: 'Tenis Urban', count: 1 })).toBe('Mandó la foto de Tenis Urban');
        expect(say({ kind: 'system', name: 'Inventario', state: 'confirm' })).toBe('Iba a usar «Inventario» en tu sistema y pidió confirmación');
        expect(say({ kind: 'reviews', name: 'Tenis Urban' })).toBe('Leyó las reseñas de Tenis Urban');
        expect(say({ kind: 'reviews' })).toBe('Leyó las reseñas de tu negocio');
        expect(say({ kind: 'reviews', state: 'missing' })).toBe('Buscó reseñas publicadas y no había');
        expect(say({ kind: 'later', name: '10683' })).toBe('Quedó de avisarle cuando haya novedad del pedido 10683');
        expect(say({ kind: 'team_answer', name: '¿Hay tallas grandes?' })).toBe('Tuvo en cuenta lo que tu equipo contestó a: ¿Hay tallas grandes?');
        expect(say({ kind: 'identity', state: 'missing' })).toBe('Le pidió comprobar quién es antes de darle sus datos');
        expect(say({ kind: 'identity' })).toBe('Ya había comprobado quién es');
        // Un permiso por cada cosa (0.90.0): lo que pidió en vez de hacerlo, lo que hizo sola y lo que decidió el equipo.
        expect(say({ kind: 'system', name: 'Reservar mesa', state: 'team' })).toBe('Le pidió permiso a tu equipo para usar «Reservar mesa»');
        expect(say({ kind: 'own', name: 'Mandar un cobro', state: 'team' })).toBe('Le pidió permiso a tu equipo: «Mandar un cobro»');
        expect(say({ kind: 'own', name: 'Cancelar una cita', state: 'confirm' })).toBe('Le pidió confirmación al cliente: «Cancelar una cita»');
        expect(say({ kind: 'own', name: 'Mover una cita', state: 'ok' })).toBe('Usó «Mover una cita»');
        expect(say({ kind: 'team_decision', name: 'Reservar mesa: 4 personas' })).toBe('Tuvo en cuenta lo que tu equipo decidió sobre: Reservar mesa: 4 personas');
        expect(say({ kind: 'moment', name: 'Hoy cerramos a las 3' })).toBe('Tuvo en cuenta el aviso del momento: Hoy cerramos a las 3');
    });

    it('lo que este panel todavía no conoce, o llega sin nombre, no se muestra', () => {
        expect(basisKey({ kind: 'algo_nuevo', name: 'x' })).toBeNull();
        expect(basisKey({ kind: 'order' })).toBeNull();
        expect(basisKey({ kind: 'source', name: '' })).toBeNull();
    });

    it('cada tipo que manda el hub tiene su frase, en singular y en plural', () => {
        const kinds = ['follow_up', 'source', 'not_found', 'search', 'product', 'photos', 'order', 'order_change', 'cart', 'points', 'system', 'own', 'team_decision', 'services', 'slots', 'appointments', 'appointment_cancelled', 'balance',
            'packages', 'packages_for_sale', 'package_link', 'quote', 'sales_quote', 'sales_quotes', 'case', 'cases', 'case_added', 'charge', 'qualification', 'reviews', 'file', 'asked_team', 'team_answer', 'moment', 'later', 'identity', 'procedure', 'team', 'forms', 'catalog_order', 'media', 'ad'];
        for (const kind of kinds) {
            for (const state of [undefined, 'ok', 'failed', 'missing', 'confirm', 'team'] as const) {
                for (const count of [undefined, 0, 1, 2]) {
                    const text = say({ kind, name: 'X', state, count });
                    expect(text, `${kind} ${state} ${count}`).toBeTruthy();
                    expect(text, `${kind} ${state} ${count}`).not.toMatch(/agentReply|\{\{/);
                }
            }
        }
    });

    it('los enlaces llevan a donde se cambia; a lo que ya no existe, no', () => {
        expect(basisLink({ kind: 'source', name: 'Envíos', id: 'kns_1' }, 'ws_1')).toBe('/w/ws_1/bandeja/agente?seccion=conocimiento&fuente=kns_1');
        expect(basisLink({ kind: 'source', name: 'Envíos', id: 'kns_1', gone: true }, 'ws_1')).toBeNull();
        expect(basisLink({ kind: 'procedure', name: 'Cambios', id: 'apr_1' }, 'ws_1')).toContain('parte=procedimientos');
        expect(basisLink({ kind: 'order', name: '10683' }, 'ws_1')).toBeNull();
    });

    it('lo que siempre tiene en cuenta va en una frase', () => {
        expect(baseText({ profile: true, instructions: true, rules: 4 }, t, 'es-CO')).toBe('la ficha de tu negocio, tus instrucciones y 4 reglas que aprendió');
        expect(baseText({ profile: false, instructions: true, rules: 0 }, t, 'es-CO')).toBe('tus instrucciones');
        expect(baseText({ profile: false, instructions: false, rules: 0 }, t, 'es-CO')).toBeNull();
        expect(baseText(null, t, 'es-CO')).toBeNull();
    });

    it('dice cuántas pruebas gasta antes de correrlas, y las que no caben', () => {
        expect(testsToRun(tests, true)).toEqual({ total: 6, own: true, others: 5, left: 0 });
        expect(costText(tests, true, t)).toBe('Comprobar corre 6 pruebas con la IA: la de esta respuesta y las 5 que ya tienes.');
        expect(costText(tests, false, t)).toBe('Comprobar corre con la IA las 5 pruebas que ya tienes.');
        expect(costText({ ...tests, others: 0 }, true, t)).toBe('Comprobar corre 1 prueba con la IA: la de esta respuesta.');
        expect(costText({ ...tests, others: 1 }, true, t)).toBe('Comprobar corre 2 pruebas con la IA: la de esta respuesta y otra que ya tienes.');
        // La de esta respuesta ya existe: corre aunque no se vuelva a guardar.
        expect(testsToRun({ ...tests, own: true }, false).total).toBe(6);
        expect(costText({ ...tests, others: 30 }, true, t)).toBe('Comprobar corre 25 pruebas con la IA: la de esta respuesta y las 24 que ya tienes. Otras 6 quedan sin correr: caben 25 por vez.');
    });

    it('sin IA, sin cupo o sin nada que correr, dice por qué no se puede comprobar', () => {
        expect(checkBlocked(tests, true)).toBeNull();
        expect(checkBlocked({ ...tests, ai: false }, true)).toBe('ai');
        expect(checkBlocked({ ...tests, runs_left: 0 }, true)).toBe('runs');
        expect(checkBlocked({ ...tests, others: 0 }, false)).toBe('none');
        expect(checkBlocked(null, true)).toBe('none');
    });

    it('el resultado: lo que empeoró es lo que antes salía bien', () => {
        const failing = { id: 'atc_2', name: 'garantía', before_at: null, why: null };
        expect(checkOutcome(checkOf())).toBe('good');
        expect(checkOutcome(checkOf({ still: [failing], first: [failing] }))).toBe('good');
        expect(checkOutcome(checkOf({ broken: [failing] }))).toBe('broken');
        expect(checkOutcome(checkOf({ broken: [failing], own: { status: 'fail', reply: null, why: null } }))).toBe('own');
        expect(checkOutcome(checkOf({ own: { status: 'error', reply: null, why: null } }))).toBe('error');
        expect(checkOutcome(checkOf({ own: null, total: 2, done: 2, errors: 2 }))).toBe('error');
        expect(checkOutcome(checkOf({ status: 'running', done: 2 }))).toBe('running');
        // Una que no corrió no es una que falló: se dice aparte.
        expect(notRun(checkOf({ errors: 1 }))).toBe(1);
        expect(notRun(checkOf({ status: 'failed', done: 4 }))).toBe(2);
    });
});

describe('en el chat', () => {
    it('la burbuja dice lo que se acaba de hacer hasta que el hub diga algo distinto', () => {
        const m = message({ ai_turn: TURN, ai_fix: null });
        expect(aiFixNow(m, {})).toBeNull();
        expect(aiFixNow(m, { [TURN]: { fix: 'applied', was: null } })).toBe('applied');
        // Otra persona la deshizo: manda lo que llega.
        expect(aiFixNow({ ...m, ai_fix: 'sent' }, { [TURN]: { fix: 'applied', was: null } })).toBe('sent');
        expect(aiFixNow(message({ ai_fix: undefined }), {})).toBeNull();
    });
});

describe('«En qué se basó»', () => {
    it('cuenta lo que leyó, consultó y recordaba; quien administra el agente va a cada fuente', async () => {
        hub({
            basis: basisOf({
                items: [{ kind: 'source', name: 'Envíos a otras ciudades', id: 'kns_1' }, { kind: 'source', name: 'Cambios', gone: true }, { kind: 'search', name: 'tenis rojos', count: 3 }, { kind: 'de_otra_version', name: 'clave_interna' }],
                memory: { facts: ['Vive en Cali'], forgotten: 1 },
                handoff_reason: 'ready_to_buy',
            }),
        });
        const user = userEvent.setup();
        openChat();
        await user.click(screen.getByRole('button', { name: 'En qué se basó' }));
        const dialog = within(await box());
        const list = within(await dialog.findByRole('list', { name: 'Lo que usó' }));
        expect(list.getByText('Leyó: Envíos a otras ciudades')).toBeTruthy();
        expect(list.getByText('Leyó: Cambios (ya no existe)')).toBeTruthy();
        expect(list.getByText('Buscó en tu tienda: tenis rojos (3 resultados)')).toBeTruthy();
        expect(list.getByText('Vive en Cali')).toBeTruthy();
        expect(list.getByText('Y un dato más que ya se borró.')).toBeTruthy();
        expect(list.getByText('Pasó el chat a tu equipo: el cliente quiere comprar: falta cerrar la venta.')).toBeTruthy();
        expect(dialog.queryByText(/clave_interna/)).toBeNull();
        expect(dialog.getByText('También tuvo en cuenta la ficha de tu negocio, tus instrucciones y 4 reglas que aprendió.')).toBeTruthy();
        expect(dialog.getByText('¿Hacen envíos a Cali?')).toBeTruthy();
        expect(dialog.getAllByRole('link').map((a) => [a.getAttribute('aria-label'), a.getAttribute('href')])).toEqual([['Ver: Envíos a otras ciudades', '/w/ws_1/bandeja/agente?seccion=conocimiento&fuente=kns_1']]);

        // De ahí se corrige sin salir.
        await user.click(dialog.getByRole('button', { name: 'Corregir' }));
        expect(await dialog.findByRole('heading', { name: 'Corregir esta respuesta' })).toBeTruthy();
        expect(document.activeElement).toBe(dialog.getByLabelText('¿Qué debió responder?'));
    });

    it('sin nada que consultar lo dice, y un mensaje fijo no lo escribió la IA', async () => {
        hub({ basis: basisOf({ items: [], can_manage: false }) });
        const user = userEvent.setup();
        const { unmount } = openChat({}, agent);
        await user.click(screen.getByRole('button', { name: 'En qué se basó' }));
        expect(await within(await box()).findByText('No tuvo que buscar nada: respondió con la ficha de tu negocio, tus instrucciones y 4 reglas que aprendió.')).toBeTruthy();
        unmount();

        hub({ basis: basisOf({ items: [], fixed: true, base: null, handoff_reason: 'keyword' }) });
        openChat();
        await user.click(screen.getByRole('button', { name: 'En qué se basó' }));
        const dialog = within(await box());
        expect(await dialog.findByText('Es un mensaje fijo: la IA no lo escribió.')).toBeTruthy();
        expect(dialog.getByText('Pasó el chat a tu equipo: el cliente pidió hablar con alguien.')).toBeTruthy();
    });
});

describe('«Corregir»', () => {
    it('ve el antes y el después, aplica y comprueba, y deshace, sin salir del chat', async () => {
        let now: Correction | null = null;
        const running = correctionOf({ check: checkOf({ status: 'running', done: 2, own: { status: 'waiting', reply: null, why: null } }), tests: null });
        const { post } = hub({ correction: () => now, apply: { correction: running, problems: {} }, undo: { correction: correctionOf({ status: 'undone', can_undo: false, test: null }), fix: null } });
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
        openChat();
        const dialog = within(await correct(user));
        expect(post).toHaveBeenCalledWith(`${url}/correction`, { text: 'Sí enviamos a Cali.' });

        // El cambio, con el antes y el después, y lo que cuesta comprobarlo.
        expect(await dialog.findByRole('heading', { name: 'Así quedaría' })).toBeTruthy();
        expect(dialog.getByText('Antes:').closest('p')?.textContent).toContain('Enviamos solo a Bogotá.');
        expect(dialog.getByText('Después:').closest('p')?.textContent).toContain('Enviamos a Bogotá y a Cali.');
        expect(dialog.getByRole<HTMLInputElement>('checkbox').checked).toBe(true);
        expect(dialog.getByText('Comprobar corre 6 pruebas con la IA: la de esta respuesta y las 5 que ya tienes. «Solo aplicar» no gasta.')).toBeTruthy();

        now = running;
        await user.click(dialog.getByRole('button', { name: 'Aplicar y comprobar (6 pruebas)' }));
        expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/apply`, { save_test: true, check: true });
        expect(await dialog.findByText('Comprobando: 2 de 6')).toBeTruthy();
        // Mientras comprueba, la burbuja ya lo dice.
        expect(screen.getByText('Corregida')).toBeTruthy();

        now = correctionOf({ check: checkOf() });
        await act(() => vi.advanceTimersByTimeAsync(2600));
        expect(await dialog.findByText('Quedó bien y nada empeoró')).toBeTruthy();
        expect(dialog.getByText('Sí, enviamos a Cali.')).toBeTruthy();

        await user.click(dialog.getByRole('button', { name: 'Deshacer' }));
        expect(await dialog.findByText('Todo quedó como estaba')).toBeTruthy();
        expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/undo`);
        expect(dialog.queryByRole('button', { name: 'Deshacer' })).toBeNull();
        // Deshecha no hay nada que comprobar, mande lo que mande el hub.
        expect(dialog.queryByRole('button', { name: /^Comprobar/ })).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Listo' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getByRole('button', { name: 'Corregir' })).toBeTruthy();
        expect(where()).toBe('/w/ws_1/bandeja/cnv_1');
    });

    it('«Solo aplicar» no corre nada; después se puede comprobar sabiendo cuántas son', async () => {
        const applied = correctionOf();
        const { post } = hub({ correction: applied, apply: { correction: applied, problems: {} }, check: { correction: correctionOf({ check: checkOf(), tests: null }) } });
        const user = userEvent.setup();
        openChat();
        const dialog = within(await correct(user));
        await user.click(await dialog.findByRole('checkbox'));
        // El botón también dice cuántas: en un celular la frase puede quedar abajo, sin verse.
        expect(dialog.getByRole('button', { name: 'Aplicar y comprobar (5 pruebas)' })).toBeTruthy();
        await user.click(dialog.getByRole('button', { name: 'Solo aplicar' }));
        expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/apply`, { save_test: false, check: false });
        expect(await dialog.findByText('Listo: ya lo sabe')).toBeTruthy();
        expect(dialog.getByText('Comprobar corre 6 pruebas con la IA: la de esta respuesta y las 5 que ya tienes.')).toBeTruthy();
        await user.click(dialog.getByRole('button', { name: 'Comprobar' }));
        expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/check`);
        expect(await dialog.findByText('Quedó bien y nada empeoró')).toBeTruthy();
    });

    it('dice cuál empeoró, por qué y desde cuándo; las que ya fallaban van aparte', async () => {
        const why = { text: 'Responder garantía', kind: 'must' as const, reason: 'No dijo que son 12 meses.' };
        hub({
            correction: correctionOf({
                check: checkOf({ broken: [{ id: 'atc_2', name: 'Garantía de la pintura', before_at: '2026-12-19T15:00:00Z', why }], still: [{ id: 'atc_3', name: 'Horario', before_at: null, why: null }], errors: 1 }),
            }),
        });
        const user = userEvent.setup();
        openChat({ ai_fix: 'applied' });
        await user.click(screen.getByRole('button', { name: 'Corregida' }));
        const dialog = within(await box());
        expect(await dialog.findByText('Quedó bien, pero ahora falla esta otra: «Garantía de la pintura»')).toBeTruthy();
        expect(dialog.getByText('Por qué falló: No dijo que son 12 meses.')).toBeTruthy();
        expect(dialog.getByText(/La última vez que se probó, el 19 de dic/)).toBeTruthy();
        expect(dialog.getByText('«Horario» ya fallaba antes de este cambio.')).toBeTruthy();
        expect(dialog.getByText('Una prueba no se pudo correr.')).toBeTruthy();
        expect(dialog.getByRole('button', { name: 'Deshacer' })).toBeTruthy();
    });

    it('si todavía no responde como se quería, lo que sigue es corregirla otra vez', async () => {
        hub({ correction: correctionOf({ check: checkOf({ own: { status: 'fail', reply: 'No sé.', why: { check: 'handoff', expected: false } } }) }) });
        const user = userEvent.setup();
        openChat({ ai_fix: 'applied' });
        await user.click(screen.getByRole('button', { name: 'Corregida' }));
        const dialog = within(await box());
        expect(await dialog.findByText('Todavía no responde como quieres')).toBeTruthy();
        expect(dialog.getByText('Se esperaba: Pasar el chat al equipo: No')).toBeTruthy();
        expect(dialog.getByText('No sé.')).toBeTruthy();
        await user.click(dialog.getByRole('button', { name: 'Corregir otra vez' }));
        expect(await dialog.findByLabelText('¿Qué debió responder?')).toBeTruthy();
    });

    it('quien no administra el agente la manda a revisión, sin hablar de pruebas', async () => {
        const sent = correctionOf({ status: 'sent', can_undo: false, test: null, tests: null });
        const { post } = hub({ basis: basisOf({ can_manage: false }), propose: proposalOf({ can_manage: false, tests: null }), correction: sent, apply: { correction: sent, problems: {} } });
        const user = userEvent.setup();
        openChat({}, agent);
        const dialog = within(await correct(user));
        const send = await dialog.findByRole('button', { name: 'Enviar a revisión' });
        expect(dialog.queryByRole('checkbox')).toBeNull();
        expect(dialog.queryByText(/pruebas?/)).toBeNull();
        await user.click(send);
        expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/apply`, { save_test: false, check: false });
        expect(await dialog.findByText('Está esperando revisión')).toBeTruthy();
        expect(dialog.queryByRole('link')).toBeNull();
        expect(screen.getByText('En revisión')).toBeTruthy();
    });

    it('si la IA necesita un dato lo pregunta ahí mismo', async () => {
        const { post } = hub({ propose: proposalOf({}, [], '¿Cuánto vale el envío a Cali?') });
        const user = userEvent.setup();
        openChat();
        const dialog = within(await correct(user));
        expect(await dialog.findByText('¿Cuánto vale el envío a Cali?')).toBeTruthy();
        const field = dialog.getByLabelText('Tu respuesta');
        expect((field as HTMLTextAreaElement).value).toBe('');
        await user.type(field, '$12.000{Control>}{Enter}{/Control}');
        expect(post).toHaveBeenLastCalledWith(`${url}/correction`, { text: '$12.000', after: 'atm_1' });
    });

    it('se puede cambiar el texto o quitar un cambio antes de aplicar', async () => {
        const rule: ProposalChange = { op: 'create', ref: null, type: 'rule', label: 'Regla', question: null, before: null, after: 'Ofrece el envío a Cali.' };
        const { post } = hub({ propose: proposalOf({}, [change, rule]), correction: correctionOf(), apply: { correction: correctionOf(), problems: { check: 'La IA no está disponible ahora.' } } });
        const user = userEvent.setup();
        openChat();
        const dialog = within(await correct(user));
        await user.click((await dialog.findAllByRole('button', { name: 'Editar' }))[0] as HTMLElement);
        const field = dialog.getByLabelText('Cómo quedaría');
        await user.clear(field);
        expect(dialog.getByRole('alert').textContent).toBe('Un cambio quedó vacío: escríbelo o quítalo.');
        expect(dialog.getByRole<HTMLButtonElement>('button', { name: 'Solo aplicar' }).disabled).toBe(true);
        await user.type(field, 'Enviamos a Cali por $12.000.');
        await user.click(dialog.getAllByRole('button', { name: 'Quitar' })[1] as HTMLElement);
        await user.click(dialog.getByRole('button', { name: 'Aplicar y comprobar (6 pruebas)' }));
        expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/apply`, { save_test: true, check: true, edits: { 0: { text: 'Enviamos a Cali por $12.000.' }, 1: { skip: true } } });
        // Se aplicó, pero no se pudo comprobar: lo dice.
        expect(await dialog.findByText('Se aplicó, pero falta algo')).toBeTruthy();
        expect(dialog.getByText('La IA no está disponible ahora.')).toBeTruthy();
    });

    it('si lo que tocaba cambió mientras tanto, se pide otra vez sin volver a escribir', async () => {
        hub({ apply: new ApiError(422, 'validation', '', { changes: 'Algo de lo que tocaba cambió mientras tanto.' }) });
        const user = userEvent.setup();
        openChat();
        const dialog = within(await correct(user));
        await user.click(await dialog.findByRole('button', { name: 'Solo aplicar' }));
        expect(await dialog.findByText('Algo de lo que tocaba cambió mientras tanto.')).toBeTruthy();
        expect(dialog.queryByRole('button', { name: 'Solo aplicar' })).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Pedirlo otra vez' }));
        expect((await dialog.findByLabelText<HTMLTextAreaElement>('¿Qué debió responder?')).value).toBe('Sí enviamos a Cali.');
    });

    it('cerrar con algo escrito o por aplicar pregunta antes, y no deja nada esperando', async () => {
        const { post } = hub({});
        const user = userEvent.setup();
        openChat();
        const dialog = within(await correct(user));
        await dialog.findByRole('heading', { name: 'Así quedaría' });
        await user.click(dialog.getByRole('button', { name: 'Cerrar' }));
        const question = within(await screen.findByRole('alertdialog'));
        await user.click(question.getByRole('button', { name: 'Cerrar sin guardar' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(`${url}/correction/atm_1/dismiss`));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('cerrada mientras comprueba, al terminar avisa y deja volver a verla', async () => {
        let now = correctionOf({ check: checkOf({ status: 'running', done: 1, own: { status: 'waiting', reply: null, why: null } }), tests: null });
        hub({ correction: () => now });
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
        openChat({ ai_fix: 'applied' });
        await user.click(screen.getByRole('button', { name: 'Corregida' }));
        const dialog = within(await box());
        await dialog.findByText('Comprobando: 1 de 6');
        await user.click(dialog.getAllByRole('button', { name: 'Cerrar' })[0] as HTMLElement);
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        now = correctionOf({ check: checkOf({ broken: [{ id: 'atc_2', name: 'Garantía', before_at: null, why: null }] }) });
        await act(() => vi.advanceTimersByTimeAsync(2600));
        const [told] = useToasts.getState().toasts;
        expect(told).toMatchObject({ title: 'La corrección no quedó del todo bien', tone: 'error', action: { label: 'Ver qué pasó' } });
        act(() => told?.action?.onClick());
        expect(await within(await box()).findByText('Quedó bien, pero ahora falla esta otra: «Garantía»')).toBeTruthy();
    });

    it('desde el aviso de la campana se abre sola, y si ya la deshicieron lo dice', async () => {
        hub({ correction: null });
        openChat({}, owner, `/w/ws_1/bandeja/cnv_1?correccion=${TURN}`);
        const dialog = within(await box());
        expect(await dialog.findByRole('heading', { name: 'Corrección deshecha' })).toBeTruthy();
        expect(where()).toBe('/w/ws_1/bandeja/cnv_1');
    });
});
