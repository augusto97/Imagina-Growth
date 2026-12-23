import { describe, expect, it } from 'vitest';
import type { TemplateSummary } from './api';
import { filterOptions, matches, templatesView, waGroup } from './listView';

const tpl = (over: Partial<TemplateSummary>) => ({ channel: 'whatsapp', status: 'draft', wa_status: 'APPROVED', library_key: 'wa_x', excerpt: 'Hola', ...over }) as TemplateSummary;
const wa = { connected: true, textOnly: false };

describe('lista de plantillas', () => {
    it('cuadrícula en una pantalla grande, lista en el celular, y lo que diga la dirección', () => {
        expect(templatesView(null)).toBe('grid');
        expect(templatesView(null, true)).toBe('list');
        expect(templatesView('lista')).toBe('list');
        expect(templatesView('cuadricula', true)).toBe('grid');
        expect(templatesView('otra')).toBe('grid');
    });

    it('agrupa la aprobación de Meta', () => {
        expect(waGroup('approved')).toBe('approved');
        expect(waGroup('text_only')).toBe('approved');
        expect(waGroup('pending')).toBe('pending');
        expect(waGroup('rejected')).toBe('problem');
        expect(waGroup('paused')).toBe('problem');
        expect(waGroup('submit')).toBe('draft');
        expect(waGroup('connect')).toBe('draft');
        expect(waGroup(null)).toBeNull();
    });

    it('ofrece solo los filtros que dejan ver algo distinto', () => {
        const all = [tpl({}), tpl({ wa_status: 'PENDING' }), tpl({ channel: 'email', wa_status: null, library_key: null })];
        expect(filterOptions(all, 'all', wa)).toEqual([
            { value: 'all', count: 3 },
            { value: 'whatsapp', count: 2 },
            { value: 'email', count: 1 },
            { value: 'pending', count: 1 },
        ]);
        // Todas son de WhatsApp: el filtro del canal no dice nada, y el elegido se queda aunque ya no tenga ninguna.
        expect(filterOptions([tpl({})], 'problem', wa)).toEqual([
            { value: 'all', count: 1 },
            { value: 'problem', count: 0 },
        ]);
        // Una archivada no espera nada de Meta.
        expect(matches(tpl({ status: 'archived', wa_status: 'PENDING' }), 'pending', wa)).toBe(false);
    });
});
