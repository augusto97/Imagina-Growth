import { describe, expect, it } from 'vitest';
import type { ConnectionAlert } from '@/features/connections/api';
import { noticesFor, NOTICES_SHOWN, visibleNotices, type HomeNotice } from './noticeRules';
import type { HealthNotice, Home } from './types';

const connection = (patch: Partial<ConnectionAlert>): ConnectionAlert =>
    ({ kind: 'channel', id: 'ch_1', provider: 'meta_whatsapp', subject: 'whatsapp', state: 'disconnected', name: null, expires_at: null, message: null, ...patch });
const site = (id: string, state: HealthNotice['state']): HealthNotice => ({ site_id: id, host: `${id}.co`, state, causes: [] });
const home = (alerts: Home['alerts'], health: HealthNotice[] = []): Pick<Home, 'alerts' | 'health'> => ({ alerts, health });
const names = (list: HomeNotice[]) => list.map((n) => (n.kind === 'home' ? n.alert.key : n.kind === 'connection' ? n.alert.id : n.notice.site_id));

describe('los avisos del Inicio (0.84.0)', () => {
    it('arriba lo que ya frena el negocio y al final lo que está por pasar', () => {
        const data = home([{ key: 'templates_rejected', to: 'plantillas', count: 2 }], [site('caido', 'no_data'), site('lento', 'lagging')]);
        const connections = [connection({ id: 'ch_ig', subject: 'instagram' }), connection({ kind: 'connection', id: 'con_g', provider: 'google', subject: 'workspace', state: 'expires_7d' })];
        expect(names(noticesFor('urgent', data, connections))).toEqual(['templates_rejected', 'ch_ig', 'caido']);
        expect(names(noticesFor('soon', data, connections))).toEqual(['con_g', 'lento']);
    });

    it('cada cosa se dice una vez: el número caído lo explica la conexión y la clave de IA, lo que frena al agente', () => {
        const down = home([{ key: 'whatsapp_down', to: 'canales' }]);
        expect(names(noticesFor('urgent', down, []))).toEqual(['whatsapp_down']);
        expect(names(noticesFor('urgent', down, [connection({})]))).toEqual(['ch_1']);
        // Otro canal caído no calla al WhatsApp.
        expect(names(noticesFor('urgent', down, [connection({ id: 'ch_ig', subject: 'instagram' })]))).toEqual(['whatsapp_down', 'ch_ig']);

        const key = connection({ kind: 'ai', id: 'ai_key', provider: 'anthropic', subject: 'ai', state: 'invalid' } as unknown as Partial<ConnectionAlert>);
        expect(names(noticesFor('urgent', home([{ key: 'ai_own_error', to: 'ia' }]), [key]))).toEqual(['ai_own_error']);
        expect([...names(noticesFor('urgent', home([]), [key])), ...names(noticesFor('soon', home([]), [key]))]).toEqual(['ai_key']);
    });

    it('otro asistente contestando tu número va arriba (0.87.0): tu agente ya no atiende esos chats, aunque nada se cayó', () => {
        const other = connection({ id: 'ch_wa', state: 'other_assistant' });
        expect(names(noticesFor('urgent', home([]), [connection({ state: 'expires_7d', id: 'con_g' }), other]))).toEqual(['ch_wa']);
        expect(names(noticesFor('soon', home([]), [other]))).toEqual([]);
        // No es una caída: no calla el aviso del número caído.
        expect(names(noticesFor('urgent', home([{ key: 'whatsapp_down', to: 'canales' }]), [other]))).toEqual(['whatsapp_down', 'ch_wa']);
    });

    it('una dirección a la que dejaron de llegarle correos va arriba (0.96.0): hay clientes escribiendo que nadie ve', () => {
        const quiet = connection({ id: 'cha_mail', provider: 'mailbox', subject: 'email', state: 'mail_quiet' });
        expect(names(noticesFor('urgent', home([]), [connection({ state: 'expires_7d', id: 'con_g' }), quiet]))).toEqual(['cha_mail']);
        expect(names(noticesFor('soon', home([]), [quiet]))).toEqual([]);
    });

    it('con muchos se ven los primeros; nunca se esconde uno solo', () => {
        const many = (n: number) => Array.from({ length: n }, (_, i): HomeNotice => ({ kind: 'site', notice: site(`s${i}`, 'no_data') }));
        expect(visibleNotices(many(NOTICES_SHOWN + 1), false)).toHaveLength(NOTICES_SHOWN + 1);
        expect(visibleNotices(many(NOTICES_SHOWN + 2), false)).toHaveLength(NOTICES_SHOWN);
        expect(visibleNotices(many(NOTICES_SHOWN + 2), true)).toHaveLength(NOTICES_SHOWN + 2);
    });
});
