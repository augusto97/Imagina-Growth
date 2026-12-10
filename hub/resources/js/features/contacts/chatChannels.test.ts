import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { formatMoney } from '@/lib/format';

/* Textos del perfil y del estudio con el formato del resto de la app (0.26.1, E21). */

describe('nombres de canal y montos en dólares', () => {
    it('«Escribir por …» nombra el canal del chat como en la bandeja, también Messenger y el chat de la web', () => {
        const write = (channel: string) => i18n.t('contacts.actions.write', { channel: i18n.t(`contacts.chatChannels.${channel}`) });
        expect(write('messenger')).toBe('Escribir por Messenger');
        expect(write('instagram')).toBe('Escribir por Instagram');
        expect(write('web')).toBe('Escribir por el chat de la web');
    });

    it('el costo de la IA del estudio va en dólares con el formato de la app', () => {
        const amount = formatMoney(0.25, 'USD', 'es-CO');
        expect(amount).not.toContain('0.25');
        expect(i18n.t('agent.studio.overview.cost', { amount })).toBe(`Costo de la IA: ${amount}`);
    });
});
