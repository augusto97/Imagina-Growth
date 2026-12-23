import type { TFunction } from 'i18next';
import type { CalendarSending, SuggestedCampaign } from './types';

/*
 * El canal de las campañas del calendario comercial (0.28.0, revisión de módulos M7), en palabras. Lógica pura con
 * pruebas en channel.test.tsx; la pinta CalendarChannelNotice.tsx y la usa CalendarPage.
 */

type T = TFunction;

/** El aviso del calendario: qué pasa con el canal y qué conectar; null si sale por WhatsApp. */
export interface CalendarChannelNoticeView {
    tone: 'info' | 'warning';
    title: string;
    body: string;
    /** Acción para conectar (la tarjeta de Conexiones), o null si no hace falta. */
    action: { label: string; path: string } | null;
}

/** Dónde se resuelve: la tarjeta de WhatsApp, o Conexiones completa si sirve WhatsApp o un correo. */
export function connectPath(sending: CalendarSending): string {
    return sending.channel === null && sending.notice === 'no_whatsapp' ? 'conexiones' : 'conexiones?tarjeta=whatsapp';
}

/** El aviso arriba del calendario según el canal y su motivo. */
export function calendarChannelNotice(t: T, sending: CalendarSending | undefined): CalendarChannelNoticeView | null {
    if (!sending || sending.channel === 'whatsapp' || sending.notice === null) {
        return null;
    }
    const reason = sending.notice;
    if (sending.channel === 'email') {
        return {
            tone: 'info',
            title: t('campaigns.calendarWa.emailTitle'),
            body: t(`campaigns.calendarWa.email_${reason}`),
            action: { label: t(reason === 'official_incomplete' ? 'campaigns.calendarWa.reconnect' : 'campaigns.calendarWa.connectWhatsapp'), path: connectPath(sending) },
        };
    }
    return {
        tone: 'warning',
        title: t('campaigns.calendarWa.noneTitle'),
        body: t(`campaigns.calendarWa.none_${reason}`),
        action: { label: t(reason === 'official_incomplete' ? 'campaigns.calendarWa.reconnect' : 'campaigns.calendarWa.connect'), path: connectPath(sending) },
    };
}

/** «Por WhatsApp, con el mensaje «Promoción»», o que no hay canal para enviarla. */
export function campaignChannelLine(t: T, campaign: SuggestedCampaign): string {
    if (campaign.channel === null) {
        return t('campaigns.calendarWa.noChannelLine');
    }
    const channel = t(`campaigns.channel.${campaign.channel}`);
    return campaign.template_name
        ? t('campaigns.calendarWa.channelLine', { channel: sentenceChannel(channel), name: campaign.template_name })
        : t('campaigns.calendarWa.channelOnly', { channel: sentenceChannel(channel) });
}

/** El nombre del canal dentro de una frase: «correo», pero «WhatsApp» y «SMS» tal cual. */
const sentenceChannel = (channel: string) => (/^[A-ZÁÉÍÓÚ][a-záéíóúñ]+$/.test(channel) ? channel.toLowerCase() : channel);

/** Por dónde salen las campañas del calendario y a cuántas personas les llegan (0.84.0, revisión M22): una vez para toda la página. */
export function reachText(t: T, sending: CalendarSending, locale: string): string {
    if (sending.channel === null) {
        return t('campaigns.calendarWa.noChannelLine');
    }
    const channel = sentenceChannel(t(`campaigns.channel.${sending.channel}`));
    const people = sending.people ?? null;
    return people === null || people === 0
        ? t(people === 0 ? 'campaigns.calendarWa.reachNone' : 'campaigns.calendarWa.channelOnly', { channel })
        : t('campaigns.calendarWa.reach', { count: people, n: people.toLocaleString(locale), channel });
}
