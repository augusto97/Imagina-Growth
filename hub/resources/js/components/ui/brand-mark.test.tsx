import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { type Brand, BrandGlyph, BrandMark } from './brand-mark';
import { type Service, ServiceGlyph, ServiceMark } from './service-mark';

const BRANDS: Brand[] = ['meta', 'facebook', 'instagram', 'messenger', 'whatsapp', 'google', 'tiktok', 'linkedin'];

const SERVICES: Service[] = [
    'mercado_pago',
    'paypal',
    'claude',
    'gemini',
    'openrouter',
    'google_calendar',
    'google_drive',
    'google_sheets',
    'microsoft',
    'hetzner',
    'wordpress',
    'woocommerce',
];

afterEach(cleanup);

describe('logos de las plataformas', () => {
    it('cada una tiene su dibujo y no se lee en voz alta: el nombre va escrito al lado', () => {
        for (const brand of BRANDS) {
            const { container, unmount } = render(<BrandMark brand={brand} />);
            expect(container.querySelectorAll('svg path, svg rect').length, brand).toBeGreaterThan(0);
            expect(container.firstElementChild, brand).toHaveAttribute('aria-hidden', 'true');
            expect(container.textContent, brand).toBe('');
            unmount();
        }
    });

    it('dos veces en la misma pantalla no comparten el degradado', () => {
        const { container } = render(
            <>
                <BrandGlyph brand="instagram" />
                <BrandGlyph brand="instagram" />
            </>,
        );
        const ids = [...container.querySelectorAll('linearGradient')].map((g) => g.id);
        expect(new Set(ids).size).toBe(2);
        for (const id of ids) {
            expect(container.querySelector(`[fill="url(#${id})"]`)).not.toBeNull();
        }
    });

    it('los servicios que se conectan, igual', () => {
        for (const service of SERVICES) {
            const { container, unmount } = render(<ServiceMark service={service} />);
            expect(container.querySelectorAll('svg path, svg rect').length, service).toBeGreaterThan(0);
            expect(container.firstElementChild, service).toHaveAttribute('aria-hidden', 'true');
            unmount();
        }
        const { container } = render(<ServiceGlyph service="google_drive" />);
        expect(new Set([...container.querySelectorAll('path')].map((p) => p.getAttribute('fill'))).size).toBe(3);
    });
});
