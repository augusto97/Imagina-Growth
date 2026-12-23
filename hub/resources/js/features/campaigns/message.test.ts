import { describe, expect, it } from 'vitest';
import type { GalleryEntry } from '@/features/gallery/types';
import type { TemplateSummary } from '@/features/templates/api';
import {
    automationOnlyCount,
    channelChangeLoses,
    designChoices,
    extrasPatch,
    fold,
    libraryChoices,
    mentionsCouponCode,
    messageCouponHints,
    messageOf,
    messageSummaryName,
    nextVariantKey,
    replaceKind,
    variantFromParam,
    variantsOf,
    wizardParams,
} from './message';
import type { CampaignMessage } from './types';

/* El mensaje de cada versión de la campaña (0.62.0): galería, pasos y pistas del cupón. */

function tpl(over: Partial<TemplateSummary> & Pick<TemplateSummary, 'id'>): TemplateSummary {
    return {
        channel: 'whatsapp',
        name: over.id,
        category: 'marketing',
        subject: null,
        excerpt: null,
        preview: null,
        status: 'ready',
        library_key: null,
        wa_template_name: null,
        wa_status: null,
        wa_rejected_reason: null,
        campaign_id: null,
        created_at: null,
        updated_at: '2026-12-01T10:00:00Z',
        ...over,
    };
}

function entry(over: Partial<GalleryEntry> & Pick<GalleryEntry, 'key'>): GalleryEntry {
    return {
        name: over.key,
        flow: null,
        channel: 'email',
        category: 'marketing',
        description: '',
        goal: 'promotion',
        verticals: ['all'],
        subject: null,
        preheader: null,
        text: null,
        whatsapp: null,
        has_industry_copy: false,
        installed: null,
        ...over,
    };
}

const message = (variant: CampaignMessage['variant'], id: string, over: Partial<CampaignMessage> = {}): CampaignMessage => ({ variant, id, owned: true, name: `Mensaje ${variant}`, channel: 'email', updated_at: null, ...over });

describe('las versiones de la campaña', () => {
    it('sin prueba A/B hay una sola «A» con el mensaje de la campaña', () => {
        expect(variantsOf({ template_id: 'tpl_1', variants: [] })).toEqual([{ key: 'A', template_id: 'tpl_1', weight: 1 }]);
        expect(variantsOf({ template_id: null, variants: [{ key: 'A', template_id: 'tpl_2', weight: 1 }] })).toEqual([{ key: 'A', template_id: 'tpl_2', weight: 1 }]);
        const ab = [
            { key: 'A' as const, template_id: 'tpl_1', weight: 1 },
            { key: 'B' as const, template_id: 'tpl_2', weight: 1 },
        ];
        expect(variantsOf({ template_id: null, variants: ab })).toBe(ab);
    });

    it('la siguiente letra libre y la versión de la dirección', () => {
        expect(nextVariantKey([{ key: 'A' }])).toBe('B');
        expect(nextVariantKey([{ key: 'A' }, { key: 'C' }])).toBe('B');
        expect(nextVariantKey([{ key: 'A' }, { key: 'B' }, { key: 'C' }, { key: 'D' }])).toBeNull();
        expect(variantFromParam('B', [{ key: 'A' }, { key: 'B' }])).toBe('B');
        expect(variantFromParam('C', [{ key: 'A' }, { key: 'B' }])).toBe('A');
        expect(variantFromParam(null, [{ key: 'A' }])).toBe('A');
    });

    it('la dirección de cada paso: la «A» no se escribe', () => {
        expect(wizardParams('audience', 'B')).toEqual({});
        expect(wizardParams('message')).toEqual({ paso: 'message' });
        expect(wizardParams('message', 'A')).toEqual({ paso: 'message' });
        expect(wizardParams('content', 'B')).toEqual({ paso: 'content', variante: 'B' });
    });

    it('el mensaje de cada versión y el nombre para los resúmenes', () => {
        const c = { messages: [message('B', 'tpl_b'), message('A', 'tpl_a')] };
        expect(messageOf(c, 'A')?.id).toBe('tpl_a');
        expect(messageOf(c, 'C')).toBeNull();
        expect(messageOf({}, 'A')).toBeNull();
        expect(messageSummaryName(c)).toBe('Mensaje A');
        expect(messageSummaryName({ messages: [message('B', 'tpl_b')] })).toBe('Mensaje B');
        expect(messageSummaryName({})).toBeNull();
    });
});

describe('la galería «¿Con qué empiezas?»', () => {
    it('no ofrece las que son solo para automatizaciones y deja al final las que hablan de un carrito o un pedido (0.84.0)', () => {
        const list = [
            tpl({ id: 'carrito', channel: 'email', about: ['carrito'], needs: ['carrito'], automation_only: true }),
            tpl({ id: 'recompra', channel: 'email', about: ['carrito'], needs: [], automation_only: false, updated_at: '2026-12-20T10:00:00Z' }),
            tpl({ id: 'cupon', channel: 'email', about: ['cupon'], needs: ['cupon'], automation_only: false, updated_at: '2026-12-02T10:00:00Z' }),
            tpl({ id: 'boletin', channel: 'email', about: [], needs: [], automation_only: false }),
            tpl({ id: 'otro_canal', channel: 'sms', automation_only: true }),
        ];
        expect(libraryChoices(list, { channel: 'email' }).map((x) => x.id)).toEqual(['cupon', 'boletin', 'recompra']);
        expect(automationOnlyCount(list, 'email')).toBe(1);
    });

    it('«Tus plantillas»: del canal, de marketing, sin archivar ni mensajes de otras campañas', () => {
        const list = [
            tpl({ id: 'tpl_ok', wa_status: 'APPROVED' }),
            tpl({ id: 'tpl_mail', channel: 'email' }),
            tpl({ id: 'tpl_aviso', category: 'utility', wa_status: 'APPROVED' }),
            tpl({ id: 'tpl_vieja', status: 'archived', wa_status: 'APPROVED' }),
            tpl({ id: 'tpl_de_campana', campaign_id: 'cmp_1', wa_status: 'APPROVED' }),
        ];
        expect(libraryChoices(list, { channel: 'whatsapp' }).map((t) => t.id)).toEqual(['tpl_ok']);
        expect(libraryChoices(list, { channel: 'email' }).map((t) => t.id)).toEqual(['tpl_mail']);
    });

    it('en WhatsApp primero las que se pueden mandar ya; después, las más recientes', () => {
        const list = [
            tpl({ id: 'tpl_borrador', updated_at: '2026-12-10T00:00:00Z' }),
            tpl({ id: 'tpl_aprobada_vieja', wa_status: 'APPROVED', updated_at: '2026-10-01T00:00:00Z' }),
            tpl({ id: 'tpl_aprobada', wa_status: 'APPROVED', updated_at: '2026-11-01T00:00:00Z' }),
        ];
        expect(libraryChoices(list, { channel: 'whatsapp' }).map((t) => t.id)).toEqual(['tpl_aprobada', 'tpl_aprobada_vieja', 'tpl_borrador']);
        // Solo con WhatsApp no oficial, cualquiera con texto sirve.
        const textOnly = [tpl({ id: 'tpl_vacia', updated_at: '2026-12-10T00:00:00Z' }), tpl({ id: 'tpl_texto', preview: 'Hola {{ contacto.nombre }}' })];
        expect(libraryChoices(textOnly, { channel: 'whatsapp', textOnly: true }).map((t) => t.id)).toEqual(['tpl_texto', 'tpl_vacia']);
    });

    it('busca en el nombre, el asunto y el texto, sin mayúsculas ni tildes', () => {
        const list = [tpl({ id: 'tpl_1', channel: 'email', name: 'Promoción de diciembre' }), tpl({ id: 'tpl_2', channel: 'email', name: 'Bienvenida', subject: 'Tu regalo' })];
        expect(libraryChoices(list, { channel: 'email', q: 'PROMOCION' }).map((t) => t.id)).toEqual(['tpl_1']);
        expect(libraryChoices(list, { channel: 'email', q: ' regalo ' }).map((t) => t.id)).toEqual(['tpl_2']);
        expect(fold('Campaña ÁGIL')).toBe('campana agil');
    });

    it('«Diseños listos»: los de la galería del canal, no los de las automatizaciones; SMS no tiene', () => {
        const all = [
            entry({ key: 'gal_promo', name: 'Promoción' }),
            entry({ key: 'gal_flujo', flow: 3 }),
            entry({ key: 'wa_gal_promo', channel: 'whatsapp' }),
            entry({ key: 'gal_aviso', category: 'utility' }),
        ];
        expect(designChoices(all, 'email').map((e) => e.key)).toEqual(['gal_promo']);
        expect(designChoices(all, 'whatsapp').map((e) => e.key)).toEqual(['wa_gal_promo']);
        expect(designChoices(all, 'sms')).toEqual([]);
        expect(designChoices(all, 'email', 'promocion').map((e) => e.key)).toEqual(['gal_promo']);
        expect(designChoices(all, 'email', 'navidad')).toEqual([]);
    });

    it('«Diseños listos»: los de cada fecha especial van al final, sin tapar a los demás (0.85.0)', () => {
        const all = [entry({ key: 'wa_date_navidad', channel: 'whatsapp' }), entry({ key: 'wa_gal_promo', channel: 'whatsapp' }), entry({ key: 'wa_date_halloween', channel: 'whatsapp' }), entry({ key: 'wa_gal_news', channel: 'whatsapp' })];
        expect(designChoices(all, 'whatsapp').map((e) => e.key)).toEqual(['wa_gal_promo', 'wa_gal_news', 'wa_date_navidad', 'wa_date_halloween']);
    });

    it('qué se pierde al elegir otro mensaje o al cambiar de canal', () => {
        expect(replaceKind(null)).toBeNull();
        expect(replaceKind({ owned: true })).toBe('own');
        expect(replaceKind({ owned: false })).toBe('library');
        const withMessage = { channel: 'email' as const, template_id: 'tpl_1', variants: [] };
        expect(channelChangeLoses(withMessage, 'whatsapp')).toBe(true);
        expect(channelChangeLoses(withMessage, 'email')).toBe(false);
        expect(channelChangeLoses({ ...withMessage, template_id: null }, 'whatsapp')).toBe(false);
    });
});

describe('el cupón y el mensaje', () => {
    it('reconoce el código del cupón con o sin espacios', () => {
        expect(mentionsCouponCode('Tu código: {{ cupon.codigo }}')).toBe(true);
        expect(mentionsCouponCode('{{cupon.codigo | upcase}}')).toBe(true);
        expect(mentionsCouponCode('{{ cupon.descuento }}')).toBe(false);
        expect(mentionsCouponCode(null)).toBe(false);
    });

    it('las pistas: lo del hub y, para el que se edita, lo que hay ahora en el editor', () => {
        const messages = [message('A', 'tpl_a', { shows_coupon: false }), message('B', 'tpl_b', { shows_coupon: true }), message('C', 'tpl_c')];
        expect(messageCouponHints(messages)).toEqual([{ id: 'tpl_a', shows_coupon: false }, { id: 'tpl_b', shows_coupon: true }, { id: 'tpl_c' }]);
        expect(messageCouponHints(messages, { id: 'tpl_a', shows_coupon: mentionsCouponCode('Usa {{ cupon.codigo }}') })[0]).toEqual({ id: 'tpl_a', shows_coupon: true });
        expect(messageCouponHints(messages, { id: 'tpl_b', shows_coupon: mentionsCouponCode('Sin código') })[1]).toEqual({ id: 'tpl_b', shows_coupon: false });
    });
});

describe('«Guardar y seguir» en «Tu mensaje»', () => {
    const saved = { coupon: { kind: 'percent' as const, amount: '15.00', expires_in_days: 5, minimum_amount: null, prefix: 'VUELVE' }, ab_config: null, holdout_pct: 10 };

    it('no toca la campaña si nada cambió', () => {
        expect(extrasPatch(saved, { coupon: { kind: 'percent', amount: 15, expires_in_days: 5, minimum_amount: null, prefix: 'VUELVE' }, ab: null, holdout: 10 })).toBeNull();
        expect(extrasPatch({ coupon: null, ab_config: { sample_pct: 20, metric: 'clicks', wait_hours: 4 }, holdout_pct: 0 }, { coupon: null, ab: { sample_pct: 20, metric: 'clicks', wait_hours: 4 }, holdout: 0 })).toBeNull();
    });

    it('manda solo lo que cambió', () => {
        expect(extrasPatch(saved, { coupon: null, ab: null, holdout: 10 })).toEqual({ coupon: null });
        expect(extrasPatch(saved, { coupon: { kind: 'percent', amount: 15, expires_in_days: 5, minimum_amount: null, prefix: 'VUELVE' }, ab: { sample_pct: 30, metric: 'revenue', wait_hours: 6 }, holdout: 5 })).toEqual({
            ab_config: { sample_pct: 30, metric: 'revenue', wait_hours: 6 },
            holdout_pct: 5,
        });
    });
});
