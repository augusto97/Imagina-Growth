import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { inboxKeys } from './api';
import { useApprovalDrafts } from './approval';
import { TeamQuestionCard } from './TeamQuestionCard';
import type { AiApproval, AiQuestion, ApprovalField, ConversationDetail, QuoteCard } from './types';

/* La cotización que armó la IA y espera al equipo (0.92.0, docs/diseno/venta-en-el-chat.md §2.5): se ve por renglones y se manda. */

const workspace = { id: 'ws_1', name: 'Pinturas La 14', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['useInbox', 'manageInbox'] } as unknown as Workspace;
const ALLOW = '/api/w/ws_1/inbox/conversations/cnv_1/ai-question/atq_1/allow';

const line = (patch: Partial<QuoteCard['lines'][number]>): QuoteCard['lines'][number] => ({
    name: 'Vinilo blanco', unit: null, quantity: '2', price: '189900', amount: '379800.00', source: 'catalog', discount_type: 'percent', discount: null, tax_rate: null, optional: false, chosen: false, ...patch,
});
const LINES = [line({}), line({ name: 'Rodillo antigota', quantity: '3', price: '24900', amount: '74700.00' })];
const ADVICE = line({ name: 'Asesoría de color', quantity: '1', price: null, amount: null, source: 'ai' });

const quote = (patch: Partial<QuoteCard> = {}): QuoteCard => ({
    kind: 'quote', currency: 'COP', lines: LINES, terms: { taxes: 'none', tax_rate: null, deposit_type: 'none', deposit: null }, subtotal: '454500.00', tax: '0.00', total: '454500.00', deposit: '0.00', missing: 0,
    valid_until: '2027-01-08', note: null, review: [], was: null, path: 'leads?tab=cotizaciones&cotizacion=sqt_1', ...patch,
});

function fieldsOf(card: QuoteCard): ApprovalField[] {
    const base = { options: [], required: true, editable: true };
    return [
        { ...base, key: 'what', label: 'Qué lleva', type: 'string', value: null, text: 'de todo', editable: false },
        { ...base, key: 'valid_until', label: 'Vale hasta', type: 'date', value: card.valid_until, text: '8 de enero' },
        ...card.lines.flatMap((l, n): ApprovalField[] => [
            { ...base, key: `quantity:${n}`, label: l.name, type: 'number', value: l.quantity, text: '' },
            { ...base, key: `price:${n}`, label: l.name, type: 'money', value: l.price, text: '', required: l.price === null, currency: card.currency },
        ]),
    ];
}

function question(card: QuoteCard, wants: Partial<AiApproval> = {}, patch: Partial<AiQuestion> = {}): AiQuestion {
    return {
        id: 'atq_1', state: 'asks', kind: 'approval', question: 'Ana pide 2 cosas: $454.500', context: null, options: [], remember: false, asked_at: new Date().toISOString(), due_at: null, answer: null, answered_by: null, reason: null,
        approval: { name: 'Cotizar', system: 'tus cotizaciones', fields: fieldsOf(card), changed: [], decision: null, why: null, problem: null, cannot: null, wrote: null, card, ...wants }, ...patch,
    };
}

const detail = (questions: AiQuestion[]): ConversationDetail =>
    ({ id: 'cnv_1', contact: { id: 'cnt_1', name: 'Ana Gómez', relationship: null }, channel: 'whatsapp', window_state: 'open', window_open: true, window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(), status: 'open', assignee: null, labels: [], ai_mode: 'auto', ai_hold: null, ai_questions: questions, messages: [], notes: [] }) as unknown as ConversationDetail;

let onHub: ConversationDetail;

function Chat() {
    const chat = useQuery({ queryKey: inboxKeys.detail('ws_1', 'cnv_1'), queryFn: () => api.get<ConversationDetail>('/api/w/ws_1/inbox/conversations/cnv_1'), staleTime: Infinity }).data;
    return chat ? <TeamQuestionCard c={chat} /> : null;
}

function open(...questions: AiQuestion[]) {
    onHub = detail(questions);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(inboxKeys.detail('ws_1', 'cnv_1'), onHub);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [workspace] } } as never}>
                    <TooltipProvider>
                        <Chat />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const card = () => screen.getByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' });
const button = (name: string | RegExp) => within(card()).getByRole<HTMLButtonElement>('button', { name });
const box = (name: string) => within(card()).getByRole<HTMLInputElement>('textbox', { name });
const said = () => card().textContent.replace(/\s/g, ' ');
const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description ?? null]);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    useApprovalDrafts.setState({ drafts: {} });
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(onHub));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la cotización que armó la IA', () => {
    it('se ve lo que lleva y cuánto suma, y «Mandarla» la manda de un toque', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail([]));
        const user = userEvent.setup();
        open(question(quote()));
        expect(within(card()).getByText('La IA armó una cotización')).toBeTruthy();
        expect(within(card()).getByText('Ana pide 2 cosas: $454.500')).toBeTruthy();
        expect(within(within(card()).getByRole('list', { name: 'Lo que lleva' })).getAllByRole('listitem').map((l) => l.textContent.replace(/\s/g, ' '))).toEqual(['Vinilo blanco2 × $189.900$379.800', 'Rodillo antigota3 × $24.900$74.700']);
        expect(said()).toContain('Total$454.500');
        expect(said()).toMatch(/Vale hasta el 8 (de )?ene\.? (de )?2027/);
        // Los campos que no son para leer no salen, ni el nombre interno de la acción.
        expect(said()).not.toContain('de todo');
        expect(said()).not.toContain('tus cotizaciones');
        expect(within(card()).getAllByRole('button').map((b) => b.textContent)).toEqual(['Mandarla', 'Cambiar algo', 'No', 'Tomar el chat']);
        await user.click(button('Mandarla'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, {}));
        await waitFor(() => expect(toasts()).toEqual([['Quedó aprobada', 'La IA le manda el enlace a Ana.']]));
    });

    it('dice por qué hay que verla, lo especial que pidió, los impuestos, el anticipo y la que cambia', () => {
        open(question(quote({ note: 'Quiere el 50 % de descuento', review: ['Pasa de $400.000, lo que tu agente puede cotizar solo.'], tax: '72567.00', deposit: '227250.00', was: { number: 3, total: '189900.00' } })));
        for (const text of ['Cambia la cotización 3 que ya tiene, por $189.900. El enlace es el mismo.', 'Pidió algo especial: «Quiere el 50 % de descuento»', 'Pasa de $400.000, lo que tu agente puede cotizar solo.', 'Lleva $72.567 de impuestos', 'Para empezar paga $227.250']) {
            expect(said()).toContain(text);
        }
    });

    it('sin un precio no se puede mandar: lo primero es ponerlo, y el total cambia mientras se escribe', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail([]));
        const user = userEvent.setup();
        open(question(quote({ lines: [...LINES, ADVICE], missing: 1 })));
        expect(said()).toContain('TotalFalta un precio');
        expect(within(card()).getAllByRole('button').map((b) => b.textContent)).toEqual(['Ponerle precio', 'No', 'Tomar el chat']);
        await user.click(button('Ponerle precio'));
        // El cursor va al que falta, no al primero.
        const price = box('Precio de cada uno: Asesoría de color');
        expect(document.activeElement).toBe(price);
        await user.type(price, '120.000');
        expect(said()).toContain('Total$574.500');
        const many = box('Cantidad: Vinilo blanco');
        await user.clear(many);
        await user.type(many, '1');
        expect(said()).toContain('Total$384.600');
        await user.click(button('Mandarla así'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, { changes: { 'quantity:0': '1', 'price:2': '120000' } }));
    });

    it('algo que no va se quita y se puede volver a poner; hasta cuándo vale también se cambia', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail([]));
        const user = userEvent.setup();
        open(question(quote()));
        await user.click(button('Cambiar algo'));
        await user.click(button('Quitar Rodillo antigota'));
        expect(within(card()).queryByRole('textbox', { name: 'Cantidad: Rodillo antigota' })).toBeNull();
        expect(said()).toContain('Total$379.800');
        await user.click(button('Volver a poner Rodillo antigota'));
        expect(box('Cantidad: Rodillo antigota').value).toBe('3');
        expect(said()).toContain('Total$454.500');
        await user.click(button('Quitar Rodillo antigota'));
        const until = within(card()).getByLabelText<HTMLInputElement>('Vale hasta');
        await user.clear(until);
        await user.type(until, '2027-01-15');
        await user.click(button('Mandarla así'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, { changes: { valid_until: '2027-01-15', 'quantity:1': '0' } }));
    });

    it('un precio que no sirve lo dice en su renglón, y para algo más se abre completa', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'http', 'Escribe el precio. Si no lo tienes, pon la cantidad en 0 y esto no va.', {}, { error: 'invalid', field: 'price:2' }));
        const user = userEvent.setup();
        open(question(quote({ lines: [...LINES, ADVICE], missing: 1 })));
        await user.click(button('Ponerle precio'));
        expect(within(card()).getByRole('link', { name: 'Ábrela completa' }).getAttribute('href')).toBe('/w/ws_1/leads?tab=cotizaciones&cotizacion=sqt_1');
        await user.click(button('Mandarla así'));
        const error = await within(card()).findByRole('alert');
        expect(error.textContent).toBe('Escribe el precio. Si no lo tienes, pon la cantidad en 0 y esto no va.');
        expect(box('Precio de cada uno: Asesoría de color').getAttribute('aria-describedby')).toContain(error.id);
        expect(toasts()).toEqual([]);
    });

    it('si la IA no puede mandarle el enlace, queda a la mano para mandarlo por el chat', () => {
        open(question(quote(), { decision: 'allowed' }, { state: 'ready', reason: 'ai', answered_by: 'Dueño', answer: 'Aquí está tu cotización: $454.500. https://p.test/c/abc' }));
        expect(said()).toContain('Falta mandarle a Ana su cotización');
        expect(said()).toContain('https://p.test/c/abc');
        expect(button('Pasarla al mensaje')).toBeTruthy();
    });
});
