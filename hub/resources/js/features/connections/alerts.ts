import type { TFunction } from 'i18next';
import { AI_SETTINGS_PATH } from '@/features/agent/aiUnavailable';
import { formatDate } from '@/lib/format';
import type { AlertState, ConnectionAlert, RedirectProvider } from './api';

/* Textos y acción del aviso de conexiones por vencer o caídas (lote 4; hub: ConnectionAlerts). */

/** Qué hace «Reconectar»: abrir el consentimiento del proveedor o llevar a la pantalla donde se vuelve a conectar. */
export type ReconnectAction = { kind: 'oauth'; provider: RedirectProvider } | { kind: 'sheets' } | { kind: 'link'; path: string };

/** Los que se vuelven a conectar en la página del proveedor. */
const REDIRECT: readonly RedirectProvider[] = ['meta', 'google', 'tiktok', 'linkedin'];

export function reconnectAction(alert: ConnectionAlert): ReconnectAction {
    if (alert.subject === 'calendar') {
        return { kind: 'link', path: 'agenda?pestana=personas' };
    }
    // Google Sheets (0.90.0): su cuenta se vuelve a conectar aquí mismo; una hoja que se detuvo se arregla en su fila.
    if (alert.subject === 'sheets') {
        return alert.kind === 'sheet' ? { kind: 'link', path: `conexiones?tarjeta=sheets&hoja=${alert.id}` } : { kind: 'sheets' };
    }
    if (alert.kind === 'ai') {
        return { kind: 'link', path: AI_SETTINGS_PATH };
    }
    // Dejaron de llegar los correos (0.96.0): a la dirección, donde está «Probar ahora».
    if (alert.state === 'mail_quiet') {
        return { kind: 'link', path: 'conexiones?tarjeta=email&correo=recibir' };
    }
    // Con problemas o restringido (0.77.0), con poco saldo de SMS (0.80.0) o con otro asistente (0.87.0): a la tarjeta del canal.
    if (isChannelTrouble(alert) || alert.state === 'low_balance' || alert.state === 'other_assistant') {
        return { kind: 'link', path: `conexiones?tarjeta=${alert.subject}` };
    }
    if (alert.kind === 'leads') {
        return { kind: 'link', path: 'leads-de-anuncios' };
    }
    const provider = REDIRECT.find((p) => p === alert.provider);
    if (alert.kind === 'connection' && provider) {
        return { kind: 'oauth', provider };
    }
    // WhatsApp se vuelve a conectar con la ventana de Meta (Embedded Signup); Messenger e Instagram, eligiendo la página: en su tarjeta.
    return { kind: 'link', path: `conexiones?tarjeta=${alert.provider === 'meta_whatsapp' ? 'whatsapp' : alert.subject}` };
}

/** El canal sigue conectado, pero no está enviando o Meta lo restringió (0.77.0). */
export function isChannelTrouble(alert: ConnectionAlert): boolean {
    return alert.state === 'problem' || alert.state === 'restricted';
}

/** Nada se cayó, o no es seguro: van en amarillo. */
const NOT_URGENT: readonly AlertState[] = ['low_balance', 'other_assistant', 'mail_quiet'];

/** Lo urgente (vencido o desconectado) va en rojo; lo que está por vencer, en amarillo. En una hoja de Google nada se pierde: amarillo. */
export function isUrgent(alert: ConnectionAlert): boolean {
    return !NOT_URGENT.includes(alert.state) && alert.subject !== 'sheets' && (alert.state === 'expired' || alert.state === 'disconnected' || alert.state === 'ai_key' || needsReview(alert));
}

/** No se arregla volviendo a conectar: el botón dice «Revisar» y lleva a donde se arregla. */
export function needsReview(alert: ConnectionAlert): boolean {
    return isChannelTrouble(alert) || alert.kind === 'leads' || alert.kind === 'sheet' || NOT_URGENT.includes(alert.state);
}

function providerName(t: TFunction, alert: ConnectionAlert): string {
    if (alert.subject === 'calendar') {
        return t(alert.provider === 'microsoft' ? 'connections.alerts.calendarMicrosoft' : 'connections.alerts.calendar');
    }
    if (alert.kind === 'ai') {
        return alert.name ?? alert.provider;
    }
    if (alert.subject === 'sheets') {
        return t('connections.provider.sheets.name');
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
        case 'lead_ads':
            return t('connections.alerts.title.lead_ads', { provider: t(`connections.alerts.leadsOf.${alert.provider}`, { defaultValue: alert.provider }), name: alert.name ?? '' });
        case 'ai_key':
            return t('connections.alerts.title.ai_key', { provider });
        case 'low_balance':
            return t('connections.alerts.title.low_balance', { provider });
        case 'other_assistant':
            return t('connections.alerts.title.other_assistant', { provider, name: alert.name ?? '' });
        case 'mail_quiet':
            return t('connections.alerts.title.mail_quiet', { name: alert.name ?? '' });
        case 'sheet':
            return t('connections.alerts.title.sheet', { name: alert.name ?? '' });
        default:
            return t('connections.alerts.title.expired', { provider });
    }
}

export function alertBody(t: TFunction, alert: ConnectionAlert): string {
    if ((alert.state === 'disconnected' || alert.state === 'ai_key' || needsReview(alert)) && alert.message) {
        return alert.message;
    }
    if (alert.subject === 'sheets' && alert.kind !== 'sheet') return t('connections.alerts.body.sheetsAccount');
    return t(`connections.alerts.body.${alert.state}`);
}
