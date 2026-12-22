import type { TFunction } from 'i18next';
import { AI_SETTINGS_PATH } from '@/features/agent/aiUnavailable';
import { formatDate } from '@/lib/format';
import type { ConnectionAlert, RedirectProvider } from './api';

/* Textos y acción del aviso de conexiones por vencer o caídas (lote 4; hub: ConnectionAlerts). */

/** Qué hace «Reconectar»: abrir el consentimiento del proveedor o llevar a la pantalla donde se vuelve a conectar. */
export type ReconnectAction = { kind: 'oauth'; provider: RedirectProvider } | { kind: 'link'; path: string };

/** Los que se vuelven a conectar en la página del proveedor. */
const REDIRECT: readonly RedirectProvider[] = ['meta', 'google', 'tiktok', 'linkedin'];

export function reconnectAction(alert: ConnectionAlert): ReconnectAction {
    if (alert.subject === 'calendar') {
        return { kind: 'link', path: 'agenda?pestana=personas' };
    }
    if (alert.kind === 'ai') {
        return { kind: 'link', path: AI_SETTINGS_PATH };
    }
    // Con problemas o restringido (0.77.0): a la tarjeta del canal, que tiene el botón que lo arregla.
    if (isChannelTrouble(alert)) {
        return { kind: 'link', path: `conexiones?tarjeta=${alert.subject}` };
    }
    const provider = REDIRECT.find((p) => p === alert.provider);
    if (alert.kind === 'connection' && provider) {
        return { kind: 'oauth', provider };
    }
    // WhatsApp se vuelve a conectar con la ventana de Meta (Embedded Signup); Messenger e Instagram, eligiendo la página.
    return { kind: 'link', path: 'conexiones' };
}

/** El canal sigue conectado, pero no está enviando o Meta lo restringió (0.77.0). */
export function isChannelTrouble(alert: ConnectionAlert): boolean {
    return alert.state === 'problem' || alert.state === 'restricted';
}

/** Lo urgente (vencido o desconectado) va en rojo; lo que está por vencer, en amarillo. */
export function isUrgent(alert: ConnectionAlert): boolean {
    return alert.state === 'expired' || alert.state === 'disconnected' || alert.state === 'ai_key' || isChannelTrouble(alert);
}

function providerName(t: TFunction, alert: ConnectionAlert): string {
    if (alert.subject === 'calendar') {
        return t(alert.provider === 'microsoft' ? 'connections.alerts.calendarMicrosoft' : 'connections.alerts.calendar');
    }
    if (alert.kind === 'ai') {
        return alert.name ?? alert.provider;
    }
    if (alert.kind === 'channel') {
        return t(`connections.usedBy.${alert.subject}`, { defaultValue: alert.subject });
    }
    return t(`connections.provider.${alert.provider}.name`, { defaultValue: alert.provider });
}

export function alertTitle(t: TFunction, alert: ConnectionAlert, locale?: string, timeZone?: string): string {
    const provider = providerName(t, alert);
    switch (alert.state) {
        case 'expires_7d':
            return t('connections.alerts.title.expires_7d', { provider, date: formatDate(alert.expires_at, locale, timeZone) });
        case 'expires_1d':
            return t('connections.alerts.title.expires_1d', { provider });
        case 'disconnected':
            return t('connections.alerts.title.disconnected', { provider, name: alert.name ?? '' });
        case 'reconnecting':
            return t('connections.alerts.title.reconnecting', { provider, name: alert.name ?? '' });
        case 'problem':
            return t('connections.alerts.title.problem', { provider, name: alert.name ?? '' });
        case 'restricted':
            return t('connections.alerts.title.restricted', { provider, name: alert.name ?? '' });
        case 'ai_key':
            return t('connections.alerts.title.ai_key', { provider });
        default:
            return t('connections.alerts.title.expired', { provider });
    }
}

export function alertBody(t: TFunction, alert: ConnectionAlert): string {
    if ((alert.state === 'disconnected' || alert.state === 'ai_key' || isChannelTrouble(alert)) && alert.message) {
        return alert.message;
    }
    return t(`connections.alerts.body.${alert.state}`);
}
