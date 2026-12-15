import { afterEach, describe, expect, it } from 'vitest';
import { accountsNoticeKey, dismissNotice, noticeDismissed, panelColumnShown, useInboxLayout } from './inboxLayout';
import type { InboxAccount } from './types';

const account = (id: string, status: string) => ({ id, status }) as unknown as InboxAccount;

afterEach(() => {
    sessionStorage.clear();
    useInboxLayout.setState({ panel: null });
});

describe('el perfil como columna (0.59.0)', () => {
    it('sin preferencia: abierto desde 1440 px y cerrado por debajo', () => {
        expect(panelColumnShown({ wide: true, roomy: true, pref: null, hasChat: true })).toBe(true);
        expect(panelColumnShown({ wide: true, roomy: false, pref: null, hasChat: true })).toBe(false);
    });

    it('lo que eligió la persona manda en cualquier ancho de escritorio', () => {
        expect(panelColumnShown({ wide: true, roomy: false, pref: true, hasChat: true })).toBe(true);
        expect(panelColumnShown({ wide: true, roomy: true, pref: false, hasChat: true })).toBe(false);
    });

    it('nunca como columna sin chat elegido ni por debajo de 1280 px (allí es una hoja)', () => {
        expect(panelColumnShown({ wide: true, roomy: true, pref: true, hasChat: false })).toBe(false);
        expect(panelColumnShown({ wide: false, roomy: false, pref: true, hasChat: true })).toBe(false);
    });

    it('la preferencia se guarda en el navegador', () => {
        useInboxLayout.getState().setPanel(false);
        expect(useInboxLayout.getState().panel).toBe(false);
        const saved = JSON.parse(localStorage.getItem('igr-inbox-layout') ?? '{}') as { state?: unknown };
        expect(saved.state).toEqual({ panel: false });
    });
});

describe('avisos de las cuentas que se descartan', () => {
    it('la firma no depende del orden y cambia si otra cuenta falla', () => {
        const a = accountsNoticeKey('ws_1', [account('wa_1', 'disconnected'), account('wa_2', 'error')]);
        expect(accountsNoticeKey('ws_1', [account('wa_2', 'error'), account('wa_1', 'disconnected')])).toBe(a);
        expect(accountsNoticeKey('ws_1', [account('wa_1', 'disconnected')])).not.toBe(a);
        expect(accountsNoticeKey('ws_2', [account('wa_1', 'disconnected'), account('wa_2', 'error')])).not.toBe(a);
    });

    it('descartado queda oculto en esta sesión hasta que cambie la firma', () => {
        const key = accountsNoticeKey('ws_1', [account('wa_1', 'disconnected')]);
        expect(noticeDismissed(key)).toBe(false);
        dismissNotice(key);
        expect(noticeDismissed(key)).toBe(true);
        expect(noticeDismissed(accountsNoticeKey('ws_1', [account('wa_1', 'error')]))).toBe(false);
    });
});
