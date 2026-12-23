import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { formatMoney } from '@/lib/format';

/* Textos del perfil con el formato del resto de la app (0.26.1, E21). */

describe('nombres de canal y montos en dólares', () => {
    it('«Escribir por …» nombra el canal del chat como en la bandeja, también Messenger y el chat de la web', () => {
        const write = (channel: string) => i18n.t('contacts.actions.write', { channel: i18n.t(`contacts.chatChannels.${channel}`) });
        expect(write('messenger')).toBe('Escribir por Messenger');
        expect(write('instagram')).toBe('Escribir por Instagram');
        expect(write('web')).toBe('Escribir por el chat de la web');
    });

    it('un monto en dólares va con el formato de la app', () => {
        expect(formatMoney(0.25, 'USD', 'es-CO')).not.toContain('0.25');
    });
});
