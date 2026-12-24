import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventGroup } from '../labels';
import { Timeline } from './Timeline';

/* Los casos en la actividad de la persona (0.91.0): cuál, de qué es y qué cambió, sin lo que contó. */

const workspace = { id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['viewWorkspace'] } as unknown as Workspace;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la actividad', () => {
    it('cada paso de un caso con su número y lo que cambió, en «Casos»', async () => {
        const event = (id: string, name: string, kind: string, change?: string) => ({
            id, event: name, occurred_at: '2026-12-20T15:00:00Z', source: null, channel: null, device: null, path: null, summary: { case_number: 1042, case_kind: kind, ...(change ? { case_change: change } : {}) },
        });
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [event('1', 'case.opened', 'claim'), event('2', 'case.updated', 'return', 'extended'), event('3', 'case.resolved', 'warranty')],
            next_before: null,
        });
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                        <MemoryRouter>
                            <Timeline contactId="ct_1" />
                        </MemoryRouter>
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </QueryClientProvider>,
        );
        const line = async (title: string) => (await screen.findByText(title)).closest('li') as HTMLElement;
        expect(await line(i18n.t('contacts.events.case_opened'))).toHaveTextContent('Caso 1042 · Reclamo');
        expect(await line(i18n.t('contacts.events.case_updated'))).toHaveTextContent('Caso 1042 · Devolución · tiene más tiempo');
        expect(await line(i18n.t('contacts.events.case_resolved'))).toHaveTextContent('Caso 1042 · Garantía');
        expect(eventGroup('case.updated')).toBe('casos');
    });
});
