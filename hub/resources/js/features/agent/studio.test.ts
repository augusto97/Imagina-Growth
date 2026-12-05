import { describe, expect, it } from 'vitest';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { personalityPreview, settingsPayload, STUDIO_SECTIONS, type StudioSection, studioSection, VIEWER_SECTIONS, visibleSkills } from './logic';
import type { AgentPersonality, AgentSettings } from './types';

/* El estudio del agente (0.10.0): secciones, habilidades que aplican, vista previa de la personalidad y lo que se guarda. */

describe('estudio del agente', () => {
    it('la sección de la URL, con las direcciones de antes y lo que puede ver cada quien', () => {
        const at = (q: string, allowed: readonly StudioSection[] = STUDIO_SECTIONS) => studioSection(new URLSearchParams(q), allowed);
        expect(at('')).toBe('resumen');
        expect(at('seccion=personalidad')).toBe('personalidad');
        expect(at('tab=sabe')).toBe('conocimiento');
        expect(at('tab=revision')).toBe('revision');
        expect(at('tab=probar')).toBe('probar');
        expect(at('seccion=inventada')).toBe('resumen');
        // Quien no administra solo ve el resumen y la revisión.
        expect(at('seccion=personalidad', VIEWER_SECTIONS)).toBe('resumen');
        expect(at('seccion=revision', VIEWER_SECTIONS)).toBe('revision');
        // «Lo que aprendió» (0.12.0): solo para quien administra.
        expect(at('seccion=aprendizaje')).toBe('aprendizaje');
        expect(at('seccion=aprendizaje', VIEWER_SECTIONS)).toBe('resumen');
    });

    it('las habilidades que aplican al negocio', () => {
        expect(visibleSkills({ store: true, services: false, bookings: false })).toEqual(['products', 'cart', 'orders', 'loyalty', 'knowledge']);
        expect(visibleSkills({ store: false, services: true, bookings: true })).toEqual(['booking', 'qualification', 'knowledge']);
    });

    it('la vista previa sigue el trato, los emojis y el saludo', async () => {
        await loadAllTexts();
        const t = i18n.getFixedT('es-CO');
        const p: AgentPersonality = { style: 'professional', address: 'usted', emojis: 'none', length: 'short', greeting: null };
        const usted = personalityPreview(t, p, 'Sofía', 'Clínica Sonrisa');
        expect(usted).toContain('Sofía');
        expect(usted).not.toMatch(/😊/);
        expect(usted.toLowerCase()).toMatch(/usted|le /);
        const tu = personalityPreview(t, { ...p, address: 'tu', emojis: 'some', greeting: '¡Hola, bienvenido!' }, null, 'Clínica Sonrisa');
        expect(tu.startsWith('¡Hola, bienvenido!')).toBe(true);
        expect(tu).toContain('😊');
    });

    it('al guardar, el saludo y las instrucciones vacías van como null', () => {
        const s = {
            enabled: true,
            default_mode: 'auto',
            scope: null,
            tone: '',
            persona_name: '',
            policies: { shipping: '', returns: '', payment_methods: '', hours: '', other: '' },
            handoff_rules: { keywords: [], intents: [], on_sale: false, on_booking: false },
            attention: { when: 'always', wait_minutes: 5, instant_out_of_hours: true, who: 'everyone', resume_hours: 12 },
            discount_rules: { enabled: false, coupon_code: null, min_subtotal: null, description: null },
            max_steps: 6,
            personality: { style: 'warm', address: 'tu', emojis: 'few', length: 'short', greeting: '   ' },
            avatar: ' ',
            instructions: '   ',
            skills: { products: false, cart: true, orders: true, loyalty: true, booking: true, qualification: true, knowledge: true },
            follow_up: { enabled: true, after_hours: 8, max: 2 },
            learning: { mode: 'review', memory: false, ask: true },
        } satisfies AgentSettings;
        const payload = settingsPayload(s);
        expect(payload.personality.greeting).toBeNull();
        expect(payload.avatar).toBeNull();
        expect(payload.instructions).toBeNull();
        expect(payload.skills.products).toBe(false);
        expect(payload.follow_up).toEqual({ enabled: true, after_hours: 8, max: 2 });
        expect(payload.learning).toEqual({ mode: 'review', memory: false, ask: true });
    });
});
