import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import type { ChannelAccount } from './api';
import { type CallingData, callingForm, canSave, changed, missingRequirements, saveProblems, sortedRequirements } from './calling';
import CallingDialog from './dialogs/CallingDialog';

/* Activar las llamadas de WhatsApp en un número oficial (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1). */

const data = (patch: Partial<CallingData> = {}): CallingData => ({
    account: { id: 'cha_1', name: 'Pinturas La 14' },
    enabled: false,
    callback_permission: true,
    show_icon: true,
    synced_at: null,
    last_error: null,
    requirements: [
        { key: 'limit', state: 'ok', text: 'Tu número puede escribirles a 2.000 personas al día o más.' },
        { key: 'hours', state: 'ok', text: 'Las llamadas entran en tu horario: lunes a viernes de 8:00 a 18:00.' },
        { key: 'webhook', state: 'unknown', text: 'Quien administra la plataforma debe suscribir el campo «calls» en el webhook de la app de Meta.' },
    ],
    ready: true,
    hours: { text: 'lunes a viernes de 8:00 a 18:00', holidays: 3, closed_on_holidays: true },
    meta_status: 'DISABLED',
    meta_error: null,
    ring: { assignee_seconds: 15, timeout_seconds: 45 },
    ...patch,
});

const missingLimit = { key: 'limit' as const, state: 'missing' as const, text: 'Tu número todavía puede escribirles a 250 personas al día; las llamadas necesitan 2.000.' };

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const account = { id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'Pinturas La 14', status: 'active', calling: { enabled: false } } as unknown as ChannelAccount;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica', () => {
    it('lo que falta frena encender; apagar siempre se puede', () => {
        const blocked = data({ requirements: [missingLimit, ...data().requirements], ready: false });
        expect(missingRequirements(blocked)).toEqual([missingLimit]);
        expect(canSave(blocked, { ...callingForm(blocked), enabled: true })).toBe(false);
        expect(canSave(blocked, callingForm(blocked))).toBe(true);
        // Ya encendido (p. ej. bajó el límite después): se puede seguir guardando o apagar.
        expect(canSave({ ...blocked, enabled: true }, { ...callingForm(blocked), enabled: true })).toBe(true);
        expect(canSave(data(), { ...callingForm(data()), enabled: true })).toBe(true);
    });

    it('primero lo que falta, después lo que no se sabe', () => {
        const d = data({ requirements: [...data().requirements, missingLimit] });
        expect(sortedRequirements(d).map((r) => r.state)).toEqual(['missing', 'unknown', 'ok', 'ok']);
    });

    it('si cambió algo y por qué no se guardó, en palabras del hub', () => {
        expect(changed(data(), callingForm(data()))).toBe(false);
        expect(changed(data(), { ...callingForm(data()), show_icon: false })).toBe(true);
        const error = new ApiError(422, 'validation', 'x', { requirements: 'Falta A' }, { errors: { requirements: ['Falta A', 'Falta B'] } });
        expect(saveProblems(error)).toEqual({ requirements: ['Falta A', 'Falta B'], meta: null, account: null });
        expect(saveProblems(new ApiError(422, 'validation', 'x', { meta: '(#138000) Calling not allowed' }))).toEqual({ requirements: [], meta: '(#138000) Calling not allowed', account: null });
        expect(saveProblems(new Error('red'))).toBeNull();
    });
});

describe('el diálogo', () => {
    const renderDialog = () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
        return render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <CallingDialog account={account} onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
    };

    it('muestra los requisitos, el horario y cómo suenan, y enciende sin grabar', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: data() });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: data({ enabled: true }) });
        renderDialog();

        expect(await screen.findByText('Quien administra la plataforma debe suscribir el campo «calls» en el webhook de la app de Meta.')).toBeInTheDocument();
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/calling', expect.anything());
        expect(screen.getByText(/Las llamadas entran solo en tu horario: lunes a viernes de 8:00 a 18:00\. En los 3 festivos próximos no entran llamadas\./)).toBeInTheDocument();
        expect(screen.getByText(/primero 15 segundos solo para quien tiene el chat asignado/)).toBeInTheDocument();
        expect(screen.getByText(/no se graban ni se transcriben\. En la historia/)).toBeInTheDocument();
        // Los ajustes de Meta solo aparecen al encender.
        expect(screen.queryByRole('switch', { name: 'Mostrar el botón de llamar en el chat' })).toBeNull();

        fireEvent.click(screen.getByRole('switch', { name: 'Recibir llamadas en este número' }));
        fireEvent.click(screen.getByRole('switch', { name: 'Mostrar el botón de llamar en el chat' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/calling', { enabled: true, callback_permission: true, show_icon: false });
    });

    it('con un requisito que falta no deja encender y lo dice', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: data({ requirements: [missingLimit], ready: false }) });
        const put = vi.spyOn(api, 'put');
        renderDialog();

        expect(await screen.findByText(missingLimit.text)).toBeInTheDocument();
        expect(screen.getByRole('switch', { name: 'Recibir llamadas en este número' })).toBeDisabled();
        expect(screen.getByText('Para encenderlo, primero resuelve lo que falta arriba.')).toBeInTheDocument();
        expect(put).not.toHaveBeenCalled();
    });

    it('si Meta no lo acepta, muestra su motivo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: data() });
        vi.spyOn(api, 'put').mockRejectedValue(new ApiError(422, 'validation', 'x', { meta: 'Meta: el número no puede recibir llamadas todavía.' }));
        renderDialog();

        fireEvent.click(await screen.findByRole('switch', { name: 'Recibir llamadas en este número' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByText('Meta: el número no puede recibir llamadas todavía.')).toBeInTheDocument();
        expect(screen.getByText('No se guardó')).toBeInTheDocument();
    });
});
