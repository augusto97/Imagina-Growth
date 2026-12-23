import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { contentBlocks } from './content';
import { CopilotPage } from './CopilotPage';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO', country: 'CO', abilities: [] }, me: { user: { is_platform_admin: false } } }), useCan: () => true }));
vi.mock('./CopilotDialog', () => ({ CopilotDialog: () => null, CreateWithAiButton: () => null, copilotError: () => '', useExamples: () => [] }));

afterEach(() => vi.restoreAllMocks());

const draft = (id: string, prompt: string) => ({ id, kind: 'content', status: 'draft', prompt, name: 'variants', summary: null, applied: [], created_at: '2026-12-01T10:00:00Z' });

describe('historial de «Crear con IA» (0.81.0)', () => {
    it('saca los textos de cada tipo sin las claves técnicas', () => {
        expect(contentBlocks({ variants: [{ subject: 'Llegó lo nuevo', preheader: 'Míralo' }, 'Otra'] })).toEqual(['Llegó lo nuevo\nMíralo', 'Otra']);
        expect(contentBlocks({ body: 'Hola {{1}}', text: 'Hola {{ contacto.nombre }}', category: 'marketing', variables: [{ index: 1, meaning: 'Nombre' }] })).toEqual(['Hola {{ contacto.nombre }}']);
        expect(contentBlocks({ body: 'Hola {{1}}', text: null })).toEqual(['Hola {{1}}']);
        expect(contentBlocks({ subject: 'Asunto', sections: [{ type: 'hero', title: 'Título', button: { label: 'Ver', link: 'store' } }] })).toEqual(['Asunto', 'Título\nVer']);
        expect(contentBlocks(undefined)).toEqual([]);
    });

    it('abre un texto para copiarlo y trae los más viejos', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.endsWith('/copilot/status')) return Promise.resolve({ available: true, tone: null });
            if (path.includes('before=aid_1')) return Promise.resolve({ data: [draft('aid_0', 'El más viejo')], meta: { next: null } });
            if (path.endsWith('/drafts')) return Promise.resolve({ data: [draft('aid_1', 'Asuntos para la feria')], meta: { next: 'aid_1' } });
            if (path.endsWith('/drafts/aid_1')) return Promise.resolve({ ...draft('aid_1', 'Asuntos para la feria'), model: null, proposal: { type: 'variants', output: { variants: ['Nos vemos en la feria'] } } });
            return Promise.reject(new Error(path));
        });
        const user = userEvent.setup();
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <MemoryRouter>
                    <CopilotPage />
                </MemoryRouter>
            </QueryClientProvider>,
        );
        await user.click(await screen.findByRole('button', { name: 'Ver el texto' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText('Nos vemos en la feria')).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Copiar' })).toBeInTheDocument();
        await user.keyboard('{Escape}');
        await user.click(screen.getByRole('button', { name: 'Ver más' }));
        expect(await screen.findByText('«El más viejo»')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Ver más' })).not.toBeInTheDocument();
    });
});
