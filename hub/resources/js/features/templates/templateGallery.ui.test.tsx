import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import type { GalleryEntry } from '@/features/gallery/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { TemplateGallery } from './TemplateGallery';

/* La galería (modulos.md M08): las quince de fechas especiales tienen su grupo y van al final de «Todas» (0.85.0). */

const entry = (key: string, name: string, over: Partial<GalleryEntry> = {}): GalleryEntry => ({
    key, name, flow: null, channel: key.startsWith('wa_') ? 'whatsapp' : 'email', category: 'marketing', description: '', goal: 'promotion', verticals: ['all'], subject: name, preheader: null, text: 'Hola',
    whatsapp: null, has_industry_copy: false, installed: null, ...over,
});

const entries = [
    entry('wa_cart_1', 'Carrito abandonado', { flow: 2, goal: 'follow_up' }),
    entry('gal_promotion', 'Promoción por correo'),
    entry('wa_date_navidad', 'Navidad', { goal: 'seasonal' }),
    entry('wa_gal_promotion', 'Promoción'),
    entry('wa_date_halloween', 'Halloween', { goal: 'seasonal' }),
    entry('wa_gal_seasonal', 'Saludo de temporada', { goal: 'seasonal' }),
];

const names = () => screen.getAllByRole('heading', { level: 3 }).map((h) => h.textContent);

describe('Galería de plantillas', () => {
    beforeEach(() => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/gallery') ? { goals: [], verticals: [], vertical: 'store', industry: null, whatsapp_connected: true, data: entries } : { groups: [] }));
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('en «Todas», las de fechas especiales van al final; en su grupo salen solo ellas', async () => {
        const user = userEvent.setup();
        const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['manageMarketing'] } as unknown as Workspace;
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <TemplateGallery />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        await screen.findByRole('heading', { name: 'Navidad' });
        expect(names()).toEqual(['Promoción', 'Saludo de temporada', 'Promoción por correo', 'Carrito abandonado', 'Navidad', 'Halloween']);

        await user.click(screen.getByRole('button', { name: 'Fechas especiales' }));
        expect(names()).toEqual(['Saludo de temporada', 'Navidad', 'Halloween']);
    });
});
