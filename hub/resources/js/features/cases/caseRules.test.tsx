import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/i18n';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { someSettings } from './cases.fixtures';
import { CaseSettingsPage } from './CaseSettingsPage';
import type { CaseSettingsData } from './types';

/*
 * Cómo se atienden los casos (0.91.0): nada cambia hasta guardar, viaja solo lo que se tocó, y lo que la ley pide se avisa sin impedirlo.
 */

let data: CaseSettingsData;
let news: { email: { status: string; from: null }; whatsapp: { status: string } };

function Where() {
    return <output data-testid="donde">{useLocation().pathname}</output>;
}

function show(abilities = ['manageInbox']) {
    const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', locale: 'es-CO', settings: {}, role: 'owner', abilities } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/casos/ajustes']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_9' }, workspaces: [workspace] } } as never}>
                        <CaseSettingsPage />
                        <Where />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const save = () => screen.getByRole('button', { name: 'Guardar cambios' });

describe('Cómo se atienden los casos', () => {
    let patch: MockInstance<typeof api.patch>;

    beforeEach(() => {
        data = someSettings();
        news = { email: { status: 'own', from: null }, whatsapp: { status: 'missing' } };
        vi.spyOn(api, 'get').mockImplementation((path) => {
            if (path.endsWith('/cases/settings')) return Promise.resolve(data);
            if (path.endsWith('/cases/form')) return Promise.resolve({ news });
            if (path.endsWith('/inbox/agents')) return Promise.resolve({ data: [{ id: 'usr_1', name: 'Luisa Ortiz' }, { id: 'usr_9', name: 'Marta Ruiz' }] });
            return Promise.resolve({ data: [{ id: 'itm_1', name: 'Garantías', members: [] }], max: 20 });
        });
        patch = vi.spyOn(api, 'patch').mockImplementation(() => Promise.resolve(data));
        useToasts.setState({ toasts: [] });
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('cambia los días y a quién le quedan, y guarda solo eso', async () => {
        const user = userEvent.setup();
        show();
        const days = await screen.findByRole<HTMLInputElement>('spinbutton', { name: 'Días hábiles para responder: Reclamo' });
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        await user.clear(days);
        await user.type(days, '8');
        await screen.findByRole('option', { name: 'Garantías' });
        await user.selectOptions(screen.getByRole('combobox', { name: 'Le quedan' }), 'Garantías');
        expect(screen.getByText(/Le avisamos a todo el equipo/)).toBeTruthy();
        await user.click(save());
        expect(patch.mock.calls).toEqual([['/api/w/ws_1/cases/settings', { kinds: { claim: { on: true, days: 8 } }, owner: null, team: 'itm_1' }]]);
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toEqual(['Ajustes guardados']));
    });

    it('con más días de los que da la ley lo avisa y deja guardar; con unos días que no sirven, no', async () => {
        const user = userEvent.setup();
        show();
        const days = await screen.findByRole<HTMLInputElement>('spinbutton', { name: 'Días hábiles para responder: Garantía' });
        expect(screen.getByText(/En Colombia la ley da 15 días hábiles/)).toBeTruthy();
        await user.clear(days);
        await user.type(days, '20');
        expect(screen.getByText('Dejaste más de los 15 días hábiles que da la ley para responder: garantía.')).toBeTruthy();
        await user.clear(days);
        await user.click(save());
        expect(patch).not.toHaveBeenCalled();
        expect(screen.getByText('Escribe un número de 1 a 60.')).toBeTruthy();
        expect(days.getAttribute('aria-invalid')).toBe('true');
        await user.type(days, '20');
        await user.click(save());
        expect(patch).toHaveBeenCalledOnce();
    });

    it('sin ningún tipo prendido dice por qué no se puede guardar, y uno apagado no pide sus días', async () => {
        const user = userEvent.setup();
        show();
        for (const name of ['Solicitud', 'Queja', 'Reclamo', 'Devolución', 'Garantía']) await user.click(await screen.findByRole('switch', { name }));
        expect(screen.queryByRole('spinbutton', { name: 'Días hábiles para responder: Reclamo' })).toBeNull();
        expect(screen.queryByText(/sin ninguno no se puede abrir un caso/)).toBeNull();
        await user.click(screen.getByRole('switch', { name: 'Sugerencia' }));
        expect(screen.getByText(/sin ninguno no se puede abrir un caso/)).toBeTruthy();
        // Sin devoluciones ni garantías, sus pasos no salen.
        expect(screen.queryByText('Pasos de una devolución o una garantía')).toBeNull();
        await user.click(save());
        expect(patch).not.toHaveBeenCalled();
    });

    it('los pasos se agregan, se mueven y se quitan con el teclado, y el foco no se pierde', async () => {
        const user = userEvent.setup();
        show();
        const fold = (await screen.findByText('Recibimos el producto → Lo revisamos')).closest('details');
        if (fold === null) throw new Error('sin los pasos de una devolución');
        const steps = within(fold);
        await user.click(steps.getByRole('button', { name: 'Agregar un paso', hidden: true }));
        const third = steps.getByRole('textbox', { name: 'Paso 3', hidden: true });
        await waitFor(() => expect(document.activeElement).toBe(third));
        await user.keyboard('Pagarle');
        await user.click(steps.getByRole('button', { name: 'Subir el paso 3', hidden: true }));
        await user.click(steps.getByRole('button', { name: 'Quitar el paso 1', hidden: true }));
        await waitFor(() => expect((document.activeElement as HTMLInputElement).value).toBe('Pagarle'));
        await user.click(save());
        expect(patch.mock.calls[0]?.[1]).toEqual({ steps: { return: ['Pagarle', 'Lo revisamos'] } });
    });

    it('dice si el cliente no se entera de nada, si quien los tenía ya no atiende, y pregunta por el menú solo si todavía no sale', async () => {
        news = { email: { status: 'none', from: null }, whatsapp: { status: 'pending' } };
        data = someSettings({ alone: false }, { owner: { id: 'usr_5', name: 'Pedro Gil', here: false } });
        show();
        expect((await screen.findByRole('link', { name: 'Ver qué falta' })).getAttribute('href')).toBe('/w/ws_1/casos/formulario');
        expect(screen.getByText(/Pedro Gil ya no atiende en este negocio/)).toBeTruthy();
        expect(screen.getByRole<HTMLSelectElement>('combobox', { name: 'Le quedan' }).value).toBe('usr_5');
        expect(screen.getByRole('switch', { name: 'Mostrar «Casos» en el menú' })).toBeTruthy();
    });

    it('lo que rechaza el hub se lee en su lugar y se quita al corregirlo', async () => {
        const user = userEvent.setup();
        patch.mockRejectedValueOnce(new ApiError(422, 'validation', 'No', { team: 'Ese equipo ya no existe. Elige otro.' }));
        show();
        await screen.findByRole('option', { name: 'Garantías' });
        const who = screen.getByRole('combobox', { name: 'Le quedan' });
        await user.selectOptions(who, 'Garantías');
        await user.click(save());
        expect(await screen.findByText('Ese equipo ya no existe. Elige otro.')).toBeTruthy();
        await user.selectOptions(who, 'Luisa Ortiz');
        expect(screen.queryByText('Ese equipo ya no existe. Elige otro.')).toBeNull();
    });

    it('las pestañas son direcciones, y quien no administra no las ve', async () => {
        const user = userEvent.setup();
        // La página para recibirlos tiene su propia prueba (`form/caseFormSettings.test.tsx`): aquí basta con llegar.
        vi.spyOn(api, 'get').mockImplementation(() => new Promise(() => undefined));
        show();
        await user.click(await screen.findByRole('tab', { name: 'Tu página para recibirlos' }));
        expect(screen.getByTestId('donde').textContent).toBe('/w/ws_1/casos/formulario');
        cleanup();
        show(['useInbox']);
        expect(screen.getByText('Los ajustes de los casos los cambia quien administra')).toBeTruthy();
        expect(screen.queryByRole('tab')).toBeNull();
    });
});
