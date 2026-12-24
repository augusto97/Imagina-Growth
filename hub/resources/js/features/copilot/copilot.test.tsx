import { cleanup, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import es from '@/locales/es-CO/copilot.json';
import { copilotError } from './CopilotDialog';
import { FlowProposalView, triggerLabel } from './ProposalViews';
import type { FlowDraft, FlowProposal } from './types';

const proposal: FlowProposal = {
    name: 'Nadie contesta', description: null, trigger: { type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' } }, trigger_segment: null, trigger_text: 'Cuando nadie de tu equipo conteste un chat en 30 minutos, contando solo tu horario',
    goal: null, reentry_policy: { mode: 'always' }, steps: [{ id: 'n1', type: 'assign_agent', label: 'Asignar el chat' }], pending_whatsapp: [], warnings: [], summary: 'Pasa el chat a otra persona.', summary_source: 'ai',
};

describe('copiloto', () => {
    it('una que empieza cuando algo no pasa se lee en una frase (0.93.0)', async () => {
        await i18n.changeLanguage('es-CO');
        render(<FlowProposalView draft={{ proposal } as FlowDraft} />);
        expect(screen.getByText('Cuando nadie de tu equipo conteste un chat en 30 minutos, contando solo tu horario')).toBeTruthy();
        expect(document.body.textContent).not.toMatch(/watch|Empieza con/);
        cleanup();
    });

    it('lo que pasa, las fechas y la meta salen con su nombre, nunca con la clave', async () => {
        await i18n.changeLanguage('es-CO');
        const show = (trigger: FlowProposal['trigger']) => {
            render(<FlowProposalView draft={{ proposal: { ...proposal, trigger, trigger_text: null, goal: { event: 'order.paid' } } } as FlowDraft} />);
            const text = document.body.textContent;
            cleanup();
            return text;
        };
        const paid = show({ type: 'event', event: 'cart.abandoned' });
        expect(paid).toContain(`Cuando ocurre «${i18n.t('flows.events.cart_abandoned')}»`);
        expect(paid).toContain(`Meta: ${i18n.t('flows.events.order_paid')}`);
        expect(paid).not.toMatch(/cart[._]abandoned|order[._]paid/);
        expect(show({ type: 'date', attribute: 'birthday' })).toContain('Por fecha: Cumpleaños');
    });

    it('describe el disparador propuesto con claves que existen en español', () => {
        expect(triggerLabel({ type: 'segment', system_key: 'rfm_at_risk' })).toEqual(['copilot.trigger.segment', { segment: 'rfm_at_risk', on: 'entered' }]);
        expect(triggerLabel({ type: 'event', event: 'order.paid' })).toEqual(['copilot.trigger.event', { event: 'order.paid' }]);
        expect(triggerLabel({ type: 'says', phrase: 'pide que le devuelvan el dinero' })).toEqual(['copilot.trigger.saysTold', { phrase: 'pide que le devuelvan el dinero' }]);
        expect(triggerLabel({ type: 'says', phrase: 'garantía' })).toEqual(['copilot.trigger.says', { phrase: 'garantía' }]);
        expect(triggerLabel({ type: 'threshold' })[0]).toBe('copilot.trigger.other');
        for (const key of ['event', 'segment', 'date', 'says', 'saysTold', 'other'] as const) {
            expect(es.copilot.trigger[key]).toBeTruthy();
        }
    });

    it('muestra el mensaje del hub (IA no disponible o propuesta inválida con su detalle)', () => {
        expect(copilotError(new ApiError(503, 'unknown', 'La IA no está configurada.'), 'genérico')).toBe('La IA no está configurada.');
        expect(copilotError(new ApiError(422, 'validation', 'No hay propuesta válida.', { segment: 'El segmento no existe.' }), 'genérico')).toBe('No hay propuesta válida. El segmento no existe.');
        expect(copilotError(new Error('x'), 'genérico')).toBe('genérico');
    });
});
