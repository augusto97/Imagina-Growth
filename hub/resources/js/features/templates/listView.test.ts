import { describe, expect, it } from 'vitest';
import { templatesView, waGroup, waGroupCounts } from './listView';

describe('lista de plantillas (0.61.0)', () => {
    it('cuadrícula por defecto y lista con ?vista=lista', () => {
        expect(templatesView(null)).toBe('grid');
        expect(templatesView('lista')).toBe('list');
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
        expect(waGroupCounts(['approved', 'pending', 'submit', 'connect', null, 'disabled'])).toEqual({ approved: 1, pending: 1, problem: 1, draft: 2 });
    });
});
