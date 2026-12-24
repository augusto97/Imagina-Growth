import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import type { CalendarMoment, DateWhatsApp } from './types';
import { datesToPrepare, dateWhatsAppLine, waitingForMeta } from './whatsapp';

/* El WhatsApp propio de cada fecha comercial (0.85.0, M22), en palabras. Los textos reales de es-CO: una clave que falta sale tal cual y se nota. */

const t = i18n.t.bind(i18n);

const own = (over: Partial<DateWhatsApp> = {}): DateWhatsApp => ({
    status: 'missing', template_key: 'wa_date_navidad', template_id: null, name: 'Navidad', mention_of: 'de Navidad', reason: null,
    message: { text: 'Hola {{ contacto.nombre }}', footer: null, buttons: [] }, ...over,
});

const moment = (whatsapp: DateWhatsApp | null | undefined, over: Partial<CalendarMoment> = {}): CalendarMoment => ({
    key: 'navidad', year: 2026, name: 'Navidad', date: '2026-12-24', ends: '2026-12-24', send_on: '2026-11-30', notice_from: '2026-11-16', days_left: 20, ideas: [], overridden: false,
    campaign: { for: 'store', channel: 'whatsapp', template_key: 'wa_gal_promotion', template_name: 'Promoción', subject: null, segment_key: null, segment_name: null }, campaign_id: null, whatsapp, ...over,
});

describe('El WhatsApp de cada fecha', () => {
    it('faltan las que no se han preparado, una por plantilla y en su orden; las que ya tienen campaña no', () => {
        const prima = own({ template_key: 'wa_date_prima', name: 'Prima', mention_of: 'de la prima' });
        const list = [
            moment(own({ status: 'approved', message: null }), { key: 'black_friday' }),
            moment(prima, { key: 'prima_diciembre' }),
            moment(own(), { key: 'navidad' }),
            moment(null, { key: 'vacaciones_fin_ano' }),
            moment(undefined, { key: 'cierre_ano_b2b' }),
            moment(own({ template_key: 'wa_date_san_valentin' }), { key: 'san_valentin', campaign_id: 'cmp_1' }),
            moment(own({ status: 'rejected', template_key: 'wa_date_dia_madre' }), { key: 'dia_madre' }),
            moment(prima, { key: 'prima_junio' }),
        ];
        expect(datesToPrepare(list).map((m) => m.key)).toEqual(['prima_diciembre', 'navidad']);
        expect(waitingForMeta(list)).toBe(0);
        expect(waitingForMeta([moment(own({ status: 'review' })), moment(own({ status: 'review' }), { key: 'prima_junio' })])).toBe(1);
    });

    it('dice en palabras en qué va y qué se puede hacer', () => {
        expect(dateWhatsAppLine(t, moment(own()))).toEqual({ tone: 'muted', text: 'Su WhatsApp todavía no nombra la fecha.', action: 'prepare' });
        expect(dateWhatsAppLine(t, moment(own({ status: 'review' })))).toEqual({ tone: 'warning', text: 'Meta está revisando su WhatsApp.', action: null });
        expect(dateWhatsAppLine(t, moment(own({ status: 'approved' })))).toEqual({ tone: 'success', text: 'Su WhatsApp ya está listo.', action: null });
        expect(dateWhatsAppLine(t, moment(own({ status: 'rejected', template_id: 'tpl_1', reason: 'el contenido no cumple las políticas' })))).toEqual({
            tone: 'danger', text: 'Meta rechazó su WhatsApp: el contenido no cumple las políticas.', action: 'fix',
        });
        expect(dateWhatsAppLine(t, moment(own({ status: 'rejected', template_id: 'tpl_1' })))?.text).toBe('Meta rechazó su WhatsApp y no dijo por qué.');
        expect(dateWhatsAppLine(t, moment(own({ status: 'paused', template_id: 'tpl_1' })))).toEqual({ tone: 'warning', text: 'Meta no deja usar su WhatsApp por ahora.', action: 'open' });
    });

    it('en la próxima fecha dice además con qué mensaje saldría hoy, salvo que ya esté listo', () => {
        expect(dateWhatsAppLine(t, moment(own()), true)?.text).toBe('Su WhatsApp todavía no nombra la fecha. Si creas la campaña ahora, sale con «Promoción».');
        expect(dateWhatsAppLine(t, moment(own({ status: 'review' })), true)?.text).toBe('Meta está revisando su WhatsApp. Si creas la campaña ahora, sale con «Promoción».');
        expect(dateWhatsAppLine(t, moment(own({ status: 'approved' })), true)?.text).toBe('Su WhatsApp ya está listo.');
    });

    it('no dice nada si la fecha no tiene uno propio, si no hay WhatsApp oficial o si su campaña ya existe', () => {
        expect(dateWhatsAppLine(t, moment(null))).toBeNull();
        expect(dateWhatsAppLine(t, moment(undefined))).toBeNull();
        expect(dateWhatsAppLine(t, moment(own(), { campaign_id: 'cmp_1' }))).toBeNull();
    });
});
