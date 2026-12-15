import { describe, expect, it } from 'vitest';
import {
    agentApplyPayload,
    audienceOf,
    businessChoice,
    initialStep,
    initialWhen,
    preselectedVertical,
    previousStep,
    profileTopics,
    speaksServices,
    stepForRequirement,
    stepperStatuses,
    stepPosition,
    timelineText,
    waMeLink,
} from './flow';
import type { OnboardingStep } from './types';

const keysOf = (...keys: OnboardingStep['key'][]) => ({ steps: keys.map((key) => ({ key, done: false }) as OnboardingStep) });
const STORE = keysOf('business', 'connect', 'channels', 'agent', 'try', 'strategies', 'done');
const SERVICES = keysOf('business', 'channels', 'connect', 'agent', 'try', 'strategies', 'done');

describe('el asistente y la bienvenida', () => {
    it('la bienvenida habla a una tienda, a servicios o neutra mientras no se sepa', () => {
        expect(audienceOf('store')).toBe('store');
        expect(audienceOf('both')).toBe('store');
        expect(audienceOf('services')).toBe('services');
        expect(audienceOf(null)).toBe('neutral');
        expect(audienceOf(undefined)).toBe('neutral');
        expect(speaksServices('services')).toBe(true);
        expect(speaksServices('both')).toBe(false);
    });

    it('abre el paso pedido en ?paso= si existe; si no, donde quedó', () => {
        expect(initialStep({ ...STORE, current_step: 'agent' }, 'connect')).toBe('connect');
        expect(initialStep({ ...STORE, current_step: 'agent' }, 'otro')).toBe('agent');
        // El historial ya es parte de «Tu web»: los enlaces de antes siguen sirviendo.
        expect(initialStep({ ...STORE, current_step: 'channels' }, 'history')).toBe('connect');
        expect(initialStep({ ...STORE, current_step: 'channels' }, null)).toBe('channels');
        expect(previousStep(STORE, 'business')).toBeNull();
        expect(previousStep(STORE, 'done')).toBe('strategies');
        expect(previousStep(SERVICES, 'agent')).toBe('connect');
        expect(previousStep(SERVICES, 'connect')).toBe('channels');
    });

    it('la barra de pasos marca los anteriores como hechos y el que se ve como actual', () => {
        // Sin «Listo», como «3 de 6 pasos» del Inicio.
        expect(stepperStatuses(STORE, 'channels').map((s) => s.status)).toEqual(['done', 'done', 'current', 'todo', 'todo', 'todo']);
        expect(stepperStatuses(SERVICES, 'channels').map((s) => s.status)).toEqual(['done', 'current', 'todo', 'todo', 'todo', 'todo']);
        expect(stepPosition(SERVICES, 'agent')).toEqual({ current: 4, total: 6 });
        expect(stepPosition(SERVICES, 'done')).toBeNull();
        // Un paso hecho de verdad después del que se ve sale hecho, no pendiente (0.59.0).
        const agentDone = { steps: STORE.steps.map((s) => (s.key === 'agent' ? { ...s, done: true } : s)) };
        expect(stepperStatuses(agentDone, 'connect').map((s) => s.status)).toEqual(['done', 'current', 'todo', 'done', 'todo', 'todo']);
        expect(stepperStatuses(STORE, 'done').every((s) => s.status === 'done')).toBe(true);
    });

    it('«Tu agente aprende»: los temas del negocio y lo que se guarda al aprobar', () => {
        expect(profileTopics(false, [])).toEqual(['about', 'offer', 'shipping', 'payment_methods', 'hours']);
        expect(profileTopics(true, ['returns', 'offer'])).toEqual(['about', 'offer', 'hours', 'contact', 'payment_methods', 'returns']);
        const payload = agentApplyPayload({
            template: 'seller',
            profile: { about: 'Tienda de ropa', offer: ' ', hours: 'Lunes a sábado' },
            saved: { hours: 'Lunes a sábado' },
            faqs: [
                { question: '¿Envían?', answer: 'Sí, a todo el país.', source: 'web' },
                { question: '¿Fían?', answer: 'No.', source: 'chats' },
            ],
            faqOff: { '¿Fían?': true },
            questions: [
                { text: '¿Tienen tallas grandes?', key: null },
                { text: '¿Hacen factura?', key: null },
            ],
            answers: { '¿Tienen tallas grandes?': 'Sí, hasta la XXL.' },
            topicQuestions: [
                { text: '¿Qué vendes?', key: 'offer' },
                { text: '¿Cuál es tu horario?', key: 'hours' },
            ],
        });
        // Solo lo que cambió de la ficha; la pregunta respondida pasa a pregunta frecuente; lo vacío queda para después.
        expect(payload).toEqual({
            template: 'seller',
            profile: { about: 'Tienda de ropa' },
            faqs: [
                { question: '¿Envían?', answer: 'Sí, a todo el país.' },
                { question: '¿Tienen tallas grandes?', answer: 'Sí, hasta la XXL.' },
            ],
            questions: [
                { text: '¿Hacen factura?', key: null },
                { text: '¿Qué vendes?', key: 'offer' },
            ],
        });
        expect(agentApplyPayload({ template: null, profile: {}, faqs: [], faqOff: {}, questions: [], answers: {} })).toEqual({});
    });

    it('«Pruébalo»: cuándo responde y el enlace a tu WhatsApp', () => {
        expect(initialWhen(undefined)).toBe('always');
        expect(initialWhen({ enabled: true, mode: 'auto', when: 'out_of_hours' })).toBe('out_of_hours');
        expect(initialWhen({ enabled: false, mode: 'auto', when: 'no_reply' })).toBe('always');
        expect(waMeLink('+57 300 123 4567', 'Hola, ¿me das información?')).toBe('https://wa.me/573001234567?text=Hola%2C%20%C2%BFme%20das%20informaci%C3%B3n%3F');
        expect(waMeLink('123', 'Hola')).toBeNull();
        expect(waMeLink(null, 'Hola')).toBeNull();
    });

    it('el tipo de negocio y la vertical del paso 1', () => {
        expect(businessChoice('store', 'health')).toEqual({ business_type: 'store', vertical: 'store' });
        expect(businessChoice('services', 'health')).toEqual({ business_type: 'services', vertical: 'health' });
        expect(businessChoice('both', 'store')).toEqual({ business_type: 'both', vertical: null });
        expect(preselectedVertical({ vertical: null, suggested_vertical: 'health' })).toBe('health');
        expect(preselectedVertical({ vertical: null, suggested_vertical: 'store' })).toBeNull();
        expect(preselectedVertical({ vertical: 'education', suggested_vertical: 'health' })).toBe('education');
    });

    it('lo que falta para una estrategia se resuelve en su paso del asistente', () => {
        expect(stepForRequirement('channel')).toBe('channels');
        expect(stepForRequirement('whatsapp')).toBe('channels');
        expect(stepForRequirement('store')).toBe('connect');
        expect(stepForRequirement('history')).toBeNull();
    });

    it('la línea de tiempo quita «Hoy:» y empieza con mayúscula', () => {
        expect(timelineText('Hoy: tu web ya nos cuenta qué pasa.')).toBe('Tu web ya nos cuenta qué pasa.');
        expect(timelineText('Este mes: el Inicio te muestra todo.')).toBe('El Inicio te muestra todo.');
        expect(timelineText('Sin prefijo')).toBe('Sin prefijo');
    });
});
