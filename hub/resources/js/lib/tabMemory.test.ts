import { afterEach, describe, expect, it, vi } from 'vitest';

/** Otra carga de la página: el módulo empieza de cero y solo queda lo que guardó el navegador. */
async function reload() {
    vi.resetModules();
    return { ...(await import('./tabMemory')), ...(await import('@/features/inbox/lib')) };
}

afterEach(() => {
    window.sessionStorage.clear();
    vi.restoreAllMocks();
});

describe('lo que se estaba escribiendo sobrevive a una recarga', () => {
    it('los borradores del chat vuelven con su texto y su modo', async () => {
        const before = await reload();
        before.claimTab('usr_1');
        before.keepDraft('cnv_1', 'Hola, ¿te sirve la talla M?', 'customer');
        before.keepDraft('cnv_2', 'No le den más descuento', 'note');

        const after = await reload();
        after.claimTab('usr_1');
        expect(after.draftFor('cnv_1')).toEqual({ text: 'Hola, ¿te sirve la talla M?', mode: 'customer' });
        expect(after.draftFor('cnv_2')).toEqual({ text: 'No le den más descuento', mode: 'note' });
        after.keepDraft('cnv_1', '', 'customer');
        expect((await reload()).draftFor('cnv_1')).toEqual({ text: '', mode: 'customer' });
    });

    it('otra persona en la misma pestaña no los ve, ni quedan al cerrar sesión', async () => {
        const mine = await reload();
        mine.claimTab('usr_1');
        mine.keepDraft('cnv_1', 'Para la señora Marta', 'note');
        mine.claimTab('usr_2');
        expect(mine.draftFor('cnv_1').text).toBe('');
        expect(JSON.stringify(window.sessionStorage)).not.toContain('Marta');

        mine.keepDraft('cnv_1', 'Otra nota', 'note');
        mine.forgetTab();
        expect(mine.draftFor('cnv_1').text).toBe('');
        expect(window.sessionStorage.length).toBe(0);
    });

    it('guarda los 30 últimos y sigue funcionando si el navegador no deja guardar', async () => {
        const tab = await reload();
        for (let i = 1; i <= 32; i++) tab.keepDraft(`cnv_${i}`, `texto ${i}`, 'customer');
        expect(tab.draftFor('cnv_2').text).toBe('');
        expect(tab.draftFor('cnv_3').text).toBe('texto 3');
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new DOMException('lleno', 'QuotaExceededError');
        });
        tab.keepDraft('cnv_40', 'sigue en memoria', 'customer');
        expect(tab.draftFor('cnv_40').text).toBe('sigue en memoria');
    });

    it('algo guardado a medias no rompe la bandeja', async () => {
        window.sessionStorage.setItem('igr:memo:chat-drafts', '{"cnv_1":');
        expect((await reload()).draftFor('cnv_1')).toEqual({ text: '', mode: 'customer' });
    });
});
