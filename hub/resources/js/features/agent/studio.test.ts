import { describe, expect, it } from 'vitest';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { inboxQualityFilter } from './quality';
import {
    agentInboxLink,
    ATTEND_PARTS,
    changeShape,
    KNOW_PARTS,
    periodChange,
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
    studioTarget,
    SUMMARY_PARTS,
    TEST_PARTS,
    VIEWER_REVIEW_PARTS,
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
        expect(at('tab=revision')).toBe('revisar');
        expect(at('tab=probar')).toBe('probar');
        expect(at('seccion=inventada')).toBe('resumen');
        // Las secciones de antes (0.10.0 a 0.13.0) llevan a donde quedaron (0.14.0).
        expect(at('seccion=personalidad')).toBe('atiende');
        expect(at('seccion=atencion')).toBe('atiende');
        expect(at('seccion=seguimiento')).toBe('atiende');
        expect(at('seccion=instrucciones')).toBe('conocimiento');
        expect(at('seccion=preguntas')).toBe('revisar');
        expect(at('seccion=configurar')).toBe('atiende');
        // Quien no administra solo ve el resumen y «Por revisar» (con la revisión de las respuestas, 0.32.0).
        expect(at('seccion=personalidad', VIEWER_SECTIONS)).toBe('resumen');
        expect(at('seccion=revisar', VIEWER_SECTIONS)).toBe('revisar');
        expect(at('seccion=revision', VIEWER_SECTIONS)).toBe('revisar');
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
        // «Comentarios en redes» (0.86.0), al lado de la personalidad: es la otra forma de hablar del agente.
        expect(part('seccion=atiende&parte=comentarios', ATTEND_PARTS)).toBe('comentarios');
        expect(ATTEND_PARTS.slice(0, 2)).toEqual(['personalidad', 'comentarios']);
        expect(part('seccion=instrucciones', KNOW_PARTS)).toBe('instrucciones');
        expect(part('tab=sabe', KNOW_PARTS)).toBe('biblioteca');
        // «Página de ayuda» (0.91.0): lo que se muestra de lo que sabe, al final.
        expect(part('seccion=conocimiento&parte=ayuda', KNOW_PARTS)).toBe('ayuda');
        expect(studioParams('conocimiento', 'ayuda').toString()).toBe('seccion=conocimiento&parte=ayuda');
        // La URL de una sección: el resumen va sin nada y las demás con su parte si la hay.
        expect(studioParams('resumen', 'todo').toString()).toBe('');
        expect(studioParams('revisar').toString()).toBe('seccion=revisar');
        expect(studioParams('atiende', 'avisos').toString()).toBe('seccion=atiende&parte=avisos');
        expect(studioParams('resumen', 'general').toString()).toBe('');
        expect(studioParams('resumen', 'desempeno').toString()).toBe('seccion=resumen&parte=desempeno');
    });

    it('nueve secciones (siete desde la 0.32.0, C5, más «Entrenar» en la 0.38.0 y «Claude y ChatGPT» en la 0.90.0) y las direcciones de antes siguen sirviendo', () => {
        expect(STUDIO_SECTIONS).toEqual(['resumen', 'revisar', 'entrenar', 'conocimiento', 'atiende', 'agentes', 'aprendizaje', 'probar', 'conectar']);
        expect(VIEWER_SECTIONS).toEqual(['resumen', 'revisar', 'entrenar', 'conectar']);
        const go = (q: string, allowed: readonly StudioSection[] = STUDIO_SECTIONS) => {
            const params = new URLSearchParams(q);
            const section = studioSection(params, allowed);
            const parts = section === 'resumen' ? SUMMARY_PARTS : section === 'revisar' ? REVIEW_PARTS : section === 'probar' ? TEST_PARTS : null;
            return parts ? `${section}/${studioPart(params, parts)}` : section;
        };
        // «Desempeño» es una parte del resumen, «Revisión y entrenamiento» una de «Por revisar» y el historial una de «Pruébalo».
        expect(go('seccion=calidad')).toBe('resumen/desempeno');
        expect(go('seccion=desempeno')).toBe('resumen/desempeno');
        expect(go('seccion=revision')).toBe('revisar/respuestas');
        expect(go('tab=revision')).toBe('revisar/respuestas');
        expect(go('seccion=versiones')).toBe('probar/versiones');
        expect(go('seccion=historial')).toBe('probar/versiones');
        expect(go('seccion=casos')).toBe('probar/casos');
        expect(go('')).toBe('resumen/general');
        expect(go('seccion=resumen&parte=desempeno')).toBe('resumen/desempeno');
        // Quien no administra la bandeja: el desempeño y sus respuestas, nada más de «Por revisar».
        expect(go('seccion=calidad', VIEWER_SECTIONS)).toBe('resumen/desempeno');
        expect(studioPart(new URLSearchParams('seccion=revisar&parte=preguntas'), VIEWER_REVIEW_PARTS)).toBe('respuestas');
        expect(go('seccion=versiones', VIEWER_SECTIONS)).toBe('resumen/general');
    });

    it('los errores marcados y los chats que pasó abren «Sus respuestas» con su filtro', () => {
        expect(studioTarget('revisar', 'flagged')).toEqual({ params: new URLSearchParams('seccion=revisar&parte=respuestas'), filter: 'flagged' });
        expect(studioTarget('revisar', 'handoff').filter).toBe('handoff');
        expect(studioTarget('revisar', 'vacios')).toEqual({ params: new URLSearchParams('seccion=revisar&parte=vacios'), filter: null });
        expect(studioTarget('probar', 'flagged').filter).toBeNull();
        expect(studioTarget('resumen').params.toString()).toBe('');
    });

    it('cada cifra se compara con el periodo anterior', () => {
        expect(periodChange(12, 10)).toEqual({ pct: 20, direction: 'up' });
        expect(periodChange(5, 10)).toEqual({ pct: -50, direction: 'down' });
        expect(periodChange(10, 10)).toEqual({ pct: 0, direction: 'same' });
        expect(periodChange(3, 0)).toEqual({ pct: null, direction: 'new' });
        expect(periodChange(0, 0)).toEqual({ pct: null, direction: 'none' });
        expect(periodChange(4, undefined)).toEqual({ pct: null, direction: 'none' });
        expect(periodChange(4, Number('x'))).toEqual({ pct: null, direction: 'none' });
        expect(periodChange(1, 3)).toEqual({ pct: -67, direction: 'down' });
    });

    it('las cifras abren la bandeja con el filtro que la lista entiende', () => {
        const filterOf = (link: string) => inboxQualityFilter(new URLSearchParams(link.split('?')[1]));
        expect(filterOf(agentInboxLink('attending'))).toEqual({ view: 'ai' });
        expect(filterOf(agentInboxLink('attended'))).toEqual({ view: 'ai', status: 'all' });
        expect(filterOf(agentInboxLink('waiting'))).toEqual({ view: 'needs_person' });
        expect(agentInboxLink('sales')).toBe('bandeja?tab=metricas');
        expect(inboxQualityFilter(new URLSearchParams('vista=otra&estado=cerrado'))).toEqual({});
        // Los que «ya están así» de una automatización que mira los que siguen en espera (0.93.0).
        expect(inboxQualityFilter(new URLSearchParams('vista=todos&estado=en-espera'))).toEqual({ status: 'pending' });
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
        expect(visibleSkills({ store: true, services: false, bookings: false })).toEqual(['products', 'cart', 'orders', 'loyalty', 'quotes', 'knowledge', 'files', 'reviews']);
        expect(visibleSkills({ store: false, services: true, bookings: true })).toEqual(['booking', 'qualification', 'quotes', 'knowledge', 'files', 'reviews']);
    });

    it('la vista previa sigue el trato, los emojis y el saludo', async () => {
        await loadAllTexts();
        const t = i18n.getFixedT('es-CO');
        const p: AgentPersonality = { style: 'professional', address: 'usted', emojis: 'none', length: 'short', greeting: null };
        const facts = { business: 'Clínica Sonrisa', price: '$80.000' };
        const usted = personalityPreview(t, p, 'Sofía', facts);
        expect(usted).toContain('Sofía');
        expect(usted).not.toMatch(/😊/);
        expect(usted).toContain('$80.000');
        expect(usted.toLowerCase()).toMatch(/usted|le /);
        const tu = personalityPreview(t, { ...p, address: 'tu', emojis: 'some', greeting: '¡Hola, bienvenido!' }, null, facts);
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
            skills: { products: false, cart: true, orders: true, loyalty: true, booking: true, qualification: true, quotes: true, knowledge: true, files: true, reviews: true },
            follow_up: { enabled: true, steps: [4, 24, 72], team: true, best_hour: true, ask_permission: true, other_channels: true, paid_templates: false },
            learning: { mode: 'review', memory: false, ask: true, organize: true },
        } satisfies AgentSettings;
        const payload = settingsPayload(s);
        expect(payload.personality.greeting).toBeNull();
        expect(payload.avatar).toBeNull();
        expect(payload.instructions).toBeNull();
        expect(payload.skills.products).toBe(false);
        expect(payload.follow_up).toEqual({ enabled: true, steps: [4, 24, 72], team: true, best_hour: true, ask_permission: true, other_channels: true, paid_templates: false });
        expect(payload.learning).toEqual({ mode: 'review', memory: false, ask: true, organize: true });
    });
});
