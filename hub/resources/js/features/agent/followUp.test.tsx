import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { FollowUpSection } from './FollowUp';
import { addStep, FOLLOW_MAX_STEPS, FOLLOW_WAITS, followUpGap, passesFirstDay, removeStep, setStep, stepRole, waitLabel } from './followUp';
import type { AgentFollowUp, AgentSettings, FollowUpOverview } from './types';

/* El seguimiento automático en el estudio (0.73.0, modulos.md M11). */

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const F: AgentFollowUp = { enabled: true, steps: [4, 24, 72], team: true, best_hour: true, ask_permission: true, other_channels: true, paid_templates: false };

describe('los mensajes del seguimiento', () => {
    it('dice la espera en horas, al día siguiente o en días', () => {
        expect(waitLabel(4)).toEqual({ key: 'agent.studio.followUp.wait.hours', count: 4 });
        expect(waitLabel(24).key).toBe('agent.studio.followUp.wait.nextDay');
        expect(waitLabel(72)).toEqual({ key: 'agent.studio.followUp.wait.days', count: 3 });
        // Las de un día o más caen en días exactos: ninguna se redondea.
        expect(FOLLOW_WAITS.filter((h) => h >= 24).every((h) => h % 24 === 0)).toBe(true);
    });

    it('agrega hasta cinco, cambia uno y nunca se queda sin ninguno', () => {
        expect(addStep(F).steps).toEqual([4, 24, 72, 72]);
        expect(addStep({ ...F, steps: [2] }).steps).toEqual([2, 24]);
        const full = { ...F, steps: Array.from({ length: FOLLOW_MAX_STEPS }, () => 24) };
        expect(addStep(full)).toBe(full);
        expect(setStep(F, 1, 48).steps).toEqual([4, 48, 72]);
        expect(removeStep(F, 0).steps).toEqual([24, 72]);
        expect(removeStep({ ...F, steps: [4] }, 0).steps).toEqual([4]);
    });

    it('cada mensaje tiene su papel', () => {
        expect([0, 1, 2].map((i) => stepRole(i, 3))).toEqual(['first', 'middle', 'last']);
        expect(stepRole(0, 1)).toBe('only');
    });

    it('avisa que falta la plantilla solo si hace falta', () => {
        const channels = { official: true, unofficial: false, template: false, email: false };
        expect(passesFirstDay([4, 12])).toBe(false);
        expect(followUpGap(F, channels)).toBe('template');
        expect(followUpGap({ ...F, steps: [4, 12] }, channels)).toBeNull();
        expect(followUpGap(F, { ...channels, template: true })).toBeNull();
        expect(followUpGap(F, { ...channels, official: false, unofficial: true })).toBeNull();
        expect(followUpGap({ ...F, enabled: false }, channels)).toBeNull();
        expect(followUpGap(F, undefined)).toBeNull();
    });
});

const workspace = { id: 'ws_1', name: 'Tienda Café', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['useInbox', 'manageInbox'] } as unknown as Workspace;

function Harness({ start, onChange }: { start: AgentFollowUp; onChange: (f: AgentFollowUp) => void }) {
    const [follow, setFollow] = useState(start);
    return (
        <FollowUpSection
            s={{ follow_up: follow } as unknown as AgentSettings}
            set={(patch) => {
                if (!patch.follow_up) return;
                setFollow(patch.follow_up);
                onChange(patch.follow_up);
            }}
        />
    );
}

function show(start: AgentFollowUp, overview: Partial<FollowUpOverview> = {}) {
    const data: FollowUpOverview = {
        days: 30,
        enabled: start.enabled,
        results: { sent: 0, chats: 0, replied: 0, reply_rate: null, orders: 0, revenue: '0', currency: 'COP' },
        waiting: 0,
        channels: { official: true, unofficial: false, template: true, email: true },
        ...overview,
    };
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response(JSON.stringify({ data }), { status: 200, headers: { 'Content-Type': 'application/json' } }))));
    const onChange = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <Harness start={start} onChange={onChange} />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return onChange;
}

describe('«Seguimiento» del estudio', () => {
    it('apagado solo ofrece prenderlo; al prenderlo aparecen los tres mensajes', async () => {
        const onChange = show({ ...F, enabled: false });
        expect(screen.queryByText('Cuándo le escribe')).toBeNull();
        await userEvent.click(screen.getByRole('switch', { name: 'Retomar los chats sin respuesta' }));
        expect(onChange).toHaveBeenLastCalledWith(F);
        expect(screen.getAllByRole('listitem').filter((li) => within(li).queryByRole('combobox')).length).toBe(3);
        expect(screen.getByText('Se despide sin presionar y deja la puerta abierta.')).toBeTruthy();
    });

    it('cambia una espera, agrega un mensaje y prende la plantilla que cobra Meta', async () => {
        const onChange = show(F);
        await userEvent.selectOptions(screen.getByLabelText('Cuánto esperar antes del mensaje 1'), '2');
        expect(onChange).toHaveBeenLastCalledWith({ ...F, steps: [2, 24, 72] });
        await userEvent.click(screen.getByRole('button', { name: 'Agregar otro mensaje' }));
        expect(onChange).toHaveBeenLastCalledWith({ ...F, steps: [2, 24, 72, 72] });
        await userEvent.click(screen.getByRole('button', { name: 'Quitar el mensaje 4' }));
        await userEvent.click(screen.getByRole('switch', { name: 'Usar plantillas de WhatsApp que cobra Meta' }));
        expect(onChange).toHaveBeenLastCalledWith({ ...F, steps: [2, 24, 72], paid_templates: true });
    });

    it('avisa si falta la plantilla y muestra lo que logró', async () => {
        show(F, {
            channels: { official: true, unofficial: false, template: false, email: false },
            results: { sent: 40, chats: 25, replied: 10, reply_rate: 0.4, orders: 3, revenue: '450000', currency: 'COP' },
        });
        expect((await screen.findByRole('link', { name: 'Ver plantillas' })).getAttribute('href')).toBe('/w/ws_1/plantillas?canal=whatsapp');
        expect(screen.getByText('10 · 40 %')).toBeTruthy();
        expect(screen.getByText(/3 · .*450\.000/)).toBeTruthy();
    });
});
