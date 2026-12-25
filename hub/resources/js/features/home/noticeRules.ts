import type { ConnectionAlert } from '@/features/connections/api';
import { isUrgent } from '@/features/connections/alerts';
import type { HealthNotice, Home, HomeAlert } from './types';

/** Lo que ya frena el negocio va arriba del Inicio (`urgent`); lo que está por pasar o va con retraso, al final (`soon`). */
export type NoticeLevel = 'urgent' | 'soon';

/** Un aviso del Inicio: lo que frena las ventas, un sitio que no está al día o una conexión caída o por vencer. */
export type HomeNotice = { kind: 'home'; alert: HomeAlert } | { kind: 'connection'; alert: ConnectionAlert } | { kind: 'site'; notice: HealthNotice };

/**
 * Qué avisos van en cada lugar, cada cosa una sola vez: la clave de IA que dejó de servir se dice con lo que frena al agente, y
 * del WhatsApp caído habla la conexión, que sabe qué número es y por qué.
 */
export function noticesFor(level: NoticeLevel, home: Pick<Home, 'alerts' | 'health'>, connections: ConnectionAlert[]): HomeNotice[] {
    const urgent = level === 'urgent';
    const aiSaid = home.alerts.some((alert) => alert.key === 'ai_own_error');
    const whatsappSaid = connections.some((c) => c.subject === 'whatsapp' && isUrgent(c));
    // Con otro asistente contestando el número (0.87.0) nada se cayó, pero tu agente ya no atiende; y si dejaron de llegar los correos (0.96.0),
    // hay clientes escribiendo que nadie ve: van arriba, en amarillo.
    const now = (c: ConnectionAlert) => isUrgent(c) || c.state === 'other_assistant' || c.state === 'mail_quiet';
    return [
        ...(urgent ? home.alerts.filter((alert) => !(alert.key === 'whatsapp_down' && whatsappSaid)).map((alert): HomeNotice => ({ kind: 'home', alert })) : []),
        ...connections.filter((c) => !(aiSaid && c.kind === 'ai') && now(c) === urgent).map((alert): HomeNotice => ({ kind: 'connection', alert })),
        ...home.health.filter((site) => (site.state === 'no_data') === urgent).map((notice): HomeNotice => ({ kind: 'site', notice })),
    ];
}

/** Cuántos se ven de entrada; el resto, con un botón (nunca para esconder uno solo). */
export const NOTICES_SHOWN = 3;

export function visibleNotices(notices: HomeNotice[], all: boolean): HomeNotice[] {
    return all || notices.length <= NOTICES_SHOWN + 1 ? notices : notices.slice(0, NOTICES_SHOWN);
}
