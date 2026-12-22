import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { QuestionSetsCard } from './QuestionSets';
import type { ChatQuestionSet } from './types';

/* «Preguntas para pedir datos» en Ajustes (0.79.0, acciones-chat-citas-pago.md §3.4): armarlas, ordenarlas y borrarlas. */

const workspace = { id: 'ws_1', name: 'Imagina La Web', locale: 'es-CO', timezone: 'America/Bogota', settings: {}, role: 'owner', abilities: ['useInbox', 'manageInbox'], capabilities: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [], require_two_factor: false } as never;

const existing: ChatQuestionSet = {
    id: 'qs_1',
    name: 'Datos para soporte',
    shortcut: 'datos-soporte',
    intro: null,
    outro: 'Gracias',
    active: false,
    questions: [
        { id: 'q1', text: '¿Cuál es tu sitio web?', type: 'text', options: [], optional: false, field: 'sitio' },
        { id: 'q2', text: '¿Desde cuándo pasa?', type: 'date', options: [], optional: true, field: null },
    ],
};
const field = (key: string, label: string, type: string, options: string[] | null = null, sensitive = false) => ({ id: `cf_${key}`, key, label, type, options, sensitive, ai_fill: false, ai_hint: null });

let sets: ChatQuestionSet[] = [];
let failSave: Error | null = null;
const calls: { method: string; path: string; body?: unknown }[] = [];

function mount(ws = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(['me'], me);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                    <QuestionSetsCard />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}
const rows = () => screen.getAllByTestId('question-row');
const toasts = () => useToasts.getState().toasts.map((x) => x.title);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    sets = [];
    failSave = null;
    calls.length = 0;
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.endsWith('/inbox/question-sets')
                ? { data: sets }
                : path.endsWith('/contacts/fields')
                  ? { data: [field('sitio', 'Sitio web', 'text'), field('salud', 'Estado de salud', 'text', null, true), field('talla', 'Talla', 'enum', ['XS', 'S', 'M', 'L', 'XL', '34', '35', '36', '37', '38', '39', '40'])], can_manage: true, max: 30, types: [] }
                  : {},
        ),
    );
    for (const method of ['post', 'patch', 'delete'] as const) {
        vi.spyOn(api, method).mockImplementation((path: string, body?: unknown) => {
            calls.push({ method, path, ...(body === undefined ? {} : { body }) });
            return failSave ? Promise.reject(failSave) : Promise.resolve({ id: 'qs_9' });
        });
    }
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las preguntas del equipo', () => {
    it('sin ninguna ofrece ejemplos para cualquier negocio, listos para guardar', async () => {
        const user = userEvent.setup();
        mount();
        await user.click(await screen.findByRole('button', { name: 'Usar «Datos para cotizar»' }));
        const dialog = await screen.findByRole('dialog', { name: 'Crear preguntas' });
        expect(rows()).toHaveLength(4);
        expect(within(dialog).getByText(/Usa hasta 5 mensajes por persona\. Con la API oficial, Meta cobra/)).toBeTruthy();
        expect(within(dialog).getByText('Por seguridad no pedimos cédulas, NIT, tarjetas ni contraseñas por el chat.')).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(toasts()).toEqual(['Preguntas guardadas.']));
        expect(calls[0]).toMatchObject({ method: 'post', path: '/api/w/ws_1/inbox/question-sets', body: { name: 'Datos para cotizar', shortcut: 'datos-cotizar', active: true } });
        const saved = (calls[0]?.body as { questions: { type: string; optional: boolean }[] }).questions;
        expect(saved.map((q) => [q.type, q.optional])).toEqual([['text', false], ['text', false], ['text', false], ['text', true]]);
    });

    it('el atajo sigue al nombre hasta que se escribe uno propio, y lo que falta se dice junto a cada campo', async () => {
        const user = userEvent.setup();
        mount();
        await user.click(await screen.findByRole('button', { name: 'Crear preguntas' }));
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        for (const text of ['Ponle un nombre.', 'Escribe el atajo con letras, números o guiones, sin espacios.', 'Escribe la pregunta.']) expect(screen.getByText(text)).toBeTruthy();
        expect(calls).toEqual([]);

        await user.type(screen.getByLabelText('Nombre'), 'Datos de envío');
        expect(screen.getByLabelText('Atajo')).toHaveProperty('value', 'datos-de-envio');
        expect(screen.getByText('En el chat, escribe /datos-de-envio')).toBeTruthy();
        await user.clear(screen.getByLabelText('Atajo'));
        await user.type(screen.getByLabelText('Atajo'), '/Envio');
        await user.type(screen.getByLabelText('Nombre'), ' nuevo');
        expect(screen.getByLabelText('Atajo')).toHaveProperty('value', 'envio');
    });

    it('cada tipo se guarda en un campo de su tipo; con uno de lista, las opciones son las de ese campo', async () => {
        const user = userEvent.setup();
        mount();
        await user.click(await screen.findByRole('button', { name: 'Crear preguntas' }));
        await user.type(screen.getByLabelText('Nombre'), 'Tallas');
        await user.type(screen.getByLabelText('Qué le preguntas'), '¿Qué talla usas?');
        const where = () => within(screen.getByLabelText('Dónde se guarda')).getAllByRole('option').map((o) => o.textContent);
        // El campo delicado (salud) nunca se ofrece.
        await waitFor(() => expect(where()).toEqual(['Solo en el resumen', 'Sitio web']));
        await user.selectOptions(screen.getByLabelText('Tipo de respuesta'), 'choice');
        expect(where()).toEqual(['Solo en el resumen', 'Talla']);
        await user.type(screen.getByLabelText('Opciones, separadas por comas'), 'Chica, Grande');
        await user.selectOptions(screen.getByLabelText('Dónde se guarda'), 'talla');
        // Llegan puestas las primeras diez del campo (el tope de una pregunta) y se pueden quitar o cambiar por otras de él.
        const options = screen.getByLabelText<HTMLInputElement>('Opciones, separadas por comas');
        expect(options.value).toBe('XS, S, M, L, XL, 34, 35, 36, 37, 38');
        expect(screen.getByText(/^Deja solo opciones de ese campo: XS, S, .*, 40\.$/)).toBeTruthy();
        await user.clear(options);
        await user.type(options, 'S, M, M');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(screen.getByText('Escribe entre 2 y 10 opciones cortas, sin repetirlas.')).toBeTruthy();
        expect(calls).toEqual([]);
        await user.clear(options);
        await user.type(options, 'S, M, 40');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(calls).toHaveLength(1));
        expect((calls[0]?.body as { questions: unknown[] }).questions[0]).toMatchObject({ text: '¿Qué talla usas?', type: 'choice', options: ['S', 'M', '40'], field: 'talla' });
    });

    it('se ordenan con las flechas, se quitan y se agregan hasta ocho, sin perder lo escrito', async () => {
        const user = userEvent.setup();
        sets = [existing];
        mount();
        const row = await screen.findByTestId('question-set');
        expect(row.textContent).toContain('/datos-soporte · 2 preguntas');
        expect(within(row).getByText('Apagado')).toBeTruthy();
        await user.click(within(row).getByRole('button', { name: 'Editar «Datos para soporte»' }));
        const texts = () => rows().map((r) => within(r).getByLabelText<HTMLTextAreaElement>('Qué le preguntas').value);
        await user.click(screen.getByRole('button', { name: 'Subir pregunta 2' }));
        expect(texts()).toEqual(['¿Desde cuándo pasa?', '¿Cuál es tu sitio web?']);
        for (let i = 0; i < 6; i++) await user.click(screen.getByRole('button', { name: 'Agregar pregunta' }));
        expect(screen.getByRole('button', { name: 'Agregar pregunta' })).toHaveProperty('disabled', true);
        for (let i = 8; i > 2; i--) await user.click(screen.getByRole('button', { name: `Quitar pregunta ${i}` }));
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(calls[0]).toMatchObject({ method: 'patch', path: '/api/w/ws_1/inbox/question-sets/qs_1' }));
        expect((calls[0]?.body as { questions: { id: string }[] }).questions.map((q) => q.id)).toEqual(['q2', 'q1']);
    });

    it('lo que rechaza el hub sale en la pregunta, sin cerrar', async () => {
        const user = userEvent.setup();
        sets = [existing];
        failSave = new ApiError(422, 'validation', 'Revisa los datos.', { 'questions.1.text': 'Por seguridad no pedimos cédulas por el chat. Cambia esa pregunta.' });
        mount();
        await user.click(await screen.findByRole('button', { name: 'Editar «Datos para soporte»' }));
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await within(rows()[1] as HTMLElement).findByText(/Cambia esa pregunta\./)).toBeTruthy();
        expect(screen.getByRole('dialog')).toBeTruthy();
        expect(toasts()).toEqual([]);
    });

    it('borra con confirmación; sin permiso solo se ven', async () => {
        const user = userEvent.setup();
        sets = [existing];
        mount();
        await user.click(await screen.findByRole('button', { name: 'Borrar «Datos para soporte»' }));
        const confirm = await screen.findByRole('alertdialog', { name: '¿Borrar «Datos para soporte»?' });
        expect(calls).toEqual([]);
        await user.click(within(confirm).getByRole('button', { name: 'Borrar' }));
        await waitFor(() => expect(calls).toEqual([{ method: 'delete', path: '/api/w/ws_1/inbox/question-sets/qs_1' }]));
        cleanup();

        mount({ ...workspace, abilities: ['useInbox'] });
        await screen.findByTestId('question-set');
        expect(screen.queryByRole('button')).toBeNull();
    });
});
