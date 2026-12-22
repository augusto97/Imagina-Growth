import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TemplateIssues } from '@/features/campaigns/TemplateIssues';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import type { WaNumber } from './api';
import { SendingNumber } from './SendingNumber';

/* 0.77.0: con varios números de WhatsApp se elige desde cuál sale; con uno, la pantalla no cambia. */

const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', country: 'CO', timezone: 'America/Bogota', abilities: ['manageMarketing'], role: 'marketing' } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [workspace] } as unknown as Me;

const ventas: WaNumber = { id: 'cha_1', name: 'Ventas', phone: '+57 300 0000000', is_default: true };
const soporte: WaNumber = { id: 'cha_2', name: 'Soporte', phone: '+57 301 0000000', is_default: false };

function show(props: Partial<React.ComponentProps<typeof SendingNumber>> = {}) {
    const onChange = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ me, workspace }}>
                    <SendingNumber id="n" numbers={[ventas, soporte]} value={null} onChange={onChange} {...props} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return onChange;
}

beforeAll(() => loadTexts(['templates', 'campaigns']));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('¿Desde qué número sale?', () => {
    it('no aparece con un solo número', () => {
        show({ numbers: [ventas] });
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('con varios ofrece automático y cada número, y devuelve el elegido', () => {
        const onChange = show();
        const select = screen.getByLabelText('¿Desde qué número sale?');
        expect((select as HTMLSelectElement).value).toBe('');
        expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual([
            'Automático: el del último chat con cada persona',
            'Ventas · +57 300 0000000',
            'Soporte · +57 301 0000000',
        ]);
        expect(screen.getByText(/le llega desde «Ventas»/)).toBeTruthy();
        fireEvent.change(select, { target: { value: 'cha_2' } });
        expect(onChange).toHaveBeenCalledWith('cha_2');
    });

    it('si la plantilla no está aprobada en el elegido, la manda a revisión con ese número', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [{ ...ventas, status: 'APPROVED' }, { ...soporte, status: null }] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'tpl_1', whatsapp_submission: { status: 'submitted', message: 'Enviada' } });
        show({ value: 'cha_2', templateId: 'tpl_1', canSubmit: true });

        expect(await screen.findByText(/no está aprobada en «Soporte»/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Enviar a revisión con este número' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(expect.stringContaining('/templates/tpl_1/whatsapp/submit'), { account: 'cha_2' }));
    });

    it('aprobada en el elegido: lo dice y no pide nada', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [{ ...soporte, status: 'APPROVED' }] });
        show({ value: 'cha_2', templateId: 'tpl_1', canSubmit: true });
        expect(await screen.findByText('Meta ya aprobó la plantilla para «Soporte».')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('si el número elegido ya no está, deja quitarlo aunque quede uno solo', () => {
        const onChange = show({ numbers: [ventas], value: 'cha_9' });
        expect(screen.getByText(/ya no está conectado: elige otro o déjalo en automático/)).toBeTruthy();
        fireEvent.change(screen.getByRole('combobox'), { target: { value: '' } });
        expect(onChange).toHaveBeenCalledWith(null);
    });
});

describe('La revisión de la campaña', () => {
    it('cuando el problema es el número, lleva a donde se elige', () => {
        const onChangeNumber = vi.fn();
        render(
            <MemoryRouter>
                <TemplateIssues issues={[{ variant: 'A', code: 'other_number', name: 'Promo', message: 'Está aprobada en «Ventas», no en «Soporte».' }]} workspaceId="ws_1" onFix={vi.fn()} onChangeNumber={onChangeNumber} />
            </MemoryRouter>,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Ver el número' }));
        expect(onChangeNumber).toHaveBeenCalled();
    });
});
