import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { SendingRules } from './api';
import { SendingRulesTab, dayRanges } from './SendingRulesTab';

/* Reglas de envío (0.34.0, revisión de módulos M10): el horario legal, los festivos, los límites y lo aplazado. */

const OWNER: Ability[] = ['viewWorkspace', 'manageWorkspace', 'manageMarketing'];

function wrap(node: ReactNode, abilities: Ability[] = OWNER) {
    const workspace = {
        id: 'ws_1',
        name: 'Tienda Café',
        slug: 'cafe',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities,
        requires_two_factor: false,
    } as unknown as Workspace;
    const me = {
        user: {
            id: 'usr_1',
            name: 'Dueña',
            email: 'duena@cafe.co',
            locale: 'es-CO',
        },
        workspaces: [workspace],
        require_two_factor: false,
    };
    const client = new QueryClient({
        defaultOptions: {
            queries: { retry: false },
            mutations: { retry: false },
        },
    });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me } as never}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const CO_DAYS = [1, 2, 3, 4, 5].map((day) => ({ day, from: '07:00', to: '19:00' })).concat([{ day: 6, from: '08:00', to: '15:00' }]);

function rules(patch: Partial<SendingRules> = {}): SendingRules {
    return {
        country: 'CO',
        timezone: 'America/Bogota',
        countries: [
            {
                country: 'CO',
                own_rules: true,
                timezone: 'America/Bogota',
                contacts: 120,
                days: [...CO_DAYS, { day: 7, from: null, to: null }],
                open_now: false,
                closed_reason: 'sunday',
                next_open: '2026-12-14T12:00:00+00:00',
                holidays: [
                    { date: '2026-12-25', name: 'Navidad' },
                    { date: '2027-01-01', name: 'Año Nuevo' },
                ],
            },
        ],
        frequency: {
            per_day: 1,
            per_week: 3,
            one_channel_per_week: false,
            max_per_week: 6,
            default_per_week: 3,
        },
        week: {
            from: '2026-12-07',
            to: '2026-12-13',
            total: 14,
            reasons: [
                { reason: 'sunday', n: 9 },
                { reason: 'frequency_week', n: 5 },
            ],
            last_week_total: 3,
        },
        waiting: {
            total: 9,
            messages: 2,
            campaigns: 7,
            flows: 0,
            next_at: '2026-12-14T12:00:00+00:00',
        },
        ...patch,
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('reglas de envío (M10)', () => {
    it('junta los días seguidos con el mismo horario', () => {
        expect(dayRanges([...CO_DAYS, { day: 7, from: null, to: null }])).toEqual([
            { first: 1, last: 5, from: '07:00', to: '19:00' },
            { first: 6, last: 6, from: '08:00', to: '15:00' },
            { first: 7, last: 7, from: null, to: null },
        ]);
    });

    it('muestra el horario legal, que hoy no se envía, los festivos y lo aplazado esta semana con su motivo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(rules());
        render(wrap(<SendingRulesTab />));

        expect(await screen.findByText('Horario legal en Colombia')).toBeInTheDocument();
        expect(screen.getByText('Lunes a viernes')).toBeInTheDocument();
        expect(screen.getByText('7:00 a 19:00')).toBeInTheDocument();
        expect(screen.getByText('8:00 a 15:00')).toBeInTheDocument();
        expect(screen.getAllByText('No se envía')).toHaveLength(2);
        expect(screen.getByText('Hoy no: domingo')).toBeInTheDocument();
        expect(screen.getByText('Navidad')).toBeInTheDocument();
        expect(screen.getByText(/14 mensajes se aplazaron esta semana/)).toBeInTheDocument();
        expect(screen.getByText('Era domingo')).toBeInTheDocument();
        expect(screen.getByText('Ya había recibido su límite de la semana')).toBeInTheDocument();
        expect(screen.getByText(/9 mensajes esperan para salir; lo primero sale el/)).toBeInTheDocument();
    });

    it('los límites se ajustan dentro de la ley y se guardan', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(rules());
        const put = vi.spyOn(api, 'put').mockResolvedValue(
            rules({
                frequency: {
                    per_day: 1,
                    per_week: 2,
                    one_channel_per_week: true,
                    max_per_week: 6,
                    default_per_week: 3,
                },
            }),
        );
        render(wrap(<SendingRulesTab />));

        const select = await screen.findByLabelText('Por semana');
        expect(within(select).getAllByRole('option')).toHaveLength(6);
        expect(screen.getByText('1 al día')).toBeInTheDocument();
        // «Guardar» sale cuando hay algo que guardar (0.84.0); «Descartar» lo deja como estaba.
        const save = () => screen.queryByRole('button', { name: 'Guardar los límites' });
        expect(save()).toBeNull();
        await user.selectOptions(select, '5');
        await user.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(select).toHaveValue('3');
        expect(save()).toBeNull();
        await user.selectOptions(select, '2');
        await user.click(screen.getByRole('switch', { name: 'Un solo canal por semana' }));
        await user.click(screen.getByRole('button', { name: 'Guardar los límites' }));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/consent/sending-rules', {
            marketing_per_week: 2,
            one_channel_per_week: true,
            skip_complaints: true,
            pause_active_chat: true,
        });
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Listo: los límites nuevos valen desde ya'));
    });

    it('quien no maneja el marketing los ve pero no los cambia; sin nada aplazado, no ocupa lugar', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            rules({
                week: {
                    from: '2026-12-07',
                    to: '2026-12-13',
                    total: 0,
                    reasons: [],
                    last_week_total: 0,
                },
                waiting: {
                    total: 0,
                    messages: 0,
                    campaigns: 0,
                    flows: 0,
                    next_at: null,
                },
            }),
        );
        render(wrap(<SendingRulesTab />, ['viewWorkspace']));
        expect(await screen.findByLabelText('Por semana')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Guardar los límites' })).not.toBeInTheDocument();
        expect(screen.queryByText('Lo aplazado esta semana')).toBeNull();
    });
});
