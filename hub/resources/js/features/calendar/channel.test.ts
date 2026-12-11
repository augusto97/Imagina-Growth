import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { calendarChannelNotice, campaignAudienceLine, campaignChannelLine, connectPath } from './channel';
import type { SuggestedCampaign } from './types';

/** Los textos reales de es-CO: una clave que falta sale tal cual y la prueba lo nota. */
const t = i18n.t.bind(i18n);

const base: SuggestedCampaign = { for: 'health', channel: 'whatsapp', template_key: 'wa_gal_promotion', template_name: 'Galería · promoción (WhatsApp)', subject: null, segment_key: null, segment_name: null };

describe('canal del calendario comercial (M7)', () => {
    it('con WhatsApp no hay aviso', () => {
        expect(calendarChannelNotice(t, { channel: 'whatsapp', notice: null })).toBeNull();
        expect(calendarChannelNotice(t, undefined)).toBeNull();
    });

    it('por correo dice por qué no es WhatsApp y cómo cambiarlo', () => {
        const unofficial = calendarChannelNotice(t, { channel: 'email', notice: 'unofficial' });
        expect(unofficial).toMatchObject({ tone: 'info', title: 'Estas campañas salen por correo', action: { label: 'Conectar WhatsApp', path: 'conexiones?tarjeta=whatsapp' } });
        expect(unofficial?.body).toContain('no envía campañas');
        expect(calendarChannelNotice(t, { channel: 'email', notice: 'official_incomplete' })?.action?.label).toBe('Volver a conectar WhatsApp');
    });

    it('sin canal avisa con la acción para conectar uno', () => {
        const none = calendarChannelNotice(t, { channel: null, notice: 'no_whatsapp' });
        expect(none).toMatchObject({ tone: 'warning', title: 'Aún no tienes por dónde enviar estas campañas', action: { label: 'Conectar un canal', path: 'conexiones' } });
        expect(calendarChannelNotice(t, { channel: null, notice: 'unofficial' })?.body).toContain('número oficial de WhatsApp o un correo');
        expect(connectPath({ channel: null, notice: 'official_incomplete' })).toBe('conexiones?tarjeta=whatsapp');
    });

    it('la tarjeta dice el canal, el texto y a quién, sin claves técnicas', () => {
        expect(campaignChannelLine(t, base)).toBe('WhatsApp · Galería · promoción (WhatsApp)');
        expect(campaignAudienceLine(t, base)).toBe('Todos los que aceptaron WhatsApp');
        expect(campaignChannelLine(t, { ...base, channel: null })).toBe('Sin canal para enviarla');
        expect(campaignAudienceLine(t, { ...base, channel: null })).toBe('Todos tus contactos que aceptaron recibir mensajes');
        expect(campaignAudienceLine(t, { ...base, segment_name: 'En riesgo' })).toBe('En riesgo');
    });
});
