import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { Sheet, SheetContent } from '@/components/ui/sheet';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { LinkedInSheet } from './LinkedInSheet';

const workspace = { id: 'ws_1', name: 'Pinturas', role: 'owner', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageWorkspace', 'viewDashboards'] } as unknown as Workspace;

afterEach(cleanup);

describe('conectar LinkedIn', () => {
    it('dice que el gasto de sus anuncios todavía no se trae (0.81.0)', () => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: {} } } as never}>
                        <Sheet open>
                            <SheetContent>
                                <LinkedInSheet info={undefined} destination={undefined} onPick={() => undefined} canSeeDestinations={false} />
                            </SheetContent>
                        </Sheet>
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(screen.getByText(/El gasto de tus anuncios de LinkedIn todavía no se trae/)).toBeTruthy();
    });
});
