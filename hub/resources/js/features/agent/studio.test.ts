import { describe, expect, it } from 'vitest';
import i18n, { loadAllTexts } from '@/lib/i18n';
import {
    ATTEND_PARTS,
    changeShape,
    KNOW_PARTS,
    personalityPreview,
    REVIEW_PARTS,
    reviewTotal,
    saleChoice,
    saleChoicePatch,
    settingsPayload,
    STUDIO_SECTIONS,
    type StudioSection,
    studioParams,
    studioPart,
    studioSection,
    VIEWER_SECTIONS,
    visibleSkills,
} from './logic';
import type { AgentPersonality, AgentSettings } from './types';

/* El estudio del agente (0.10.0): secciones, habilidades que aplican, vista previa de la personalidad y lo que se guarda. */

describe('estudio del agente', () => {
    it('la sección de la URL, con las direcciones de antes y lo que puede ver cada quien', () => {
        const at = (q: string, allowed: readonly StudioSection[] = STUDIO_SECTIONS) => studioSection(new URLSearchParams(q), allowed);
        expect(at('')).toBe('resumen');
        expect(at('seccion=revisar')).toBe('revisar');
        expect(at('seccion=atiende')).toBe('atiende');
        expect(at('tab=sabe')).toBe('conocimiento');
        expect(at('tab=revision')).toBe('revision');
        expect(at('tab=probar')).toBe('probar');
        expect(at('seccion=inventada')).toBe('resumen');
        // Las secciones de antes (0.10.0 a 0.13.0) llevan a donde quedaron (0.14.0).
        expect(at('seccion=personalidad')).toBe('atiende');
        expect(at('seccion=atencion')).toBe('atiende');
        expect(at('seccion=seguimiento')).toBe('atiende');
        expect(at('seccion=instrucciones')).toBe('conocimiento');
        expect(at('seccion=preguntas')).toBe('revisar');
        expect(at('seccion=configurar')).toBe('atiende');
        // Quien no administra solo ve el resumen y la revisión.
        expect(at('seccion=personalidad', VIEWER_SECTIONS)).toBe('resumen');
        expect(at('seccion=revisar', VIEWER_SECTIONS)).toBe('resumen');
        expect(at('seccion=revision', VIEWER_SECTIONS)).toBe('revision');
        // «Lo que aprendió» (0.12.0): solo para quien administra.
        expect(at('seccion=aprendizaje')).toBe('aprendizaje');
        expect(at('seccion=aprendizaje', VIEWER_SECTIONS)).toBe('resumen');
    });

    it('la parte de cada sección, también desde las direcciones de antes', () => {
        const part = <T extends string>(q: string, parts: readonly T[]) => studioPart(new URLSearchParams(q), parts);
        expect(part('seccion=revisar', REVIEW_PARTS)).toBe('todo');
        expect(part('seccion=revisar&parte=orden', REVIEW_PARTS)).toBe('orden');
        expect(part('seccion=revisar&parte=inventada', REVIEW_PARTS)).toBe('todo');
        expect(part('seccion=preguntas', REVIEW_PARTS)).toBe('preguntas');
        expect(part('seccion=personalidad', ATTEND_PARTS)).toBe('personalidad');
        expect(part('seccion=atencion', ATTEND_PARTS)).toBe('horario');
        expect(part('seccion=seguimiento', ATTEND_PARTS)).toBe('seguimiento');
        expect(part('seccion=atiende&parte=avisos', ATTEND_PARTS)).toBe('avisos');
        // Las acciones propias (0.22.0) son una parte de «Cómo atiende».
        expect(part('seccion=atiende&parte=acciones', ATTEND_PARTS)).toBe('acciones');
        expect(studioParams('atiende', 'acciones').toString()).toBe('seccion=atiende&parte=acciones');
        expect(part('seccion=instrucciones', KNOW_PARTS)).toBe('instrucciones');
        expect(part('tab=sabe', KNOW_PARTS)).toBe('biblioteca');
        // La URL de una sección: el resumen va sin nada y las demás con su parte si la hay.
        expect(studioParams('resumen', 'todo').toString()).toBe('');
        expect(studioParams('revisar').toString()).toBe('seccion=revisar');
        expect(studioParams('atiende', 'avisos').toString()).toBe('seccion=atiende&parte=avisos');
    });

    it('cuando el cliente decide comprar: te avisa y sigue, te pasa el chat o sigue sola', () => {
        expect(saleChoice({ on_sale: false, notify_sale: true })).toBe('notify');
        expect(saleChoice({ on_sale: true, notify_sale: true })).toBe('handoff');
        expect(saleChoice({ on_sale: true, notify_sale: false })).toBe('handoff');
        expect(saleChoice({ on_sale: false, notify_sale: false })).toBe('quiet');
        expect(saleChoicePatch('notify')).toEqual({ on_sale: false, notify_sale: true });
        expect(saleChoicePatch('handoff')).toEqual({ on_sale: true, notify_sale: false });
        expect(saleChoicePatch('quiet')).toEqual({ on_sale: false, notify_sale: false });
        for (const c of ['notify', 'handoff', 'quiet'] as const) expect(saleChoice(saleChoicePatch(c))).toBe(c);
    });

    it('lo que espera revisión y la forma de cada cambio propuesto', () => {
        expect(reviewTotal({ preguntas: 2, orden: 1, reglas: 3, vacios: 4 })).toBe(10);
        expect(reviewTotal({ preguntas: 0, orden: 0, reglas: 0, vacios: 0 })).toBe(0);
        expect(changeShape({ op: 'edit', before: 'antes', after: 'después' })).toBe('edit');
        expect(changeShape({ op: 'delete', before: 'antes', after: 'antes' })).toBe('delete');
        expect(changeShape({ op: 'create', before: null, after: 'nuevo' })).toBe('create');
    });

    it('las habilidades que aplican al negocio', () => {
        expect(visibleSkills({ store: true, services: false, bookings: false })).toEqual(['products', 'cart', 'orders', 'loyalty', 'knowledge']);
        expect(visibleSkills({ store: false, services: true, bookings: true })).toEqual(['booking', 'qualification', 'quotes', 'knowledge']);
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
            handoff_rules: { keywords: [], intents: [], on_sale: false, on_booking: false, notify_sale: true },
            attention: { when: 'always', wait_minutes: 5, instant_out_of_hours: true, who: 'everyone', resume_hours: 12 },
            discount_rules: { enabled: false, coupon_code: null, min_subtotal: null, description: null },
            max_steps: 6,
            personality: { style: 'warm', address: 'tu', emojis: 'few', length: 'short', greeting: '   ' },
            avatar: ' ',
            instructions: '   ',
            skills: { products: false, cart: true, orders: true, loyalty: true, booking: true, qualification: true, quotes: true, knowledge: true },
            follow_up: { enabled: true, after_hours: 8, max: 2 },
            learning: { mode: 'review', memory: false, ask: true, organize: true },
        } satisfies AgentSettings;
        const payload = settingsPayload(s);
        expect(payload.personality.greeting).toBeNull();
        expect(payload.avatar).toBeNull();
        expect(payload.instructions).toBeNull();
        expect(payload.skills.products).toBe(false);
        expect(payload.follow_up).toEqual({ enabled: true, after_hours: 8, max: 2 });
        expect(payload.learning).toEqual({ mode: 'review', memory: false, ask: true, organize: true });
    });
});
