import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import es from '@/locales/es-CO/contacts.json';
import { HighlightsCard } from './HighlightsCard';
import { type ContactHighlightsData, type ContactRecapData, type HighlightFormat, LEAD_CARD_KEYS, ORIGIN_CARD_KEYS, chatHighlights, emptyKey, hasHighlights, highlightView, recapView } from './highlights';
import type { ContactProfile } from './api';
import { isSystemEvent } from './labels';
import { SummaryTab } from './profile/SummaryTab';

/* Destacados del perfil y del chat (0.19.0, competencia-experiencia.md §3 #27): seis datos y un resumen de 3 líneas. */

const f: HighlightFormat = {
    money: (amount) => `$ ${amount}`,
    date: (iso) => `día ${iso.slice(0, 10)}`,
    dateTime: (iso) => `cita ${iso.slice(0, 16)}`,
    channel: (channel) => (channel === 'paid_social' ? 'Redes pagadas' : channel),
};

describe('cómo se dice cada destacado', () => {
    it('dice lo que compró, cuándo y si se le pasó la próxima compra', () => {
        expect(highlightView({ key: 'value', value: { amount: '850000', orders: 4 } }, f)).toMatchObject({ text: 'value', values: { amount: '$ 850000', count: 4 } });
        expect(highlightView({ key: 'last_order', value: { days: 0, date: '2026-12-06' } }, f).text).toBe('today');
        // 0.26.1 (E15): el hub manda días de calendario; 1 es «Ayer», nunca «Hoy» ni «Hace 1 día».
        expect(highlightView({ key: 'last_order', value: { days: 1, date: '2026-12-05T20:00:00-05:00' } }, f).text).toBe('yesterday');
        expect(highlightView({ key: 'last_contact', value: { days: 1, date: '2026-12-05' } }, f).text).toBe('yesterday');
        expect(highlightView({ key: 'last_order', value: { days: 2, date: '2026-12-04' } }, f)).toMatchObject({ text: 'daysAgo', values: { count: 2 } });
        expect(highlightView({ key: 'last_order', value: { days: 12, date: '2026-11-24' } }, f)).toMatchObject({ text: 'daysAgo', values: { count: 12 } });
        expect(highlightView({ key: 'next_order', value: { date: '2026-11-30', overdue: true } }, f)).toMatchObject({ text: 'overdue', tone: 'warning' });
        expect(highlightView({ key: 'next_order', value: { date: '2026-12-20', overdue: false } }, f)).toMatchObject({ text: 'expected', tone: 'default' });
    });

    it('pinta el riesgo y el interés con su tono', () => {
        expect(highlightView({ key: 'churn', value: { band: 'high' } }, f)).toMatchObject({ text: 'churn_high', tone: 'danger' });
        expect(highlightView({ key: 'churn', value: { band: 'low' } }, f).tone).toBe('success');
        expect(highlightView({ key: 'temperature', value: { temperature: 'warm', score: 64 } }, f)).toMatchObject({ text: 'tempScore_warm', values: { score: 64 }, tone: 'default' });
        expect(highlightView({ key: 'temperature', value: { temperature: 'cold', score: null } }, f).text).toBe('temp_cold');
    });

    it('cómo llegó: lo que dijo la persona gana sobre el canal medido', () => {
        expect(highlightView({ key: 'origin', value: { channel: 'hdyhau:Una amiga', campaign: null } }, f)).toMatchObject({ text: 'said', values: { channel: 'Una amiga' } });
        expect(highlightView({ key: 'origin', value: { channel: 'paid_social', campaign: 'navidad' } }, f)).toMatchObject({ text: 'campaign', values: { channel: 'Redes pagadas', campaign: 'navidad' } });
    });

    it('servicios: en qué va, cuánto vale y la próxima cita', () => {
        expect(highlightView({ key: 'lead_stage', value: { label: 'Propuesta', service: 'Diseño web', open: true } }, f)).toMatchObject({ text: 'stageService', tone: 'success' });
        expect(highlightView({ key: 'lead_value', value: { amount: '3200000' } }, f)).toMatchObject({ text: 'amount', values: { amount: '$ 3200000' } });
        expect(highlightView({ key: 'next_appointment', value: { starts_at: '2026-12-09T15:00:00Z', service: null } }, f)).toMatchObject({ text: 'appointment' });
    });

    it('un dato vacío no inventa nada', () => {
        expect(highlightView({ key: 'churn', value: null }, f).text).toBeNull();
        expect(highlightView({ key: 'last_contact', value: { days: null } }, f).text).toBeNull();
        expect(hasHighlights({ kind: 'store', items: [{ key: 'churn', value: null }] })).toBe(false);
        expect(hasHighlights(undefined)).toBe(false);
    });

    it('sin dato, dice por qué en palabras si el hub lo manda (K7)', () => {
        expect(emptyKey({ key: 'next_order', value: null, empty: 'second_purchase' })).toBe('contacts.highlightsEmpty.second_purchase');
        expect(emptyKey({ key: 'churn', value: null })).toBe('contacts.highlights.none');
        const words = es.contacts.highlightsEmpty as Record<string, string>;
        for (const reason of ['no_orders', 'first_purchase', 'second_purchase', 'nightly', 'no_points', 'unknown_origin', 'no_lead', 'no_value', 'no_appointment', 'no_contact']) {
            expect(words[reason]).toBeTruthy();
        }
    });
});

describe('al lado del chat', () => {
    it('va lo que tiene un dato y los vacíos que invitan a hacer algo, una sola vez cada uno (0.84.0)', () => {
        const items: ContactHighlightsData['items'] = [
            { key: 'value', value: null, empty: 'no_orders' },
            { key: 'last_order', value: null, empty: 'no_orders' },
            { key: 'next_order', value: null, empty: 'first_purchase' },
            { key: 'churn', value: { band: 'low' } },
            { key: 'last_contact', value: { days: null }, empty: 'no_contact' },
            { key: 'origin', value: null, empty: 'unknown_origin' },
        ];
        expect(chatHighlights(items, f).map((i) => i.key)).toEqual(['value', 'churn']);
        expect(chatHighlights([{ key: 'next_appointment', value: null, empty: 'no_appointment' }], f)).toHaveLength(1);
        expect(chatHighlights([], f)).toEqual([]);
    });
});

describe('lo que se lee del resumen (0.84.0)', () => {
    const recap = (over: Partial<ContactRecapData>): ContactRecapData => ({
        lines: ['Hernán ha hecho 7 pedidos por $2.475.600.', 'Sin señales de riesgo por ahora.', 'Recomiéndale algo que combine con lo que ya compró.'],
        source: 'fallback',
        generated_at: null,
        kind: 'store',
        ...over,
    });

    it('sin IA no repite los datos que están debajo: queda qué conviene hacer', () => {
        expect(recapView(recap({}), true)).toEqual({ lines: [], next: 'Recomiéndale algo que combine con lo que ya compró.' });
        // Sin datos a la vista, las tres líneas son lo único que hay.
        expect(recapView(recap({}), false).lines).toHaveLength(3);
        expect(recapView(recap({ lines: ['Pidió ortodoncia.', ' '] }), true)).toEqual({ lines: ['Pidió ortodoncia.'], next: null });
    });

    it('el de la IA va completo', () => {
        expect(recapView(recap({ source: 'ai' }), true)).toMatchObject({ next: null });
        expect(recapView(recap({ source: 'ai' }), true).lines).toHaveLength(3);
        expect(recapView(undefined, true)).toEqual({ lines: [], next: null });
    });

    it('sin IA disponible no ofrece pedir otra versión, y el interés no va en rojo', async () => {
        const highlights: ContactHighlightsData = { kind: 'services', items: [{ key: 'temperature', value: { temperature: 'hot', score: 80 } }] };
        const answer = { ...recap({ kind: 'services' }), ai: false };
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/highlights') ? highlights : answer));
        const { container } = wrap(<HighlightsCard source={{ kind: 'chat', id: 'cnv_1' }} compact />);
        expect(await screen.findByText('Recomiéndale algo que combine con lo que ya compró.')).toBeTruthy();
        expect(screen.queryByText(/ha hecho 7 pedidos/)).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
        expect(container.querySelector('[data-temperature="hot"]')?.textContent).toContain('80');
        expect(container.innerHTML).not.toContain('text-destructive');
    });
});

describe('eventos del sistema en la actividad', () => {
    it('pliega lo que pone la plataforma, no lo que hace la persona', () => {
        expect(isSystemEvent('segment.entered')).toBe(true);
        expect(isSystemEvent('flow.exited')).toBe(true);
        expect(isSystemEvent('message.delivered')).toBe(true);
        expect(isSystemEvent('order.paid')).toBe(false);
        expect(isSystemEvent('message.clicked')).toBe(false);
        expect(isSystemEvent('consent.granted')).toBe(false);
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Pinturas La 14',
    slug: 'pinturas',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'viewContacts'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la tarjeta de destacados', () => {
    it('es la misma en el chat: seis datos, el resumen y «Regenerar»', async () => {
        const highlights: ContactHighlightsData = {
            kind: 'store',
            items: [
                { key: 'value', value: { amount: '850000', orders: 4 } },
                { key: 'last_order', value: { days: 12, date: '2026-11-24' } },
                { key: 'next_order', value: null },
                { key: 'churn', value: { band: 'medium' } },
                { key: 'loyalty', value: { points: 120, tier: null } },
                { key: 'origin', value: { channel: 'hdyhau:Una amiga' } },
            ],
        };
        const recap: ContactRecapData = { lines: ['Compra pintura cada mes.', 'Pregunta por envíos.', 'Le gusta el blanco hueso.'], source: 'ai', generated_at: '2026-12-06T12:00:00Z', kind: 'store' };
        const regenerated: ContactRecapData = { ...recap, lines: ['Línea nueva.', 'Otra.', 'Y otra.'] };
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/highlights') ? highlights : recap));
        const post = vi.spyOn(api, 'post').mockResolvedValue(regenerated);

        wrap(<HighlightsCard source={{ kind: 'chat', id: 'cnv_1' }} compact />);

        expect(await screen.findByText('Compra pintura cada mes.')).toBeTruthy();
        expect(screen.getByText('Hace 12 días')).toBeTruthy();
        expect(screen.getByText('Dijo: Una amiga')).toBeTruthy();
        expect(get).toHaveBeenCalledWith(expect.stringContaining('/inbox/conversations/cnv_1/highlights'), expect.anything());

        await userEvent.click(screen.getByRole('button', { name: /Regenerar/ }));
        await waitFor(() => expect(screen.getByText('Línea nueva.')).toBeTruthy());
        expect(post).toHaveBeenCalledWith(expect.stringContaining('/inbox/conversations/cnv_1/contact-recap'));
    });

    it('en el perfil no repite lo que ya dice «Su proceso»; en el chat sí lo muestra (0.59.0)', async () => {
        const highlights: ContactHighlightsData = {
            kind: 'services',
            items: [
                { key: 'lead_stage', value: { label: 'Asistió', service: 'Ortodoncia', open: true } },
                { key: 'lead_value', value: { amount: '4610000' } },
                { key: 'next_appointment', value: null, empty: 'no_appointment' },
                { key: 'temperature', value: { temperature: 'cold', score: 6 } },
                { key: 'origin', value: { channel: 'whatsapp', campaign: null } },
                { key: 'last_contact', value: { days: 3, date: '2026-12-12' } },
            ],
        };
        const recap: ContactRecapData = { lines: ['Pidió ortodoncia.'], source: 'fallback', generated_at: '2026-12-15T12:00:00Z', kind: 'services' };
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/highlights') ? highlights : recap));

        const profile = wrap(<HighlightsCard source={{ kind: 'contact', id: 'ct_1' }} omit={LEAD_CARD_KEYS} />);
        expect(await screen.findByText('Próxima cita')).toBeTruthy();
        expect(screen.getByText('Cómo llegó')).toBeTruthy();
        expect(screen.queryByText('En qué va')).toBeNull();
        expect(screen.queryByText('Valor del negocio')).toBeNull();
        expect(screen.queryByText('Interés')).toBeNull();
        profile.unmount();

        wrap(<HighlightsCard source={{ kind: 'chat', id: 'cnv_1' }} compact />);
        expect(await screen.findByText('En qué va')).toBeTruthy();
        expect(screen.getByText('Valor del negocio')).toBeTruthy();
        expect(screen.getByText('Interés')).toBeTruthy();
    });

    it('en el perfil, por dónde llegó va solo en «De dónde llegó», y con una compra no se repite como «Primera compra» (0.81.0)', async () => {
        const highlights: ContactHighlightsData = {
            kind: 'store',
            items: [
                { key: 'last_order', value: { days: 12, date: '2026-11-24' } },
                { key: 'origin', value: { channel: 'whatsapp', campaign: null } },
            ],
        };
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/highlights') ? highlights : { lines: [], source: 'fallback', generated_at: null, kind: 'store' }));
        const stats = { orders_count: 1, aov_ws: '90000', avg_days_between_orders: null, first_order_at: '2026-11-24T12:00:00Z', refunds_count: 0, coupon_orders_ratio: null };
        const profile = { id: 'ct_1', currency: 'COP', stats, monthly: [], first_source: { channel: 'whatsapp', at: '2026-11-20T12:00:00Z' }, first_order_source: null, hdyhau: null, first_seen_at: null, last_seen_at: null, merged_count: 0 } as unknown as ContactProfile;

        const one = wrap(
            <>
                <HighlightsCard source={{ kind: 'contact', id: 'ct_1' }} omit={ORIGIN_CARD_KEYS} />
                <SummaryTab profile={profile} />
            </>,
        );
        expect(await screen.findByText('Hace 12 días')).toBeTruthy();
        expect(screen.queryByText('Cómo llegó')).toBeNull();
        expect(screen.getByText(/20.*nov/i)).toBeTruthy();
        expect(screen.queryByText('Primera compra')).toBeNull();
        one.unmount();

        wrap(<SummaryTab profile={{ ...profile, stats: { ...stats, orders_count: 3 } } as unknown as ContactProfile} />);
        expect(screen.getByText('Primera compra')).toBeTruthy();
    });
});
