import { cleanup, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cans, row } from './fixtures';
import { fakeHub, show } from './harness';
import { QuotesHistory, QuotesSection } from './QuotesSection';
import { QuoteStrip } from './QuoteStrip';
import type { QuoteMoneyNow, QuoteRow } from './types';

/* En qué va una cotización, en el chat, en el lead y en el perfil (0.92.0): la que más importa primero, con lo que sigue a un toque. */

const due = (more: Partial<QuoteMoneyNow> = {}): QuoteMoneyNow => ({ paid: '0.00', left: '3400000.00', kind: 'deposit', next: '1700000.00', processing: false, paid_at: null, link: null, blocked: null, ...more });
const viewed = (more: Partial<QuoteRow> = {}): QuoteRow =>
    row({ id: 'sqt_1', number: 1042, name: 'Pintura de la casa', title: 'Pintura de la casa', state: 'viewed', total: '3400000.00', viewed_at: '2027-01-04T11:00:00Z', sent_at: '2027-01-04T10:00:00Z', money: due(), can: cans({ remind: true, charge: true, pay: true }), ...more });

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2027-01-04T13:00:00Z'), toFake: ['Date'] });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('la franja del chat', () => {
    it('dice cuál, por cuánto y en qué va; lo que sigue abre su diálogo sin salir del chat', async () => {
        const user = userEvent.setup();
        const { router } = show(<QuoteStrip quotes={[viewed()]} />, { at: '/w/ws_1/bandeja/cnv_1?filtro=mias' });
        const strip = within(screen.getByRole('region', { name: 'Cotizaciones' }));
        const link = strip.getByRole('link');
        expect(link.textContent).toBe('Ver Pintura de la casa· $3.400.000· La abrió hace 2 horas');
        expect(link).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1?filtro=mias&cotizacion=sqt_1');
        await user.click(strip.getByRole('button', { name: 'Recordársela' }));
        expect(router.state.location.search).toBe('?filtro=mias&cotizacion=sqt_1&hacer=recordar');
        await user.click(strip.getByRole('button', { name: 'Cobrar el anticipo' }));
        expect(router.state.location.search).toBe('?filtro=mias&cotizacion=sqt_1&hacer=cobrar');
    });

    it('recién abierta dice hace cuánto y no propone insistirle', () => {
        show(<QuoteStrip quotes={[viewed({ viewed_at: '2027-01-04T12:50:00Z' })]} />);
        expect(screen.getByRole('link').textContent).toContain('La abrió hace 10 minutos');
        expect(screen.queryByRole('button', { name: 'Recordársela' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Cobrar el anticipo' })).toBeInTheDocument();
    });

    it('con tres muestra la que más importa y despliega las demás', async () => {
        const user = userEvent.setup();
        show(<QuoteStrip quotes={[viewed(), row({ id: 'sqt_2', name: 'Cotización 1040', number: 1040, state: 'expired', valid_until: '2027-01-02', can: cans({ renew: true }) }), row({ id: 'sqt_3', name: 'Cotización', missing: 2 })]} />);
        expect(screen.getAllByRole('listitem')).toHaveLength(1);
        const more = screen.getByRole('button', { name: 'y 2 más' });
        expect(more).toHaveAttribute('aria-expanded', 'false');
        await user.click(more);
        const items = screen.getAllByRole('listitem');
        expect(items).toHaveLength(3);
        expect(items[1]).toHaveTextContent('Se venció el 2 de enero');
        expect(within(items[1] as HTMLElement).getByRole('button', { name: 'Renovarla' })).toBeInTheDocument();
        expect(items[2]).toHaveTextContent('Borrador: faltan 2 precios');
        expect(within(items[2] as HTMLElement).getByRole('button', { name: 'Seguir' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Ver menos' }));
        expect(screen.getAllByRole('listitem')).toHaveLength(1);
    });

    it('sin cotizaciones no ocupa nada y no le pide nada al hub', () => {
        const hub = fakeHub({});
        const { container } = show(<QuoteStrip quotes={undefined} />);
        expect(container).toBeEmptyDOMElement();
        expect(hub.calls).toEqual([]);
    });
});

describe('en el lead y en el perfil', () => {
    const old = [row({ id: 'sqt_7', name: 'Reja', state: 'declined', number: 1001, decline: { reason: 'price', label: 'Es caro', note: null, at: '2026-12-20T12:00:00Z' }, can: cans({ edit: true }) }), row({ id: 'sqt_8', name: 'Portón', state: 'cancelled', number: 1000 })];

    it('las que piden algo con su botón y las de antes plegadas', async () => {
        fakeHub({ 'GET contacts/ct_1/sales-quotes': () => ({ live: [viewed()], data: [viewed(), ...old] }) });
        const user = userEvent.setup();
        const { router } = show(<QuotesSection contact="ct_1" target={{ lead: 'ld_1' }} />, { at: '/w/ws_1/leads' });
        const section = within(await screen.findByTestId('quotes-section'));
        expect(section.getAllByRole('listitem')).toHaveLength(1);
        expect(section.getByText('Abierta')).toBeInTheDocument();
        await user.click(section.getByRole('button', { name: 'Ver 2 anteriores' }));
        expect(section.getAllByRole('listitem')).toHaveLength(3);
        // De las que ya no se mueven solo se mira qué pasó.
        expect(section.getAllByRole('button', { name: 'Recordársela' })).toHaveLength(1);
        await user.click(section.getByRole('button', { name: 'Cotizar' }));
        expect(router.state.location.search).toBe('?cotizar=ld_1');
    });

    it('la que todavía no tiene ningún precio no parece gratis', () => {
        show(<QuotesHistory quotes={[row({ name: 'Pintura de la casa', total: '0.00', missing: 1 })]} target={{ chat: 'cnv_1' }} />);
        expect(screen.getByRole('link', { name: 'Pintura de la casa' })).toBeInTheDocument();
        expect(screen.getByText(/falta 1 precio/)).toBeInTheDocument();
        expect(screen.queryByText(/\$0/)).toBeNull();
    });

    it('si nunca se le ha cotizado, o quien mira no usa el embudo, no sale', async () => {
        const hub = fakeHub({ 'GET contacts/ct_1/sales-quotes': () => ({ live: [], data: [] }) });
        const first = show(<QuotesSection contact="ct_1" target={{ contact: 'ct_1' }} framed />);
        await vi.waitFor(() => expect(hub.calls).toHaveLength(1));
        expect(first.container).toBeEmptyDOMElement();
        first.unmount();
        const other = show(<QuotesSection contact="ct_1" target={{ contact: 'ct_1' }} />, { ws: { abilities: ['viewWorkspace'] as never } });
        expect(other.container).toBeEmptyDOMElement();
        expect(hub.calls).toHaveLength(1);
    });

    it('al lado del chat usa lo que ya trajo el perfil', () => {
        const hub = fakeHub({});
        show(<QuotesHistory quotes={[viewed(), ...old]} target={{ chat: 'cnv_1' }} />);
        expect(screen.getByRole('link', { name: 'Pintura de la casa' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Ver 2 anteriores' })).toBeInTheDocument();
        expect(hub.calls).toEqual([]);
    });
});
