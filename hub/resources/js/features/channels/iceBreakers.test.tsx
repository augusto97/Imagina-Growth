import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ChannelAccount } from './api';
import IceBreakersDialog from './dialogs/IceBreakersDialog';
import { breakersBody, breakersForm, breakersTooLong } from './iceBreakers';

/* Preguntas sugeridas de Messenger e Instagram (0.53.0): la lógica y el diálogo de la tarjeta de la cuenta. */

describe('preguntas sugeridas', () => {
    it('llena las casillas, limpia lo que se manda y marca las largas', () => {
        expect(breakersForm(['¿Hacen envíos?'], 4)).toEqual(['¿Hacen envíos?', '', '', '']);
        expect(breakersBody(['  ¿Hacen   envíos? ', '¿hacen envíos?', '', 'Catálogo'])).toEqual(['¿Hacen envíos?', 'Catálogo']);
        expect(breakersTooLong(['a'.repeat(81), 'ok'], 80)).toEqual([0]);
    });
});

const workspace = { id: 'ws_1', name: 'Pinturas', country: 'CO', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Camilo', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const account = { id: 'cha_1', channel: 'instagram', provider: 'meta_instagram', display_name: '@pinturas', status: 'active' } as unknown as ChannelAccount;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
        </QueryClientProvider>
    );
}

describe('el diálogo de preguntas sugeridas', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('muestra las guardadas, la vista previa y guarda sin vacías', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: { questions: ['¿Hacen envíos?'], max: 4, question_max: 80 } });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: { questions: ['¿Hacen envíos?', 'Quiero ver el catálogo'], max: 4, question_max: 80 } });
        const onClose = vi.fn();
        render(wrap(<IceBreakersDialog account={account} onClose={onClose} />));

        expect(await screen.findByDisplayValue('¿Hacen envíos?')).toBeTruthy();
        expect(screen.getByText('Preguntas sugeridas de @pinturas')).toBeTruthy();
        await user.type(screen.getByLabelText('Pregunta 2'), 'Quiero ver el catálogo');
        expect(screen.getByLabelText('Así se ven en el chat').textContent).toContain('Quiero ver el catálogo');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/ice-breakers', { questions: ['¿Hacen envíos?', 'Quiero ver el catálogo'] }));
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('no guarda una pregunta de más de 80 letras', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: { questions: [], max: 4, question_max: 80 } });
        const put = vi.spyOn(api, 'put');
        render(wrap(<IceBreakersDialog account={account} onClose={vi.fn()} />));

        const first = await screen.findByLabelText('Pregunta 1');
        await user.click(first);
        await user.paste('a'.repeat(81));
        expect(screen.getByText('Máximo 80 caracteres.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(put).not.toHaveBeenCalled();
    });
});
