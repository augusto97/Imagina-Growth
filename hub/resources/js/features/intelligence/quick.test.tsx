import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import texts from '@/locales/es-CO/intelligence.json';
import type { AskAnswer } from './api';
import { QuickQuestions } from './QuickQuestions';

/*
 * Respuestas al instante (0.61.0): las preguntas del negocio que se responden con las cifras, sin IA. Funcionan con la
 * IA apagada y la respuesta queda arriba del historial.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const answer: AskAnswer = {
    id: 'aq_1',
    question: '¿Cuánto vendí en los últimos 30 días, día por día?',
    answer: 'Vendiste $1.000.000.',
    status: 'answered',
    query: null,
    result: { visual: 'line', columns: [], rows: [], totals: {} },
    source: 'fallback',
    saved_as: null,
    created_at: null,
};

function show(abilities: Ability[]) {
    const ws = { id: 'ws_a', name: 'Tienda', abilities, locale: 'es-CO', currency: 'COP' } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                    <QuickQuestions />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return client;
}

describe('respuestas al instante', () => {
    it('lista las preguntas del negocio y responde una sin IA; la respuesta queda arriba del historial', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [{ key: 'sales_30d', question: answer.question }] });
        const post = vi.spyOn(api, 'post').mockResolvedValue(answer);
        const client = show(['useAi'] as Ability[]);
        const button = await screen.findByRole('button', { name: new RegExp(answer.question.replace(/[?¿]/g, '.')) });
        expect(get).toHaveBeenCalledWith('/api/w/ws_a/ai/ask/quick', expect.anything());
        expect(screen.getByText(texts.intelligence.quick.title)).toBeTruthy();
        fireEvent.click(button);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_a/ai/ask/quick', { key: 'sales_30d' }));
        await waitFor(() => expect(client.getQueryData<AskAnswer[]>(['ws', 'ws_a', 'ai', 'ask'])?.[0]?.id).toBe('aq_1'));
    });

    it('no aparece para quien no puede usar «Tus datos con IA»', () => {
        const get = vi.spyOn(api, 'get');
        show([] as Ability[]);
        expect(screen.queryByText(texts.intelligence.quick.title)).toBeNull();
        expect(get).not.toHaveBeenCalled();
    });
});
