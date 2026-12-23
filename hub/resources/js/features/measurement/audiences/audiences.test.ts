import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/audiences.json';
import { deleteHelpKey, matchKey } from './api';

const table: Record<string, string> = texts.audiences.table;

describe('Audiencias: borrar (0.69.9)', () => {
    it('en las tres plataformas avisa que también se borra allá (0.80.0); sin cuenta de anuncios, que sigue en la plataforma', () => {
        for (const platform of ['meta', 'google', 'tiktok'] as const) {
            expect(deleteHelpKey({ platform, platform_audience_id: '1' })).toBe('audiences.table.deleteHelpPlatform');
        }
        expect(deleteHelpKey({ platform: 'google', platform_audience_id: null })).toBe('audiences.table.deleteHelpNew');
        expect(deleteHelpKey({ platform: null, platform_audience_id: '1' })).toBe('audiences.table.deleteHelp');
    });

    it('los textos existen y nombran la audiencia y la plataforma', () => {
        expect(table.deleteTitle).toContain('{{name}}');
        for (const key of ['deleteHelp', 'deleteHelpNew', 'deleteHelpPlatform']) expect(table[key]).toBeTruthy();
        expect(table.deleteHelpPlatform).toContain('{{platform}}');
        expect(table.deletePlatformFailed).toContain('{{platform}}');
    });
});

describe('Audiencias: a cuántas personas reconoció Google (0.80.0)', () => {
    it('dice el porcentaje cuando Google lo da y no muestra un 0 % mientras lo cuenta', () => {
        const a = { match_supported: true, match_rate: 25, last_synced_at: '2026-12-22T10:00:00Z' };
        expect(matchKey(a)).toBe('match');
        expect(matchKey({ ...a, match_rate: 0 })).toBe('matchPending');
        expect(matchKey({ ...a, match_rate: null })).toBe('matchPending');
        expect(matchKey({ ...a, last_synced_at: null })).toBeNull();
        expect(matchKey({ ...a, match_supported: false, match_rate: null })).toBeNull();
        expect(table.match).toContain('{{rate}}');
        expect(table.matchPending).toBeTruthy();
    });
});
