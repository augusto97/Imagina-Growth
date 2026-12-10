import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { agentChipState, aiUnavailableNotice, aiUnavailableReason } from './aiUnavailable';

/* Sin IA el agente no aparece «Responde» y el aviso dice el motivo con su acción (0.26.1, E9). */

describe('el agente sin IA', () => {
    it('lee el motivo del hub; lo desconocido o vacío cuenta como apagada', () => {
        expect(aiUnavailableReason('plan')).toBe('plan');
        expect(aiUnavailableReason('budget')).toBe('budget');
        expect(aiUnavailableReason(null)).toBe('disabled');
        expect(aiUnavailableReason('otra')).toBe('disabled');
    });

    it('al administrador de la plataforma lo lleva a sus ajustes de IA; a los demás les dice a quién pedírselo', () => {
        expect(aiUnavailableNotice('disabled', true)).toEqual({
            body: 'agent.aiUnavailable.disabledAdmin',
            action: { to: 'plataforma?pestana=ajustes&seccion=ai', label: 'agent.aiUnavailable.goSettings' },
        });
        const client = aiUnavailableNotice('disabled', false);
        expect(client.action).toBeNull();
        expect(i18n.t(client.body)).toMatch(/Pídele al administrador de la plataforma/);
        // Nunca la clave de Anthropic a un cliente.
        for (const reason of ['disabled', 'plan', 'budget']) {
            expect(i18n.t(aiUnavailableNotice(reason, false).body)).not.toMatch(/Anthropic|clave/);
        }
        expect(i18n.t('agent.notices.noAi')).not.toMatch(/Anthropic/);
    });

    it('sin IA en el plan o sin cupo, a «Ver tu plan»', () => {
        expect(aiUnavailableNotice('plan', false).action).toEqual({ to: 'facturacion', label: 'agent.aiUnavailable.goPlan' });
        expect(aiUnavailableNotice('budget', true).body).toBe('agent.aiUnavailable.budget');
    });

    it('la ficha de la bandeja: «Sin IA» en lugar de «Responde»', () => {
        expect(agentChipState(undefined, true)).toBeNull();
        expect(agentChipState({ enabled: false, default_mode: 'auto' }, false)).toBe('off');
        expect(agentChipState({ enabled: true, default_mode: 'off' }, true)).toBe('off');
        expect(agentChipState({ enabled: true, default_mode: 'auto' }, true)).toBe('auto');
        expect(agentChipState({ enabled: true, default_mode: 'auto' }, false)).toBe('noAi');
        expect(i18n.t('inbox.agentState.noAi')).toBe('Sin IA');
    });
});
