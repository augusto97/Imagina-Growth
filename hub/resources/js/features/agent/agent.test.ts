import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { appendSandboxReply, attentionSummary, chatPieces, handoffReasons, hoursSummary, parseKeywords, reasonKey, reasonLabel, sandboxFallbackText, secondsLabel, settingsPayload, statusTone } from './logic';
import type { AgentSettings } from './types';

const base: AgentSettings = {
    enabled: true,
    default_mode: 'assist',
    scope: '  pinturas ',
    tone: '',
    persona_name: '  Sofía ',
    policies: { shipping: '', returns: '', payment_methods: '', hours: '', other: '' },
    handoff_rules: { keywords: [], intents: ['complaint'], on_sale: false, on_booking: true, notify_sale: true },
    attention: { when: 'no_reply', wait_minutes: 5, instant_out_of_hours: true, who: 'everyone', resume_hours: 12 },
    discount_rules: { enabled: false, coupon_code: 'WA10', min_subtotal: '100000', description: '10%' },
    max_steps: 6,
    personality: { style: 'warm', address: 'tu', emojis: 'few', length: 'short', greeting: '  ' },
    avatar: null,
    instructions: '  Nunca prometas tiempos exactos.  ',
    skills: { products: true, cart: true, orders: true, loyalty: true, booking: true, qualification: true, quotes: true, knowledge: true, files: true, reviews: true },
    follow_up: { enabled: true, steps: [4, 24, 72], team: true, best_hour: true, ask_permission: true, other_channels: true, paid_templates: false },
    learning: { mode: 'auto', memory: true, ask: true, organize: true },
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
        // Cuándo y a quién atiende (0.8.0) se guarda tal cual, con las reglas de traspaso.
        expect(off.attention).toEqual(base.attention);
        expect(off.handoff_rules).toEqual({ keywords: [], intents: ['complaint'], on_sale: false, on_booking: true, notify_sale: true });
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
        expect(sandboxFallbackText({ ...base, status: 'skipped' }, t, reasonLabel(t, 'chat_over'))).toBe('(No le respondería: la conversación ya terminó)');
    });

    it('guarda el nombre del asesor sin espacios y vacío como null (0.6.0)', () => {
        expect(settingsPayload(base).persona_name).toBe('Sofía');
        // Las instrucciones por secciones (0.17.0) van solo si llegaron, sin las vacías.
        expect('instruction_sections' in settingsPayload(base)).toBe(false);
        const always = { hours: 'any' as const, channels: [], customer: 'any' as const, source: 'any' as const };
        const sections = [
            { key: 'tono', title: 'Tono', body: ' Tutea. ', conditions: always },
            { key: 's2', title: 'Vacía', body: ' ', conditions: always },
        ];
        expect(settingsPayload({ ...base, instruction_sections: sections }).instruction_sections).toEqual([{ key: 'tono', title: 'Tono', body: 'Tutea.', conditions: always }]);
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
        // Los motivos que elige la IA al pasar el chat (0.8.0).
        expect(reasonKey('ready_to_buy')).toBe('ready_to_buy');
        expect(reasonKey('upset')).toBe('upset');
    });

    it('ningún motivo que guarda el hub se ve como un código', () => {
        const t = i18n.getFixedT('es-CO');
        const codes = [
            'team_first', 'superseded', 'follow_up_skipped', 'follow_up_unverified', 'follow_up_denied', 'agent_loop', 'review_timeout', 'action_failed', 'ai_failed',
            'unreadable_media', 'unreadable_audio', 'unreadable_image', 'unreadable_document', 'agent:cobranza', 'intent:complaint', 'pide_humano', 'discount',
            'no_team_answer', 'answer_not_sent', 'identity_answer', 'promise_pending', 'manipulation',
            'chat_over', 'auto_message', 'bot_loop',
        ];
        for (const code of codes) {
            const text = reasonLabel(t, code);
            expect(text, code).not.toMatch(/[_:]|agent\./);
            expect(text, code).not.toBe('otro motivo');
        }
        expect(reasonLabel(t, null)).toBe('');
        expect(reasonLabel(t, 'motivo_nuevo')).toBe('otro motivo');
    });

    it('preguntarle al equipo y quedar de avisar tienen su nombre (0.87.0)', () => {
        const t = i18n.getFixedT('es-CO');
        expect([t('agent.tools.ask_team'), t('agent.tools.check_later')]).toEqual(['Preguntarle a tu equipo', 'Quedar de avisarle de un pedido']);
    });

    it('un turno que pasó el chat a otro agente no se ve como un error', () => {
        expect(statusTone('transferred')).toBe('muted');
        expect(i18n.getFixedT('es-CO')('agent.status.transferred')).toBe('Pasó a otro agente');
    });

    it('los motivos con el mismo nombre se suman en una fila', () => {
        const rows = [
            { reason: 'upset', count: 2 },
            { reason: 'queja por pedido', count: 2 },
            { reason: 'pregunta rara', count: 1 },
        ];
        expect(handoffReasons(rows)).toEqual([
            { key: 'other', count: 3 },
            { key: 'upset', count: 2 },
        ]);
        // «Pidió una persona» salía dos veces: por una palabra de la lista y porque lo entendió la IA.
        expect(
            handoffReasons([
                { reason: 'asked_for_person', count: 2 },
                { reason: 'keyword', count: 3 },
            ]),
        ).toEqual([{ key: 'asked_for_person', count: 5 }]);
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

describe('cómo atiende, en una frase (0.8.0)', () => {
    const t = i18n.getFixedT('es-CO');
    const a = { when: 'always' as const, wait_minutes: 5, instant_out_of_hours: true, who: 'everyone' as const, resume_hours: 12 };
    it('dice cuándo responde y a quién', () => {
        expect(attentionSummary(t, a)).toBe('Responde al instante, a cualquier hora.');
        expect(attentionSummary(t, { ...a, when: 'no_reply', wait_minutes: 10 })).toBe('Espera 10 min a que alguien de tu equipo responda; si nadie lo hace, responde ella. Fuera de tu horario, al instante.');
        expect(attentionSummary(t, { ...a, when: 'no_reply', instant_out_of_hours: false })).toBe('Espera 5 min a que alguien de tu equipo responda; si nadie lo hace, responde ella.');
        expect(attentionSummary(t, { ...a, when: 'out_of_hours', who: 'new_contacts' })).toBe('Solo responde fuera de tu horario; en horario atiende tu equipo. Al cerrar, responde lo que quedó sin contestar. Solo a contactos nuevos.');
    });
});
