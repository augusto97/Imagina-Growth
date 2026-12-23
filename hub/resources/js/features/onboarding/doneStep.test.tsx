import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { DoneStep } from './steps/DoneStep';
import type { Onboarding, OnboardingStepKey } from './types';

/* El cierre del asistente (0.84.0, P21): dice lo que falta y lleva a hacerlo; «quedó configurada» solo si es verdad. */

afterEach(cleanup);

function state(done: OnboardingStepKey[], agent = true): Onboarding {
    const keys: OnboardingStepKey[] = ['business', 'channels', 'connect', 'agent', 'try', 'strategies', 'done'];
    return {
        steps: keys.map((key) => ({ key, done: done.includes(key), ...(key === 'agent' || key === 'try' ? { available: agent } : {}), ...(key === 'strategies' ? { active: [] } : {}) })),
        recommended: [],
        timeline: [{ when: 'today', text: 'Hoy: tus estrategias quedan listas.' }],
    } as unknown as Onboarding;
}

function show(data: Onboarding) {
    const onGoTo = vi.fn();
    render(<DoneStep state={data} onBack={() => undefined} onFinish={() => undefined} onGoTo={onGoTo} busy={false} />);
    return onGoTo;
}

describe('el último paso del asistente', () => {
    it('con pasos pendientes no dice que quedó configurada: cuántos faltan y un botón para cada uno', async () => {
        const onGoTo = show(state(['business', 'connect']));
        expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('Ya puedes empezar');
        expect(screen.getByText(/Te faltan 4 pasos/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Hacerlo ahora: WhatsApp o tu correo' }));
        expect(onGoTo).toHaveBeenCalledWith('channels');
    });

    it('con todo hecho lo celebra y no ofrece nada más', () => {
        show(state(['business', 'channels', 'connect', 'agent', 'try', 'strategies']));
        expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('¡Listo! Tu cuenta quedó configurada');
        expect(screen.queryByRole('button', { name: /Hacerlo ahora/ })).toBeNull();
    });

    it('lo que el plan no trae no cuenta como pendiente', () => {
        show(state(['business', 'channels', 'connect', 'strategies'], false));
        expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('¡Listo! Tu cuenta quedó configurada');
        expect(screen.getAllByText('No está en tu plan')).toHaveLength(2);
    });
});
