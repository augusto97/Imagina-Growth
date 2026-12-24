import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { CommentAiPageData, PageBody, TryResult } from './aiPage';
import { CommentAiPage } from './CommentAiPage';
import { aiPageData, pageAccount } from './fixtures';

/* «La IA en los comentarios» (0.86.0): la página donde se elige qué hace en cada cuenta, cómo habla en redes y se prueba. */

const workspace = {
    id: 'ws_1',
    name: 'Café La Montaña',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'owner',
    abilities: ['useInbox', 'useAi', 'manageWorkspace'],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Camilo', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const facebook = pageAccount({ id: 'cha_1', name: 'Café La Montaña', settings: { enabled: true, public: 'auto', private: 'review', hide_spam: true } });
const instagram = pageAccount({ id: 'cha_2', name: '@cafelamontana', network: 'instagram', settings: { enabled: false, public: 'off' } });
const linkedin = pageAccount({ id: 'cha_3', name: 'Café La Montaña SAS', network: 'linkedin', settings: { enabled: true, public: 'review' } });

function show(data: CommentAiPageData, { path = '/w/ws_1/comentarios/ia', abilities = workspace.abilities }: { path?: string; abilities?: string[] } = {}) {
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) =>
        Promise.resolve(url.endsWith('/inbox/comments/ai') ? { data } : { data: [{ id: 'smc_1', network: 'instagram', account: { id: 'cha_2', name: '@cafelamontana' }, body: '¿Abren los domingos?', post: { url: null, text: 'Nuevo horario', image: null } }], meta: {} }),
    );
    const ws = { ...workspace, abilities } as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                    <CommentAiPage />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return get;
}

/** El hub devuelve lo que se guardó. */
const saves = (data: CommentAiPageData) =>
    vi.spyOn(api, 'put').mockImplementation((_url: string, raw: unknown) => {
        const body = raw as PageBody;
        return Promise.resolve({ data: { ...data, version: 'v2', style: body.style, accounts: data.accounts.map((a, i) => ({ ...a, settings: { ...a.settings, ...body.accounts[i] } })) } });
    });

const sent = (put: ReturnType<typeof saves>, call = 0) => put.mock.calls[call]?.[1] as PageBody;
const save = () => screen.getByRole('button', { name: 'Guardar cambios' });
const row = async (name: string) => (await screen.findAllByTestId('ai-account')).find((r) => within(r).queryByText(name)) as HTMLElement;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('la IA en los comentarios: la página', () => {
    it('guarda las cuentas y la forma de hablar en una sola petición', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [facebook, instagram] });
        show(data);
        const put = saves(data);

        const off = await row('@cafelamontana');
        expect(within(off).getByText('Apagada: responde tu equipo.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument();

        // Al encenderla ya hace algo que no sale solo, y se abre para verlo.
        await user.click(within(off).getByRole('switch', { name: 'Atender los comentarios de @cafelamontana' }));
        expect(within(within(off).getByRole('radiogroup', { name: 'Responder en público' })).getByRole('radio', { name: 'Para aprobar' })).toBeChecked();

        await user.click(screen.getByRole('radio', { name: /^Profesional/ }));
        await user.click(within(screen.getByRole('radiogroup', { name: 'Trato' })).getByRole('radio', { name: 'De usted' }));
        await user.selectOptions(screen.getByLabelText(/^Pregunta el precio/), 'answer');
        await user.type(screen.getByLabelText(/^Firma/), '— Equipo');
        await user.click(save());

        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/comments/ai');
        const body = sent(put);
        expect(body.version).toBe('v1');
        expect(body.style).toMatchObject({ tone: 'professional', address: 'usted', signature: '— Equipo', actions: { price: 'answer', buy: 'invite' } });
        expect(body.accounts).toHaveLength(2);
        expect(body.accounts[1]).toMatchObject({ id: 'cha_2', enabled: true, public: 'review', private: 'off' });
        await waitFor(() => expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument());
    });

    it('la frase de muestra cambia con lo elegido', async () => {
        const user = userEvent.setup();
        show(aiPageData());
        const sample = await screen.findByTestId('ai-sample');
        const before = sample.textContent;
        await user.click(screen.getByRole('radio', { name: /^Directo/ }));
        await user.click(within(screen.getByRole('radiogroup', { name: 'Largo' })).getByRole('radio', { name: 'Una frase' }));
        expect(sample.textContent).not.toBe(before);
        expect(sample.textContent).toContain('Sí, los sábados también.');
    });

    it('desde «Configurar» de una cuenta, esa cuenta llega abierta', async () => {
        show(aiPageData({ accounts: [facebook, linkedin] }), { path: '/w/ws_1/comentarios/ia?cuenta=cha_3' });
        expect((await row('Café La Montaña SAS')).querySelector('details')?.open).toBe(true);
        expect((await row('Café La Montaña')).querySelector('details')?.open).toBe(false);
    });

    it('LinkedIn solo responde en público y lo dice', async () => {
        show(aiPageData({ accounts: [linkedin] }));
        const li = await row('Café La Montaña SAS');
        expect(within(li).getByText(/^LinkedIn no deja escribirle por privado/)).toBeInTheDocument();
        expect(within(li).queryByText('Escribir por privado')).not.toBeInTheDocument();
        expect(within(li).queryByText('Ocultar el spam y los insultos')).not.toBeInTheDocument();
        expect(screen.getByRole('switch', { name: 'En LinkedIn, más profesional' })).toBeChecked();
    });

    it('sin LinkedIn conectado no pregunta cómo hablar en LinkedIn', async () => {
        show(aiPageData({ accounts: [facebook] }));
        await row('Café La Montaña');
        expect(screen.queryByRole('switch', { name: 'En LinkedIn, más profesional' })).not.toBeInTheDocument();
    });

    it('si una cuenta quedó sin nada que hacer, no guarda y dice qué falta', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [pageAccount({ settings: { enabled: true, public: 'auto' } })] });
        show(data);
        const put = saves(data);
        const account = await row('Pinturas La 14');
        await user.click(within(within(account).getByRole('radiogroup', { name: 'Responder en público' })).getByRole('radio', { name: 'No' }));
        await user.click(save());
        expect(within(account).getByText('Elige qué hace la IA: responder en público, escribir por privado u ocultar el spam.')).toBeInTheDocument();
        expect(screen.getByText('Falta corregir algo.')).toBeInTheDocument();
        expect(put).not.toHaveBeenCalled();
    });

    it('elige los casos y las palabras de por privado', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [facebook] });
        show(data);
        const put = saves(data);
        const account = await row('Café La Montaña');
        await user.click(within(account).getByRole('radio', { name: /Solo en los casos que elijas/ }));
        await user.click(within(account).getByRole('checkbox', { name: 'Pregunta el precio' }));
        await user.type(within(account).getByLabelText('O si escribe alguna de estas palabras'), 'catálogo, info');
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalled());
        expect(sent(put).accounts[0]).toMatchObject({ private_scope: 'some', private_intents: ['price'], private_keywords: ['catálogo', 'info'] });
    });

    it('suma y quita temas y palabras, también lo que quedó escrito sin tocar «Agregar»', async () => {
        const user = userEvent.setup();
        const data = aiPageData();
        show(data);
        const put = saves(data);
        await user.click(await screen.findByRole('button', { name: 'Política o religión' }));
        expect(screen.queryByRole('button', { name: 'Política o religión' })).not.toBeInTheDocument();
        await user.type(screen.getByLabelText('Temas que no toca'), 'Los sueldos{Enter}');
        await user.click(screen.getByRole('button', { name: 'Quitar «Política o religión»' }));
        await user.type(screen.getByLabelText('Palabras que nunca usa'), 'barato');
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalled());
        expect(sent(put).style).toMatchObject({ topics: ['Los sueldos'], banned: ['barato'], topic_action: 'team' });
    });

    it('un ejemplo a medias no se guarda y dice qué le falta', async () => {
        const user = userEvent.setup();
        const data = aiPageData();
        show(data);
        const put = saves(data);
        await user.click(await screen.findByRole('button', { name: '¿Dónde quedan?' }));
        await user.click(save());
        expect(screen.getByText('Escribe lo que responden.')).toBeInTheDocument();
        expect(put).not.toHaveBeenCalled();
        await user.type(screen.getByLabelText('Respondemos…'), '¡Hola! En el centro.');
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalled());
        expect(sent(put).style.examples).toMatchObject([{ comment: '¿Dónde quedan?', reply: '¡Hola! En el centro.' }]);
        // Ya guardado se lee como una conversación, sin campos.
        await waitFor(() => expect(screen.queryByLabelText('Respondemos…')).not.toBeInTheDocument());
        expect(screen.getByText('¡Hola! En el centro.')).toBeInTheDocument();
    });

    it('lo que se abre para escribir se ve entero y la barra de guardar no tapa lo que se escribe', async () => {
        const user = userEvent.setup();
        const shown: Element[] = [];
        // jsdom no desplaza ni mide: el campo termina en 700 y la barra empieza en 600.
        Element.prototype.scrollIntoView = function (this: Element) {
            shown.push(this);
        };
        vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
            return { top: 600, bottom: this instanceof HTMLTextAreaElement ? 700 : 660 } as DOMRect;
        });
        try {
            show(aiPageData({ accounts: [facebook] }), { path: '/w/ws_1/comentarios/ia?cuenta=cha_1' });
            const special = await screen.findByRole('textbox', { name: /^Algo especial/ });
            shown.length = 0;
            await user.type(special, 'Hola');
            // Sale con la primera letra: se sube una vez, no con cada una.
            expect(shown).toEqual([special]);

            await user.click(screen.getByRole('button', { name: '¡Me encantó!' }));
            const reply = screen.getByRole('textbox', { name: 'Respondemos…' });
            expect(reply).toHaveFocus();
            const form = shown.at(-1) as HTMLElement;
            expect(form).toContainElement(reply);
            expect(within(form).getByRole('button', { name: 'Listo' })).toBeInTheDocument();
        } finally {
            delete (Element.prototype as Partial<Element>).scrollIntoView;
        }
    });

    it('avisa de una cifra que la IA no sabe y lleva a completar lo que sabe', async () => {
        const example = { id: 'aaaa1111', comment: '¿Precio?', reply: 'Vale $99.000' };
        show(aiPageData({ style: { examples: [example] }, examples_unknown: { aaaa1111: ['$99.000'] } }));
        expect(await screen.findByText(/La IA no sabe de dónde sale \$99\.000/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Agregarlo a lo que sabe' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=conocimiento');
    });

    it('lo que sabe del negocio, y apagarlo', async () => {
        const user = userEvent.setup();
        const data = aiPageData();
        show(data);
        const put = saves(data);
        expect(await screen.findByText('Ficha al 80 % · 12 preguntas frecuentes · 3 documentos · 140 productos')).toBeInTheDocument();
        await user.click(screen.getByRole('switch', { name: 'Usar lo que ya sabe el agente' }));
        expect(screen.getByText('Solo usa el texto de la publicación y lo que escribas en cada cuenta.')).toBeInTheDocument();
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalled());
        expect(sent(put).style.use_knowledge).toBe(false);
    });

    it('quien no administra ve cómo quedó, sin poder cambiarlo', async () => {
        show(aiPageData({ accounts: [facebook], can_edit: false }), { abilities: ['useInbox'] });
        await row('Café La Montaña');
        expect(screen.getByText('Así responde la IA en tus redes. Lo cambia el dueño o un administrador.')).toBeInTheDocument();
        expect(screen.getByRole('switch', { name: 'Atender los comentarios de Café La Montaña' })).toBeDisabled();
        expect(screen.getByLabelText(/^Pregunta el precio/)).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Agregar ejemplo' })).not.toBeInTheDocument();
        // Tampoco puede gastar IA probando.
        expect(screen.queryByRole('button', { name: 'Probar' })).not.toBeInTheDocument();
    });

    it('sin cuentas explica qué gana y deja preparar la forma de hablar', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [] });
        show(data);
        const put = saves(data);
        expect(await screen.findByText('Conecta tus redes')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a Conexiones' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=meta');
        await user.click(screen.getByRole('radio', { name: /^Alegre/ }));
        await user.click(save());
        await waitFor(() => expect(sent(put)).toMatchObject({ accounts: [], style: { tone: 'cheerful' } }));
    });

    it('con la IA sin servicio dice por qué y dónde se arregla', async () => {
        show(aiPageData({ accounts: [facebook], ai_unavailable: 'own_key' }));
        expect(await screen.findByText(/conecta tu clave en Ajustes → IA/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar mi clave de IA' })).toHaveAttribute('href', '/w/ws_1/ia');
    });

    it('si Facebook no deja recibir los comentarios, lo dice y lo guardado queda', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [{ ...facebook, comments_since: null, settings: { ...facebook.settings, enabled: false } }] });
        show(data);
        const put = vi.spyOn(api, 'put').mockImplementation((_url: string, raw: unknown) =>
            Promise.resolve({ data: { ...data, version: 'v2', accounts: data.accounts.map((a) => ({ ...a, settings: { ...a.settings, ...(raw as PageBody).accounts[0] } })), subscription_errors: { cha_1: 'La página pide otro permiso.' } } }),
        );
        const { useToasts } = await import('@/stores/toast');
        await user.click(within(await row('Café La Montaña')).getByRole('switch', { name: /^Atender/ }));
        expect(screen.getByText('Al guardar, también activamos sus comentarios.')).toBeInTheDocument();
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalled());
        await waitFor(() => expect(useToasts.getState().toasts.some((x) => x.title.includes('Café La Montaña') && x.description === 'La página pide otro permiso.')).toBe(true));
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument();
    });
});

describe('la IA en los comentarios: dos personas a la vez', () => {
    const conflict = (now: CommentAiPageData) => new ApiError(409, 'comments_ai_conflict', 'Alguien cambió esto', {}, { error: 'comments_ai_conflict', data: now });

    it('si cambiaron lo mismo, pregunta con cuál se queda', async () => {
        const user = userEvent.setup();
        const data = aiPageData();
        show(data);
        const theirs = { ...data, version: 'v9', style: { ...data.style, tone: 'professional' as const } };
        const put = saves(data).mockRejectedValueOnce(conflict(theirs));
        await user.click(await screen.findByRole('radio', { name: /^Directo/ }));
        await user.click(save());
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).getByText(/Cómo habla en redes/)).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Dejar lo mío' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(2));
        expect(sent(put, 1)).toMatchObject({ version: 'v9', style: { tone: 'direct' } });
    });

    it('si se queda con lo de la otra persona, no se guarda nada', async () => {
        const user = userEvent.setup();
        const data = aiPageData();
        show(data);
        const put = saves(data).mockRejectedValueOnce(conflict({ ...data, version: 'v9', style: { ...data.style, tone: 'professional' } }));
        await user.click(await screen.findByRole('radio', { name: /^Directo/ }));
        await user.click(save());
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Dejar lo de la otra persona' }));
        expect(screen.getByRole('radio', { name: /^Profesional/ })).toBeChecked();
        expect(put).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument();
    });

    it('si cambiaron cosas distintas, guarda las dos sin preguntar', async () => {
        const user = userEvent.setup();
        const data = aiPageData();
        show(data);
        const put = saves(data).mockRejectedValueOnce(conflict({ ...data, version: 'v9', style: { ...data.style, signature: '— Equipo' } }));
        await user.click(await screen.findByRole('radio', { name: /^Directo/ }));
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalledTimes(2));
        expect(sent(put, 1)).toMatchObject({ version: 'v9', style: { tone: 'direct', signature: '— Equipo' } });
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });
});

describe('la IA en los comentarios: «Pruébala»', () => {
    const answer = (over: Partial<TryResult> = {}): TryResult => ({
        intent: 'price',
        topic: null,
        public: '¡Hola! Te escribimos por privado.\n— Equipo',
        private: 'Hola, la bolsa vale $32.000.',
        outcome: 'review',
        reason: null,
        sends: { public: false, private: false },
        sources: [{ kind: 'product', name: 'Café de origen' }],
        assumed: false,
        ...over,
    });
    const tries = (result: TryResult) => vi.spyOn(api, 'post').mockResolvedValue({ data: result });

    it('prueba con lo que hay en la pantalla sin guardarlo y muestra qué pasaría', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [facebook, instagram], style: { signature: '— Equipo' } });
        show(data);
        const put = saves(data);
        const post = tries(answer());
        await user.click(await screen.findByRole('radio', { name: /^Directo/ }));
        await user.click(screen.getByRole('button', { name: 'Probar' }));
        const sheet = await screen.findByRole('dialog', { name: 'Pruébala' });
        await user.type(within(sheet).getByLabelText('Comentario'), '¿Precio?');
        await user.click(within(sheet).getByRole('button', { name: 'Ver qué responde' }));

        expect(await within(sheet).findByText('Queda para que la apruebes')).toBeInTheDocument();
        expect(within(sheet).getByText(/Entendió: pregunta el precio/i)).toBeInTheDocument();
        expect(within(sheet).getByText(/Te escribimos por privado\./)).toBeInTheDocument();
        expect(within(sheet).getByText('Hola, la bolsa vale $32.000.')).toBeInTheDocument();
        expect(within(sheet).getByText('El dato salió de tu producto «Café de origen».')).toBeInTheDocument();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/ai/try', expect.objectContaining({ network: 'facebook', comment: '¿Precio?', post: null, style: expect.objectContaining({ tone: 'direct' }) as unknown }));
        expect(put).not.toHaveBeenCalled();
    });

    it('corregir la respuesta la guarda como ejemplo, sin la firma', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [facebook], style: { signature: '— Equipo' } });
        show(data);
        const put = saves(data);
        tries(answer());
        await user.click(await screen.findByRole('button', { name: 'Probar' }));
        const sheet = await screen.findByRole('dialog', { name: 'Pruébala' });
        await user.click(within(sheet).getByRole('button', { name: '¿Precio?' }));
        await user.click(within(sheet).getByRole('button', { name: 'Ver qué responde' }));
        await user.click(await within(sheet).findByRole('button', { name: '¿La responderías distinto?' }));
        const mine = within(sheet).getByLabelText('Tu respuesta');
        expect(mine).toHaveValue('¡Hola! Te escribimos por privado.');
        await user.clear(mine);
        await user.type(mine, 'Hola, ya te contamos por mensaje.');
        await user.click(within(sheet).getByRole('button', { name: 'Guardar como ejemplo' }));
        await user.keyboard('{Escape}');
        await user.click(save());
        await waitFor(() => expect(sent(put).style.examples).toMatchObject([{ comment: '¿Precio?', reply: 'Hola, ya te contamos por mensaje.' }]));
    });

    it('usa un comentario de verdad con su publicación y su cuenta', async () => {
        const user = userEvent.setup();
        const data = aiPageData({ accounts: [facebook, instagram] });
        const get = show(data);
        const post = tries(answer({ assumed: true }));
        await user.click(await screen.findByRole('button', { name: 'Probar' }));
        const sheet = await screen.findByRole('dialog', { name: 'Pruébala' });
        await user.click(within(sheet).getByRole('button', { name: 'Usar uno real' }));
        await user.click(await screen.findByRole('menuitem', { name: /¿Abren los domingos\?/ }));
        expect(get.mock.calls.some(([url]) => url.includes('/inbox/comments?status=all'))).toBe(true);
        expect(within(sheet).getByLabelText('Comentario')).toHaveValue('¿Abren los domingos?');
        await user.click(within(sheet).getByRole('button', { name: 'Ver qué responde' }));
        expect(await within(sheet).findByText('La IA está apagada en esta cuenta: así sería si la enciendes.')).toBeInTheDocument();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/ai/try', expect.objectContaining({ network: 'instagram', comment: '¿Abren los domingos?', post: 'Nuevo horario' }));
    });

    it('en una pantalla ancha va al lado, y avisa si se cambió algo después de probar', async () => {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('min-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        const user = userEvent.setup();
        show(aiPageData({ accounts: [facebook] }));
        tries(answer({ outcome: 'team', reason: 'complaint', intent: 'complaint', private: null, sources: [] }));
        await user.type(await screen.findByLabelText('Comentario'), 'Nadie me responde');
        await user.click(screen.getByRole('button', { name: 'Ver qué responde' }));
        expect(await screen.findByText('Pasa a tu equipo: es una queja')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Probar' })).not.toBeInTheDocument();
        await user.click(screen.getByRole('radio', { name: /^Directo/ }));
        expect(screen.getByText('Cambiaste algo después de esta prueba.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Volver a probar' })).toBeInTheDocument();
    });

    it('si la IA no está, dice por qué en palabras', async () => {
        const user = userEvent.setup();
        show(aiPageData({ accounts: [facebook] }));
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(503, 'server', 'La IA no está activa en este negocio.', {}, { reason: 'plan' }));
        await user.click(await screen.findByRole('button', { name: 'Probar' }));
        const sheet = await screen.findByRole('dialog', { name: 'Pruébala' });
        await user.type(within(sheet).getByLabelText('Comentario'), 'Hola');
        await user.click(within(sheet).getByRole('button', { name: 'Ver qué responde' }));
        expect(await within(sheet).findByText('La IA no está activa en este negocio.')).toBeInTheDocument();
    });
});
