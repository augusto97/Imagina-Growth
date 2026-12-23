import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { AskAnswer } from './api';
import { AnswerCard } from './AskPage';
import { SavedQuery } from './IntelligencePage';

/* Consultas fijadas con sus fechas y «Preguntar otra vez» cuando la IA no respondió (0.78.0). */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const answer: AskAnswer = {
    id: 'aq_1',
    question: '¿Cuánto vendí por los chats este mes?',
    answer: 'Vendiste $1.000.000.',
    status: 'answered',
    query: null,
    result: { visual: 'kpi', columns: [], rows: [], totals: {} },
    source: 'ai',
    saved_as: 'dashboard',
    created_at: null,
};

function show(node: ReactNode, abilities: string[] = ['useAi']) {
    const ws = { id: 'ws_a', name: 'Tienda', abilities, locale: 'es-CO', currency: 'COP' } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}><TooltipProvider>{node}</TooltipProvider></WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('«Pregúntale a tus datos»', () => {
    it('una consulta fijada muestra de qué fechas son sus cifras', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ id: 'aq_1', result: { ...answer.result, period: { from: '2027-01-01', to: '2027-01-09', label: 'Del 1 al 9 de enero de 2027' } } });
        show(<SavedQuery query={answer} />);
        expect(await screen.findByText('Del 1 al 9 de enero de 2027')).toBeTruthy();
    });

    it('si la IA no respondió se puede preguntar lo mismo otra vez; si el problema fue la pregunta, no', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...answer, id: 'aq_2' });
        const failed: AskAnswer = { ...answer, status: 'failed', answer: 'Tu pregunta está bien. La IA no respondió esta vez.', result: null, saved_as: null };
        show(<AnswerCard answer={{ ...failed, retryable: true }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Preguntar otra vez' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_a/ai/ask', { question: answer.question }));
        cleanup();
        show(<AnswerCard answer={{ ...failed, retryable: false }} />);
        expect(screen.queryByRole('button', { name: 'Preguntar otra vez' })).toBeNull();
    });

    it('una pregunta rápida que no respondió se repite sin IA (0.84.0)', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...answer, id: 'aq_3' });
        show(<AnswerCard answer={{ ...answer, status: 'failed', answer: 'Tus datos no respondieron esta vez.', result: null, pinned: false, retryable: true, quick: 'visits_by_channel' }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Preguntar otra vez' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_a/ai/ask/quick', { key: 'visits_by_channel' }));
    });

    it('fijarla y guardarla como grupo son dos cosas: hacer una no quita la otra (0.84.0)', () => {
        const all = ['useAi', 'manageMarketing'];
        const result = { ...answer.result, segment_available: true } as AskAnswer['result'];
        show(<AnswerCard answer={{ ...answer, result, pinned: true, segment_saved: false }} />, all);
        expect(screen.queryByRole('button', { name: 'Fijar' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Guardar como grupo de clientes' })).toBeTruthy();
        cleanup();
        show(<AnswerCard answer={{ ...answer, result, saved_as: 'segment', pinned: false, segment_saved: true }} />, all);
        expect(screen.getByRole('button', { name: 'Fijar' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Guardar como grupo de clientes' })).toBeNull();
    });
});
