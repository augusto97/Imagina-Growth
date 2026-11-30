import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { appendSandboxReply, chatPieces, hoursSummary, parseKeywords, reasonKey, sandboxFallbackText, secondsLabel, settingsPayload, statusTone } from './logic';
import type { AgentSettings } from './types';

const base: AgentSettings = {
    enabled: true,
    default_mode: 'assist',
    scope: '  pinturas ',
    tone: '',
    persona_name: '  Sofía ',
    policies: { shipping: '', returns: '', payment_methods: '', hours: '', other: '' },
    handoff_rules: { keywords: [], intents: ['complaint'], hours: { mode: 'always', days: [1, 2, 3, 4, 5], start: '08:00', end: '18:00' } },
    discount_rules: { enabled: false, coupon_code: 'WA10', min_subtotal: '100000', description: '10%' },
    max_steps: 6,
};

describe('agente de ventas', () => {
    it('limpia las palabras de traspaso: sin vacías, sin repetir y con tope', () => {
        expect(parseKeywords(' asesor, Humano ,, asesor,  hablar   con alguien ')).toEqual(['asesor', 'Humano', 'hablar con alguien']);
        expect(parseKeywords(Array.from({ length: 40 }, (_, i) => `p${i}`).join(','))).toHaveLength(30);
    });

    it('al guardar, un descuento apagado no lleva datos y el mínimo es número', () => {
        const off = settingsPayload(base);
        expect(off.discount_rules).toEqual({ enabled: false, coupon_code: null, min_subtotal: null, description: null });
        // Los temas y las políticas son de la ficha («Lo que sabe»): «Configurar» no los pisa.
        expect(off).not.toHaveProperty('scope');
        expect(off).not.toHaveProperty('policies');
        expect(off.tone).toBeNull();
        const on = settingsPayload({ ...base, discount_rules: { ...base.discount_rules, enabled: true } });
        expect(on.discount_rules).toEqual({ enabled: true, coupon_code: 'WA10', min_subtotal: 100000, description: '10%' });
    });

    it('la prueba muestra la respuesta o el aviso de traspaso', () => {
        const history = [{ role: 'user' as const, content: '¿precio?' }];
        const base = { id: 'agt_1', status: 'suggested' as const, handoff_reason: null, flagged: false, tool_calls: [], validation: null };
        expect(appendSandboxReply(history, { ...base, reply: 'Está en $141.000.' }, 'pasa')[1]).toEqual({ role: 'assistant', content: 'Está en $141.000.' });
        expect(appendSandboxReply(history, { ...base, status: 'handoff', reply: null }, 'Pasaría a una persona')[1]?.content).toBe('Pasaría a una persona');
    });

    it('si el agente falla, la prueba dice por qué y no «pasaría a una persona» con el motivo vacío (0.5.1)', () => {
        const t = i18n.t.bind(i18n);
        const base = { id: 'agt_1', reply: null, handoff_reason: null, flagged: false, tool_calls: [], validation: { error: 'provider' } };
        const error = { reason: 'provider', code: 'billing', message: 'La cuenta de Anthropic no tiene saldo.', detail: null, fix: 'platform_ai' as const };
        expect(sandboxFallbackText({ ...base, status: 'failed', error }, t, '')).toBe('(No pude responder: La cuenta de Anthropic no tiene saldo.)');
        expect(sandboxFallbackText({ ...base, status: 'failed', error: null }, t, '')).toBe('(No pude responder: la IA no respondió)');
        expect(sandboxFallbackText({ ...base, status: 'handoff' }, t, 'pidió una persona')).toBe('(Pasaría la conversación a una persona: pidió una persona)');
        expect(sandboxFallbackText({ ...base, status: 'handoff' }, t, '')).toBe('(Pasaría la conversación a una persona)');
        expect(sandboxFallbackText({ ...base, status: 'blocked' }, t, '')).toBe('(No respondería este mensaje)');
    });

    it('guarda el nombre del asesor sin espacios y vacío como null (0.6.0)', () => {
        expect(settingsPayload(base).persona_name).toBe('Sofía');
        expect(settingsPayload({ ...base, persona_name: '   ' }).persona_name).toBeNull();
    });

    it('pinta la respuesta con el formato de WhatsApp: negrita, cursiva, tachado y enlaces sin el punto final (0.6.0)', () => {
        expect(chatPieces('El *Elementor Pro* vale $17.000. Págalo aquí: https://tienda.co/pagar.')).toEqual([
            { kind: 'text', text: 'El ' },
            { kind: 'bold', text: 'Elementor Pro' },
            { kind: 'text', text: ' vale $17.000. Págalo aquí: ' },
            { kind: 'link', text: 'https://tienda.co/pagar' },
            { kind: 'text', text: '.' },
        ]);
        expect(chatPieces('_hoy_ y ~ayer~')).toEqual([
            { kind: 'italic', text: 'hoy' },
            { kind: 'text', text: ' y ' },
            { kind: 'strike', text: 'ayer' },
        ]);
        // Un guion bajo dentro de una palabra (un usuario, una referencia) no es cursiva.
        expect(chatPieces('ref_azul_500')).toEqual([{ kind: 'text', text: 'ref_azul_500' }]);
        expect(secondsLabel(2430, 'es-CO')).toBe('2,4 s');
        expect(secondsLabel(null, 'es-CO')).toBeNull();
    });

    it('traduce estados y motivos', () => {
        expect(statusTone('replied')).toBe('success');
        expect(statusTone('handoff')).toBe('warning');
        expect(statusTone('failed')).toBe('destructive');
        expect(reasonKey('intent:complaint')).toBe('intent');
        expect(reasonKey('queja por pedido')).toBeNull();
        expect(reasonKey('window_closed')).toBe('window_closed');
    });
});

describe('horario en palabras', () => {
    const t = i18n.getFixedT('es-CO');
    it('nombra rangos seguidos, días sueltos y toda la semana', () => {
        expect(hoursSummary(t, { days: [1, 2, 3, 4, 5], start: '08:00', end: '18:00' })).toBe('lunes a viernes, de 08:00 a 18:00');
        expect(hoursSummary(t, { days: [5, 1, 3, 3], start: '09:00', end: '13:00' })).toBe('lunes, miércoles, viernes, de 09:00 a 13:00');
        expect(hoursSummary(t, { days: [1, 2, 3, 4, 5, 6, 7], start: '00:00', end: '23:59' })).toBe('todos los días, de 00:00 a 23:59');
    });
});
