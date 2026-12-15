import { describe, expect, it } from 'vitest';
import { missingPath, suggestPages, type PageCandidate } from './notFound';

const pages: PageCandidate[] = [
    { key: 'inbox', label: 'Bandeja', to: 'bandeja', keywords: 'bandeja chat whatsapp' },
    { key: 'billing', label: 'Plan y facturación', to: 'facturacion' },
    { key: 'contacts', label: 'Personas', to: 'contactos', keywords: 'contactos clientes compradores' },
    { key: 'capturePages', label: 'Páginas de captura', to: 'paginas-de-captura', keywords: 'landing formulario qr' },
    { key: 'conversations', label: 'Conversaciones', to: 'conversaciones' },
    { key: 'consent', label: 'Privacidad y consentimiento', to: 'consentimiento' },
    { key: 'measurement', label: 'Anuncios y conversiones', to: 'medicion' },
];

describe('«¿Buscabas esto?» de la página 404 (0.59.0)', () => {
    it('toma lo que va después del espacio de trabajo, sin la consulta', () => {
        expect(missingPath('/w/ws_1/facturas?x=1')).toBe('facturas');
        expect(missingPath('/w/ws_1/en-el-sitio/cotizadorr/')).toBe('en-el-sitio/cotizadorr');
        expect(missingPath('/algo')).toBe('algo');
        expect(missingPath('/w/ws_1')).toBe('');
    });

    it('sugiere las pantallas parecidas: la raíz, el plural o las palabras de antes', () => {
        expect(suggestPages('/w/ws_1/facturas', pages).map((p) => p.key)).toEqual(['billing']);
        expect(suggestPages('/w/ws_1/conversacion', pages)[0]?.key).toBe('conversations');
        expect(suggestPages('/w/ws_1/contacto', pages)[0]?.key).toBe('contacts');
        expect(suggestPages('/w/ws_1/clientes', pages)[0]?.key).toBe('contacts');
        expect(suggestPages('/w/ws_1/consentimientos', pages)[0]?.key).toBe('consent');
    });

    it('no sugiere por letras sueltas ni con nada que buscar', () => {
        expect(suggestPages('/w/ws_1/xyz', pages)).toEqual([]);
        // Comparten el comienzo, pero no son la misma palabra.
        expect(suggestPages('/w/ws_1/conversacion', pages).map((p) => p.key)).toEqual(['conversations']);
        expect(suggestPages('/w/ws_1/factur', pages).map((p) => p.key)).not.toContain('capturePages');
        expect(suggestPages('/w/ws_1', pages)).toEqual([]);
        expect(suggestPages('/w/ws_1/a', pages)).toEqual([]);
    });

    it('como mucho tres', () => {
        const many = Array.from({ length: 6 }, (_, i) => ({ key: `c${i}`, label: `Contactos ${i}`, to: `contactos-${i}` }));
        expect(suggestPages('/w/ws_1/contactos', many)).toHaveLength(3);
    });
});
