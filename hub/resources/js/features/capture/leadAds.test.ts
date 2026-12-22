import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/capture.json';
import { answerQuestions, linkedinAccountsToAdd, linkedinDefaultAccount, linkedinSyncLine, recoverLine } from './leadAds';

const A = 'urn:li:sponsoredAccount:1';
const B = 'urn:li:sponsoredAccount:2';
const C = 'urn:li:sponsoredAccount:3';
const adAccounts = [
    { urn: A, name: 'Tienda Ads' },
    { urn: B, name: 'Marca' },
    { urn: C, name: 'Pruebas' },
];

describe('Leads de LinkedIn: cuentas por prender y última revisión (0.66.0)', () => {
    it('solo ofrece las cuentas que todavía no reciben leads', () => {
        expect(linkedinAccountsToAdd({ ad_accounts: adAccounts, accounts: [] }).map((a) => a.urn)).toEqual([A, B, C]);
        expect(linkedinAccountsToAdd({ ad_accounts: adAccounts, accounts: [{ ad_account: A }, { ad_account: null }] as never }).map((a) => a.urn)).toEqual([B, C]);
    });

    it('propone la cuenta elegida en la conexión si está libre; si no, la primera libre', () => {
        expect(linkedinDefaultAccount({ ad_accounts: adAccounts, accounts: [], ad_account: B })).toBe(B);
        expect(linkedinDefaultAccount({ ad_accounts: adAccounts, accounts: [{ ad_account: B }] as never, ad_account: B })).toBe(A);
        expect(linkedinDefaultAccount({ ad_accounts: [], accounts: [], ad_account: null })).toBe('');
    });

    it('la revisión en palabras: el error primero, luego cuándo, o que todavía no', () => {
        expect(linkedinSyncLine({ sync_error: 'LinkedIn no dejó leer los formularios.', last_sync_at: '2026-12-17T10:00:00Z' })).toEqual({ key: 'syncError', error: 'LinkedIn no dejó leer los formularios.' });
        expect(linkedinSyncLine({ sync_error: null, last_sync_at: '2026-12-17T10:00:00Z' })).toEqual({ key: 'syncedAt', at: '2026-12-17T10:00:00Z' });
        expect(linkedinSyncLine({ sync_error: null, last_sync_at: null })).toEqual({ key: 'notSynced' });
    });

    it('cada línea tiene su texto (el error ya viene en palabras del hub)', () => {
        const linkedin = (texts as unknown as { capture: { ads: { linkedin: Record<string, unknown> } } }).capture.ads.linkedin;
        for (const key of ['syncedAt', 'notSynced', 'webhookOn', 'webhookOff']) expect(linkedin, key).toHaveProperty(key);
    });
});

describe('Qué respuestas de un anuncio se guardan (0.75.0)', () => {
    it('los datos de contacto siempre van al perfil: solo se elige sobre las demás preguntas', () => {
        const q = (key: string, label: string) => ({ key, label, type: null });
        expect(answerQuestions({ questions: [q('full_name', 'Nombre'), q('phone_number', 'Teléfono'), q('presupuesto', '¿Cuál es tu presupuesto?')] })).toEqual([
            { key: 'presupuesto', label: '¿Cuál es tu presupuesto?' },
        ]);
    });
});

describe('Traer los que faltan (0.80.0)', () => {
    const state = { status: 'done' as const, found: 0, more: false, message: null, at: '2026-12-22T10:00:00Z' };

    it('dice cómo va, cuántos encontró, si no falta nadie y si quedaron más', () => {
        expect(recoverLine(null)).toBeNull();
        expect(recoverLine({ ...state, status: 'running' })?.key).toBe('capture.ads.recover.running');
        expect(recoverLine(state)?.key).toBe('capture.ads.recover.none');
        expect(recoverLine({ ...state, found: 3, more: true })).toEqual({ key: 'capture.ads.recover.found', count: 3, more: true, tone: 'info' });
        expect(recoverLine({ ...state, status: 'error', message: 'Meta no deja leer' })?.tone).toBe('error');
    });

    it('cada línea tiene su texto', () => {
        const recover = (texts as unknown as { capture: { ads: { recover: Record<string, string> } } }).capture.ads.recover;
        for (const key of ['running', 'none', 'found_one', 'found_other', 'failed', 'more']) expect(recover, key).toHaveProperty(key);
    });
});
