import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventLine } from '../inbox/lib';
import type { ChatEvent } from '../inbox/types';
import type { ChannelAccount } from './api';
import { bodyFrom, type CommentRepliesData, formFrom, matchKeyword, needsRule, normalizeText, parseKeywords, ruleProblems } from './commentReplies';
import CommentRepliesDialog from './dialogs/CommentRepliesDialog';

/* Comentarios de Instagram y Facebook al chat (0.32.0, revisión de módulos C12). */

const limits = { rules: 5, keywords: 5, keyword: 30, message: 900, reply_days: 7, per_person_hours: 24 };

const data: CommentRepliesData = {
    network: 'facebook',
    enabled: true,
    rules: [{ keywords: ['PRECIO', 'cuánto vale'], message: 'Hola, te escribo por tu comentario.' }],
    last_error: null,
    stats: { days: 30, sent: 12, replied: 5 },
    limits,
};

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const account = { id: 'cha_9', channel: 'messenger', provider: 'meta_messenger', display_name: 'Pinturas La 14', status: 'active' } as unknown as ChannelAccount;

const t = i18n.getFixedT('es-CO');

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('La regla de las palabras', () => {
    it('compara sin mayúsculas, tildes ni signos y por palabras completas (como el hub)', () => {
        const rules = [
            { keywords: ['PRECIO', 'cuánto vale'], message: 'A' },
            { keywords: ['envío'], message: 'B' },
        ];
        expect(normalizeText('¡Cuánto VALE, señora!')).toBe('cuanto vale senora');
        expect(matchKeyword('¡Precio!! 🙏', rules)).toEqual({ rule: 0, keyword: 'PRECIO' });
        expect(matchKeyword('y cuanto VALE el galón?', rules)).toEqual({ rule: 0, keyword: 'cuánto vale' });
        expect(matchKeyword('hacen ENVIO a Pasto?', rules)).toEqual({ rule: 1, keyword: 'envío' });
        expect(matchKeyword('qué preciosa pintura', rules)).toBeNull();
        expect(matchKeyword('   ', rules)).toBeNull();
    });

    it('las palabras van separadas por comas, sin vacías ni repetidas', () => {
        expect(parseKeywords(' Precio, precio ,, ¿?, cuánto  vale\ninfo')).toEqual(['Precio', 'cuánto vale', 'info']);
    });

    it('lo que se manda y lo que falta antes de guardar', () => {
        const form = formFrom(data);
        expect(form.rules).toEqual([{ keywords: 'PRECIO, cuánto vale', message: 'Hola, te escribo por tu comentario.' }]);
        expect(formFrom({ ...data, rules: [] }).rules).toEqual([{ keywords: '', message: '' }]);
        expect(bodyFrom({ enabled: true, rules: [...form.rules, { keywords: '', message: '' }] })).toEqual({ enabled: true, rules: data.rules });
        expect(ruleProblems(form, limits)).toEqual({});
        expect(ruleProblems({ enabled: true, rules: [{ keywords: '¿?', message: 'Hola' }, { keywords: 'precio', message: ' ' }, { keywords: '', message: '' }] }, limits)).toEqual({
            0: 'noKeywords',
            1: 'noMessage',
        });
        expect(ruleProblems({ enabled: true, rules: [{ keywords: 'a, b, c, d, e, f', message: 'x' }] }, limits)).toEqual({ 0: 'tooManyKeywords' });
        expect(ruleProblems({ enabled: true, rules: [{ keywords: 'precio', message: 'x'.repeat(901) }] }, limits)).toEqual({ 0: 'messageTooLong' });
        expect(needsRule({ enabled: true, rules: [{ keywords: '', message: '' }] })).toBe(true);
        expect(needsRule({ enabled: false, rules: [{ keywords: '', message: '' }] })).toBe(false);
    });

    it('la bandeja cuenta en la historia qué comentó y dónde', () => {
        const event = { id: 1, kind: 'comment_reply', at: '2026-12-10T10:00:00-05:00', actor: { kind: 'contact', name: null }, data: { keyword: 'PRECIO', network: 'instagram' } } as ChatEvent;
        const line = eventLine(event);
        expect(line).toEqual({ key: 'inbox.timeline.commentReply', values: { keyword: 'PRECIO', network: 'Instagram' } });
        expect(t(line?.key ?? '', line?.values ?? {})).toBe('Comentó «PRECIO» en una publicación de Instagram y le escribimos por privado');
        expect(eventLine({ ...event, data: {} })).toBeNull();
    });
});

describe('El diálogo', () => {
    const renderDialog = () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        return render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <CommentRepliesDialog account={account} onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
    };

    it('lee las reglas, las prueba con un comentario y guarda otra regla', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data });
        renderDialog();

        const keywords = await screen.findByLabelText<HTMLInputElement>('Si el comentario dice');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_9/comment-replies', expect.anything());
        expect(keywords.value).toBe('PRECIO, cuánto vale');
        expect(screen.getByText('En los últimos 30 días: 12 mensajes por comentarios y 5 personas respondieron.')).toBeTruthy();

        const sample = screen.getByLabelText('Pruébalo: escribe un comentario de ejemplo');
        fireEvent.change(sample, { target: { value: 'Precio?? 🙏' } });
        expect(screen.getByRole('status').textContent).toBe('Le llega el mensaje de la regla 1 (comentó «PRECIO»).');
        fireEvent.change(sample, { target: { value: 'qué preciosa' } });
        expect(screen.getByRole('status').textContent).toBe('No le escribimos: el comentario no trae ninguna de tus palabras.');

        fireEvent.click(screen.getByRole('button', { name: 'Agregar otra regla' }));
        const group = screen.getByRole('group', { name: 'Regla 2' });
        fireEvent.change(group.querySelector('input') as HTMLInputElement, { target: { value: 'envío, domicilio' } });
        fireEvent.change(group.querySelector('textarea') as HTMLTextAreaElement, { target: { value: 'Enviamos a todo el país. ¿A qué ciudad?' } });

        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_9/comment-replies', {
            enabled: true,
            rules: [
                { keywords: ['PRECIO', 'cuánto vale'], message: 'Hola, te escribo por tu comentario.' },
                { keywords: ['envío', 'domicilio'], message: 'Enviamos a todo el país. ¿A qué ciudad?' },
            ],
        });
    });

    it('no guarda prendido sin palabras y muestra la última falla de Meta', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: { ...data, rules: [], last_error: { code: '10900', message: 'This comment has already been replied to', at: '2026-12-10T10:00:00-05:00' } },
        });
        const put = vi.spyOn(api, 'put');
        renderDialog();

        expect(await screen.findByText('This comment has already been replied to')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByText('Para prenderlo, escribe al menos una regla con sus palabras y su mensaje.')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
    });
});
