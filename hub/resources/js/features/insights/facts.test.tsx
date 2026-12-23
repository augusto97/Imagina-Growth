import { cleanup, render, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { FactList, daysLeft, useFactFormatter } from './facts';

/* «Los datos» de una recomendación: cada cifra con su nombre y su formato, y nada en clave de programación (R9). */

const workspace = { id: 'ws_1', name: 'Tienda', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
const me = { user: { id: 'usr_1' } } as unknown as Me;

function Facts({ facts }: { facts: Record<string, unknown> }) {
    return <FactList facts={facts} format={useFactFormatter()} />;
}

const show = (facts: Record<string, unknown>) =>
    render(
        <WorkspaceContext.Provider value={{ workspace, me }}>
            <Facts facts={facts} />
        </WorkspaceContext.Provider>,
    );

/** El valor que acompaña a un nombre. */
const valueOf = (label: string) => screen.getByText(label).nextElementSibling?.textContent.replace(/\u00a0/g, ' ');

afterEach(() => cleanup());

describe('los datos de una recomendación', () => {
    it('lo que no tiene nombre no se muestra', () => {
        const { container } = show({ template_key: 'gal_promotion', audience: 'all_contacts', site_id: 'st_1', moment_name: 'Navidad', recent: { p_value: 0.01, rate: 0.12 }, products: [{ product_id: '7', sku_interno: 'X', name: 'Café', price: 32000 }] });
        expect(container.textContent).not.toMatch(/template_key|gal_promotion|audience|all_contacts|st_1|p_value|sku_interno|product_id/);
        expect(valueOf('Fecha especial')).toBe('Navidad');
        const table = within(screen.getByRole('table'));
        expect(table.getAllByRole('columnheader').map((c) => c.textContent)).toEqual(['Producto', 'Precio']);
        expect(table.getAllByRole('cell').map((c) => c.textContent.replace(/\u00a0/g, ' '))).toEqual(['Café', '$32.000']);
    });

    it('la plata, los porcentajes, las fechas y los segundos salen como se leen', () => {
        show({
            avg_won_value: 1850000,
            avg_cart: 92000,
            average_ltv_180: 240000,
            discount_share_of_revenue: 0.124,
            increase: 0.18,
            bounce_limit: 0.02,
            date: '2026-12-24',
            lcp_ms: 4230,
            leads_7d: 1579,
            wc_total: '1250000.00',
            status: 'on-hold',
        });
        expect(valueOf('Valor promedio de un cliente ganado')).toBe('$1.850.000');
        expect(valueOf('Carrito promedio')).toBe('$92.000');
        expect(valueOf('Valor promedio a 180 días')).toBe('$240.000');
        expect(valueOf('Descuento sobre ventas')).toBe('12,4%');
        expect(valueOf('Aumento')).toBe('18%');
        expect(valueOf('Límite de rebotes')).toBe('2%');
        expect(valueOf('Fecha')).toMatch(/^24 de dic\.? de 2026$|^24 dic 2026$/);
        expect(valueOf('Tarda en cargar')).toBe('4,2 segundos');
        expect(valueOf('Posibles clientes en 7 días')).toBe('1.579');
        expect(valueOf('Total en WooCommerce')).toBe('$1.250.000');
        expect(valueOf('Estado')).toBe('En espera');
    });

    it('los días que faltan se cuentan hoy, en la zona del negocio (R13)', () => {
        const christmas = { detector: 'commercial_moment', facts: { date: '2026-12-24' } };
        expect(daysLeft(christmas, 'America/Bogota', new Date('2026-12-21T15:00:00Z'))).toBe(3);
        // Las 9 de la noche del 21 en Bogotá ya son el 22 en UTC.
        expect(daysLeft(christmas, 'America/Bogota', new Date('2026-12-22T02:00:00Z'))).toBe(3);
        expect(daysLeft(christmas, 'America/Bogota', new Date('2026-12-23T15:00:00Z'))).toBe(1);
        expect(daysLeft(christmas, 'America/Bogota', new Date('2026-12-24T15:00:00Z'))).toBeNull();
        expect(daysLeft({ detector: 'conversion_drop', facts: { date: '2026-12-24' } }, 'America/Bogota', new Date('2026-12-21T15:00:00Z'))).toBeNull();
    });
});
