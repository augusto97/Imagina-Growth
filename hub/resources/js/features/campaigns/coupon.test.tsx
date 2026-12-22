import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import i18n, { loadTexts } from '@/lib/i18n';
import { CouponFields, CouponIssues, CouponPauseNotice, CouponResults } from './CampaignCoupon';
import { codeExample, couponBody, couponDraft, couponPause, couponProblem, couponSummary, variantsWithoutCode } from './coupon';
import type { CampaignCouponRules, CampaignDetail, CampaignOptions, CampaignReport, Variant } from './types';

/* Cupón único por persona en campañas (0.34.0, revisión de módulos M13). */

const t = i18n.t.bind(i18n);

beforeAll(async () => {
    await loadTexts(['campaigns']);
});

afterEach(cleanup);

const rules: CampaignCouponRules = { kind: 'percent', amount: '15.00', expires_in_days: 5, minimum_amount: '80000.00', prefix: 'VUELVE' };

const templates: CampaignOptions['templates'] = [
    { id: 'tpl_A', name: 'Con cupón', channel: 'email', category: 'marketing', subject: 'Regalo', status: 'ready', shows_coupon: true },
    { id: 'tpl_B', name: 'Sin cupón', channel: 'email', category: 'marketing', subject: 'Hola', status: 'ready', shows_coupon: false },
];

const options = (available: boolean): CampaignOptions => ({
    segments: [],
    templates,
    active_channels: ['email'],
    rules: [],
    workspace: { timezone: 'America/Bogota', country: 'CO', currency: 'COP' },
    coupons: { available, max_days: 90, prefix_max: 12 },
    wa_rates: { effective_from: null, stale: false, source_url: '' },
});

describe('el formulario del cupón', () => {
    it('sin cupón empieza apagado con un 10 % que vence en 7 días; con cupón, lo guardado sin ceros de más', () => {
        expect(couponDraft(null)).toEqual({ enabled: false, kind: 'percent', amount: '10', days: '7', minimum: '', prefix: '' });
        expect(couponDraft(rules)).toEqual({ enabled: true, kind: 'percent', amount: '15', days: '5', minimum: '80000', prefix: 'VUELVE' });
        expect(couponDraft({ ...rules, kind: 'free_shipping', amount: '0.00', minimum_amount: null }).amount).toBe('');
    });

    it('dice lo primero que está mal, con las mismas reglas del hub', () => {
        const on = { ...couponDraft(null), enabled: true };
        expect(couponProblem({ ...on, amount: '150' })).toBe('percent');
        expect(couponProblem({ ...on, amount: '0' })).toBe('percent');
        expect(couponProblem({ ...on, kind: 'fixed_cart', amount: '0' })).toBe('fixed');
        expect(couponProblem({ ...on, kind: 'free_shipping', amount: '' })).toBeNull();
        expect(couponProblem({ ...on, days: '91' })).toBe('days');
        expect(couponProblem({ ...on, days: '2.5' })).toBe('days');
        expect(couponProblem({ ...on, minimum: '-1' })).toBe('minimum');
        expect(couponProblem({ ...on, prefix: 'BLACK-FRI' })).toBe('prefix');
        expect(couponProblem({ ...on, prefix: 'DEMASIADOLARGO' })).toBe('prefix');
        expect(couponProblem(on)).toBeNull();
        // Apagado nunca detiene el asistente.
        expect(couponProblem({ ...couponDraft(null), amount: '999' })).toBeNull();
    });

    it('lo que se guarda: null lo quita; el inicio en mayúsculas o null', () => {
        expect(couponBody(couponDraft(null))).toBeNull();
        expect(couponBody({ enabled: true, kind: 'fixed_cart', amount: '20000', days: '3', minimum: '', prefix: 'vuelve' })).toEqual({
            kind: 'fixed_cart',
            amount: 20000,
            expires_in_days: 3,
            minimum_amount: null,
            prefix: 'VUELVE',
        });
        expect(couponBody({ enabled: true, kind: 'free_shipping', amount: '', days: '7', minimum: '50000', prefix: ' ' })).toEqual({
            kind: 'free_shipping',
            amount: 0,
            expires_in_days: 7,
            minimum_amount: 50000,
            prefix: null,
        });
        expect(codeExample('vuelve')).toBe('VUELVE-7K2Q9X');
        expect(codeExample('')).toBe('CMP-7K2Q9X');
    });

    it('sabe qué variante no muestra el código; una plantilla que no conoce no cuenta', () => {
        const variants: Variant[] = [
            { key: 'A', template_id: 'tpl_A', weight: 1 },
            { key: 'B', template_id: 'tpl_B', weight: 1 },
            { key: 'C', template_id: 'tpl_nueva', weight: 1 },
            { key: 'D', template_id: null, weight: 1 },
        ];
        expect(variantsWithoutCode(variants, templates)).toEqual(['B']);
    });

    it('el resumen dice el descuento, cuándo vence y la compra mínima', () => {
        expect(couponSummary(t, rules, 'COP', 'es-CO')).toMatch(/^15 % de descuento · vence en 5 días · en compras desde \$\s?80\.000$/);
        expect(couponSummary(t, { ...rules, kind: 'fixed_cart', amount: '20000.00', expires_in_days: 1, minimum_amount: null }, 'COP', 'es-CO')).toMatch(
            /^\$\s?20\.000 de descuento · vence en 1 día$/,
        );
        expect(couponSummary(t, { ...rules, kind: 'free_shipping', amount: '0.00', minimum_amount: null }, 'COP', 'es-CO')).toBe(
            'Envío gratis · vence en 5 días',
        );
    });

    it('al prenderlo pide las reglas, avisa si no hay tienda y si el mensaje no muestra el código', () => {
        function Harness({ available, variants }: { available: boolean; variants: Variant[] }) {
            const [draft, setDraft] = useState(couponDraft(null));
            return (
                <CouponFields draft={draft} onChange={setDraft} options={options(available)} variants={variants} currency="COP" workspaceId="ws_1" canManage />
            );
        }
        render(
            <MemoryRouter>
                <Harness available={false} variants={[{ key: 'A', template_id: 'tpl_B', weight: 1 }]} />
            </MemoryRouter>,
        );
        expect(screen.queryByLabelText('Descuento (%)')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('switch', { name: 'Dar un cupón único a cada persona' }));
        expect(screen.getByLabelText('Descuento (%)')).toHaveValue('10');
        expect(screen.getByText(/necesitas tu tienda WooCommerce conectada/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Revisar la tienda' })).toHaveAttribute('href', '/w/ws_1/sitios');
        expect(screen.getByText(/no muestra el código del cupón/)).toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Descuento (%)'), { target: { value: '150' } });
        expect(screen.getByText('El descuento va de 1 % a 100 %.')).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Tipo de descuento'), { target: { value: 'free_shipping' } });
        expect(screen.queryByLabelText('Descuento (%)')).not.toBeInTheDocument();
        expect(screen.queryByText('El descuento va de 1 % a 100 %.')).not.toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Inicio del código (opcional)'), { target: { value: 'vuelve' } });
        expect(screen.getByText(/VUELVE-7K2Q9X/)).toBeInTheDocument();
    });

    it('con tienda y un mensaje que muestra el código, solo recuerda cómo mostrarlo', () => {
        render(
            <MemoryRouter>
                <CouponFields
                    draft={couponDraft(rules)}
                    onChange={() => undefined}
                    options={options(true)}
                    variants={[{ key: 'A', template_id: 'tpl_A', weight: 1 }]}
                    currency="COP"
                    workspaceId="ws_1"
                    canManage
                />
            </MemoryRouter>,
        );
        expect(screen.queryByText(/necesitas tu tienda/)).not.toBeInTheDocument();
        expect(screen.queryByText(/no muestra el código del cupón/)).not.toBeInTheDocument();
        expect(screen.getByText(/la variable \{\{ cupon\.codigo \}\}/)).toBeInTheDocument();
    });
});

describe('la revisión, el aviso y el informe', () => {
    it('la revisión dice por qué no se aprueba y lleva a la tienda o a las plantillas', () => {
        const { rerender } = render(
            <MemoryRouter>
                <CouponIssues issues={[{ code: 'no_site', message: 'No hay una tienda conectada que cree los cupones.', variants: [] }]} workspaceId="ws_1" />
            </MemoryRouter>,
        );
        expect(screen.getByText('Esta campaña no se puede aprobar con su cupón')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Revisar la tienda' })).toHaveAttribute('href', '/w/ws_1/sitios');
        rerender(
            <MemoryRouter>
                <CouponIssues issues={[{ code: 'no_code', message: 'El mensaje no muestra el código del cupón.', variants: ['A'] }]} workspaceId="ws_1" />
            </MemoryRouter>,
        );
        expect(screen.getByRole('link', { name: 'Ver las plantillas' })).toHaveAttribute('href', '/w/ws_1/plantillas');
        rerender(
            <MemoryRouter>
                <CouponIssues issues={[]} workspaceId="ws_1" />
            </MemoryRouter>,
        );
        expect(screen.queryByText('Esta campaña no se puede aprobar con su cupón')).not.toBeInTheDocument();
    });

    it('si la tienda falla: espera unos minutos o queda pausada por las fallas seguidas', () => {
        const now = new Date('2026-11-23T14:00:00Z');
        const waiting = { status: 'sending' as const, coupon_state: { failures: 1, paused_until: '2026-11-23T14:05:00+00:00' } };
        expect(couponPause(waiting, now)?.kind).toBe('waiting');
        expect(couponPause(waiting, new Date('2026-11-23T14:06:00Z'))).toBeNull();
        expect(
            couponPause(
                { status: 'paused', coupon_state: { failures: 5, paused_until: '2026-11-23T15:00:00+00:00', paused_at: '2026-11-23T14:00:00+00:00' } },
                now,
            )?.kind,
        ).toBe('paused');
        // Pausada a mano (sin `paused_at`), no es por la tienda.
        expect(couponPause({ status: 'paused', coupon_state: { failures: 2, paused_until: '2026-11-23T14:15:00+00:00' } }, now)).toBeNull();
        expect(couponPause({ status: 'sending', coupon_state: null }, now)).toBeNull();

        const campaign = {
            status: 'paused',
            coupon_state: { failures: 5, paused_until: '2099-01-01T00:00:00+00:00', paused_at: '2026-11-23T14:00:00+00:00' },
        } as CampaignDetail;
        render(
            <MemoryRouter>
                <CouponPauseNotice campaign={campaign} workspaceId="ws_1" locale="es-CO" timezone="America/Bogota" />
            </MemoryRouter>,
        );
        expect(screen.getByText('Pausamos la campaña: tu tienda no creó los cupones')).toBeInTheDocument();
        expect(screen.getByText(/Falló 5 veces seguidas/)).toBeInTheDocument();
    });

    it('el informe dice cuántos cupones se crearon y cuántos se usaron; sin cupón, nada', () => {
        const report = { coupons: { issued: 1200, redeemed: 87 } } as CampaignReport;
        const { rerender } = render(<CouponResults report={report} locale="es-CO" />);
        expect(screen.getByText('1.200 cupones creados · 87 usados')).toBeInTheDocument();
        rerender(<CouponResults report={{ coupons: null } as unknown as CampaignReport} locale="es-CO" />);
        expect(screen.queryByText(/cupones creados/)).not.toBeInTheDocument();
        expect(t('campaigns.reasons.coupon_failed')).toBe('La tienda no creó su cupón');
    });
});
