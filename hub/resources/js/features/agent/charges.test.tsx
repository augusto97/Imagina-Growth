import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { ChargesPart } from './Charges';
import { chargeProblems, chargesChangeText, chargesPayload, normalizeCharges } from './charges';
import type { AgentSettings } from './types';

/* Lo que el agente puede cobrar (0.80.0): la lista es del negocio y nace apagada. */

const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['manageInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace], require_two_factor: false } as never;
const account = (currency: string) => ({ id: 'pya_1', provider: 'wompi', provider_label: 'Wompi', name: 'X', mode: 'production', currency, is_default: true, status: 'active', last_error: null, last_event_at: null, webhook_url: null });

function open(charges: unknown, accounts: unknown[] = [account('COP')], packages?: string[]) {
    const charge = { key: 'charge', name: 'Mandar un cobro', permission: 'team', mode: 'team', next: null, needs: null, given_by: [], detail: {} };
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path.endsWith('/agent/permissions') ? { items: [charge], alone_understood: true, can_manage: true } : { data: { accounts, currency: 'COP', stats: null } }),
    );
    const last = { charges };
    function Harness() {
        const [s, setS] = useState({ default_mode: 'auto', charges } as unknown as AgentSettings);
        return (
            <ChargesPart
                s={s}
                packages={packages}
                set={(patch) => {
                    setS((v) => ({ ...v, ...patch }));
                    last.charges = patch.charges;
                }}
            />
        );
    }
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <Harness />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return last;
}

beforeAll(async () => {
    await loadAllTexts();
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('los cobros del agente', () => {
    it('de fábrica apagados; al guardar quita las filas vacías y dice qué falta', () => {
        const c = normalizeCharges(undefined);
        expect(c).toEqual({ enabled: false, currency: null, per_person: 2, per_day: 20, items: [] });
        const items = [
            { key: null, concept: ' Consulta ', amount: '80000', kind: 'payment', when: ' ' },
            { key: null, concept: '', amount: '', kind: 'payment', when: null },
            { key: null, concept: 'Plan', amount: '0', kind: 'deposit', when: null },
        ];
        const typed = normalizeCharges({ enabled: true, items });
        expect(chargesPayload(typed).items).toHaveLength(2);
        expect(chargesPayload(typed).items[0]).toMatchObject({ concept: 'Consulta', when: null });
        expect(chargeProblems(typed)).toEqual({ '2.amount': 'amount' });
        expect(chargeProblems(normalizeCharges({ enabled: true }))).toEqual({ items: 'none' });
        expect(chargesChangeText(i18n.t, { enabled: true, currency: 'COP', items: [{ concept: 'Consulta', amount: '80000.00' }] })).toMatch(/puede enviar cobros: .+\nConsulta: \$\s?80\.000/);
    });

    it('se prende, se escribe un cobro y queda en la moneda de la cuenta', async () => {
        const last = open({ enabled: false, items: [] });
        fireEvent.click(screen.getByRole('switch', { name: 'El agente puede enviar cobros' }));
        fireEvent.change(screen.getByLabelText('Qué cobra'), { target: { value: 'Consulta inicial' } });
        fireEvent.change(await screen.findByLabelText('Valor (COP)'), { target: { value: '80.000' } });
        expect(last.charges).toMatchObject({ enabled: true, currency: 'COP', items: [{ concept: 'Consulta inicial', amount: '80000', kind: 'payment' }] });
        // Si antes le pregunta a alguien (0.90.0) se elige en Acciones: aquí se lee y hay por dónde ir.
        expect(await screen.findByText('Le pregunta a tu equipo')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Cambiar en Acciones' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones');
    });

    it('con paquetes en venta no obliga a escribir una lista, y dice cuáles puede vender', () => {
        const last = open({ enabled: false, items: [] }, [account('COP')], ['10 clases', 'Bono de 5']);
        fireEvent.click(screen.getByRole('switch', { name: 'El agente puede enviar cobros' }));
        expect(last.charges).toMatchObject({ enabled: true, items: [] });
        expect(screen.getByText('También puede vender tus paquetes, con su precio: 10 clases, Bono de 5.')).toBeTruthy();
        expect(screen.queryByText('Agrega al menos un cobro con su valor.')).toBeNull();
        expect(chargeProblems(normalizeCharges({ enabled: true }), ['10 clases'])).toEqual({});
    });

    it('avisa si no hay cuenta o si la cuenta cobra en otra moneda', async () => {
        open({ enabled: false, items: [] }, []);
        expect(await screen.findByText(/conecta tu cuenta de Mercado Pago o Wompi/)).toBeTruthy();
        cleanup();
        const last = open({ enabled: true, currency: 'COP', items: [{ key: 'a', concept: 'Consulta', amount: '80000', kind: 'payment', when: null }] }, [account('USD')]);
        fireEvent.click(await screen.findByRole('button', { name: 'Ya están bien en USD' }));
        expect(last.charges).toMatchObject({ currency: 'USD', items: [{ amount: '80000' }] });
        expect(screen.queryByText(/no cobra hasta que los revises/)).toBeNull();
    });
});
