import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/measurement.json';
import type { LinkedInRule, LinkedInSlot } from './api';
import { linkedinRows, ruleLabel, rulesFor } from './logic';

const slot = (key: string, type: string, events: string[], rule: string | null = null): LinkedInSlot => ({ key, type, label: key, events, rule });
const rule = (id: string, type: string, enabled = true, name = `Regla ${id}`): LinkedInRule => ({ id, urn: `urn:lla:llaPartnerConversion:${id}`, name, type, enabled });

describe('Medición: reglas de conversión de LinkedIn (0.66.0)', () => {
    const slots = [slot('purchase', 'PURCHASE', ['order.paid'], '104012'), slot('lead', 'LEAD', ['form.submitted']), slot('add_to_cart', 'ADD_TO_CART', ['cart.item_added']), slot('lead_won', 'PURCHASE', ['lead.won'])];

    it('muestra compra y lead siempre, y los demás solo si el evento se envía; avisa la regla que falta', () => {
        const rows = linkedinRows(slots, ['order.paid', 'form.submitted', 'lead.won']);
        expect(rows.map((r) => r.key)).toEqual(['purchase', 'lead', 'lead_won']);
        expect(rows.map((r) => r.missing)).toEqual([false, true, true]);
        // Sin eventos prendidos, compra y lead siguen ahí pero no se marcan como faltantes.
        expect(linkedinRows(slots, []).map((r) => [r.key, r.missing])).toEqual([
            ['purchase', false],
            ['lead', false],
        ]);
    });

    it('ordena las reglas: primero las del mismo tipo y prendidas, luego por nombre', () => {
        const rules = [rule('1', 'LEAD', false, 'Lead viejo'), rule('2', 'PURCHASE', true, 'Venta'), rule('3', 'LEAD', true, 'Lead'), rule('4', 'PURCHASE', false, 'Compra vieja')];
        expect(rulesFor(rules, 'LEAD').map((r) => r.id)).toEqual(['3', '1', '2', '4']);
        expect(rulesFor(rules, 'PURCHASE').map((r) => r.id)).toEqual(['2', '4', '3', '1']);
    });

    it('la regla se ve por su nombre y solo lleva el número si otra se llama igual', () => {
        const rules = [rule('1', 'LEAD', true, 'Lead web'), rule('2', 'LEAD', true, 'lead web '), rule('3', 'PURCHASE', true, 'Compra')];
        expect(rules.map((r) => ruleLabel(r, rules))).toEqual(['Lead web (1)', 'lead web  (2)', 'Compra']);
    });

    it('tiene el nombre de la plataforma y del envío', () => {
        const m = (texts as unknown as { measurement: { platform: Record<string, string>; endpoint: Record<string, string> } }).measurement;
        expect(m.platform.linkedin).toBe('LinkedIn');
        expect(m.endpoint.linkedin_capi).toBeTruthy();
    });
});
