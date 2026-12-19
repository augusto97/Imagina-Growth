import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/audiences.json';
import { deleteConfirmKey } from './api';

describe('Audiencias: borrar (0.69.9)', () => {
    it('en Meta avisa que también se borra allá; en las demás, que sigue en la plataforma', () => {
        expect(deleteConfirmKey('meta')).toBe('audiences.table.deleteConfirmMeta');
        expect(deleteConfirmKey('google')).toBe('audiences.table.deleteConfirm');
        expect(deleteConfirmKey(null)).toBe('audiences.table.deleteConfirm');
    });

    it('los textos existen', () => {
        expect(texts.audiences.table.deleteConfirmMeta).toContain('{{name}}');
        expect(texts.audiences.table.deletePlatformFailed).toContain('Meta');
    });
});
