import { describe, expect, it } from 'vitest';
import { safeNext } from './forms';

describe('safeNext', () => {
    it('solo acepta rutas internas', () => {
        expect(safeNext('/connect?site=https%3A%2F%2Ftienda.co')).toBe('/connect?site=https%3A%2F%2Ftienda.co');
        expect(safeNext('https://evil.co')).toBe('/');
        expect(safeNext('//evil.co/x')).toBe('/');
        expect(safeNext(null, '/onboarding')).toBe('/onboarding');
    });

    it('rechaza las variantes que el navegador lee como otro sitio (0.67.0, E8)', () => {
        for (const evil of ['/\\evil.com', '/\\/evil.com', '/%5Cevil.com', '/%5cevil.com', '/%2F%2Fevil.com', '/%2fevil.com/..%2f', '/\tevil.com', '/\n/evil.com', '/\u0000/evil.com', '/%E0%A4%A']) {
            expect(safeNext(evil)).toBe('/');
        }
        // Las rutas de la app siguen pasando, con su consulta y su ancla.
        expect(safeNext('/w/ws_1/conversaciones?estado=abiertas#c_9')).toBe('/w/ws_1/conversaciones?estado=abiertas#c_9');
        expect(safeNext('/conectar-mcp?client=abc&redirect=https%3A%2F%2Fclaude.ai%2Fcb')).toBe('/conectar-mcp?client=abc&redirect=https%3A%2F%2Fclaude.ai%2Fcb');
    });
});
