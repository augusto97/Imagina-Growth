import { describe, expect, it } from 'vitest';
import { nextStep, progressRatio, shouldOffer, stepOrder, summarizeActivation, waiting } from './api';
import type { Onboarding, OnboardingStep } from './types';

const steps = (overrides: Partial<Record<OnboardingStep['key'], Partial<OnboardingStep>>> = {}): OnboardingStep[] =>
    (
        [
            { key: 'business', done: false },
            { key: 'connect', done: false, site_id: null, pending: false, history: { done: false, status: null, progress: null, site_id: null }, learned: null },
            { key: 'channels', done: false, channels: { whatsapp: null, email: null } },
            { key: 'agent', done: false, available: true },
            { key: 'try', done: false, available: true },
            { key: 'strategies', done: false, active: [] },
            { key: 'done', done: false },
        ] as OnboardingStep[]
    ).map((s) => ({ ...s, ...(overrides[s.key] ?? {}) }) as OnboardingStep);

const state = (overrides: Partial<Onboarding> = {}): Pick<Onboarding, 'steps' | 'current_step' | 'status' | 'progress'> => ({
    steps: steps(),
    current_step: 'business',
    status: 'not_started',
    progress: { completed: 0, total: 5 },
    ...overrides,
});

describe('asistente de configuración', () => {
    it('espera sola mientras el sitio se conecta o corre la importación', () => {
        expect(waiting(undefined)).toBe(false);
        expect(waiting(state())).toBe(false);
        expect(waiting(state({ current_step: 'connect' }))).toBe(true);
        const imported = { done: true, history: { done: true, status: 'completed', progress: 1, site_id: 'st_1' } } as Partial<OnboardingStep>;
        expect(waiting(state({ current_step: 'connect', steps: steps({ connect: imported }) }))).toBe(false);
        const importing = { done: true, history: { done: false, status: 'running', progress: 0.4, site_id: 'st_1' } } as Partial<OnboardingStep>;
        expect(waiting(state({ current_step: 'agent', steps: steps({ connect: importing }) }))).toBe(true);
        // Recién conectada: espera a que la web empiece a mandar su historial (solo mientras se ve ese paso).
        const fresh = { done: true, history: { done: false, status: null, progress: null, site_id: null } } as Partial<OnboardingStep>;
        expect(waiting(state({ current_step: 'connect', steps: steps({ connect: fresh }) }))).toBe(true);
        expect(waiting(state({ current_step: 'agent', steps: steps({ connect: fresh }) }))).toBe(false);
    });

    it('avanza en el orden que da el servidor y termina en «Listo»', () => {
        const s = state();
        expect(nextStep(s, 'business')).toBe('connect');
        expect(nextStep(s, 'channels')).toBe('agent');
        expect(nextStep(s, 'agent')).toBe('try');
        expect(nextStep(s, 'try')).toBe('strategies');
        expect(nextStep(s, 'done')).toBe('done');
        // Servicios: WhatsApp antes que la web.
        const services = state({ steps: [s.steps[0], s.steps[2], s.steps[1], ...s.steps.slice(3)] as OnboardingStep[] });
        expect(stepOrder(services)).toEqual(['business', 'channels', 'connect', 'agent', 'try', 'strategies', 'done']);
        expect(nextStep(services, 'business')).toBe('channels');
        expect(nextStep(services, 'connect')).toBe('agent');
    });

    it('progreso y cuándo ofrecerlo', () => {
        expect(progressRatio(state({ progress: { completed: 2, total: 5 } }))).toBe(0.4);
        expect(progressRatio(state({ progress: { completed: 0, total: 0 } }))).toBe(0);
        expect(shouldOffer(state())).toBe(true);
        expect(shouldOffer(state({ status: 'skipped' }))).toBe(false);
        expect(shouldOffer(state({ status: 'completed' }))).toBe(false);
    });

    it('resume lo que quedó prendido y lo que pide algo antes', () => {
        const summary = summarizeActivation([
            { key: 'abandoned_cart', result: 'activated' },
            { key: 'second_purchase', result: 'already_active' },
            { key: 'appointment_reminders', result: 'needs_setup', message: 'Crea un servicio' },
        ]);
        expect(summary.on).toEqual(['abandoned_cart', 'second_purchase']);
        expect(summary.pending.map((p) => p.key)).toEqual(['appointment_reminders']);
    });
});
