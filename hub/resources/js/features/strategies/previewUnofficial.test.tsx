import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { StrategyPreview } from './StrategyPreview';

afterEach(cleanup);

describe('vista previa con solo un WhatsApp no oficial (0.28.0, M1)', () => {
    it('marca el recordatorio de WhatsApp «No sale por Imagina Whats» y deja el correo como está', () => {
        render(
            <StrategyPreview
                preview={{
                    kind: 'messages',
                    messages: [
                        { channel: 'whatsapp', template: 'wa_abandoned_cart_1', template_status: null, text: 'Hola Ana, dejaste algo en tu carrito.', blocked: 'unofficial' },
                        { channel: 'email', template: 'abandoned_cart_1', subject: 'Tu carrito te espera' },
                    ],
                }}
            />,
        );
        expect(screen.getByText(/No sale por Imagina Whats/)).toBeTruthy();
        expect(screen.queryByText(/Meta lo está revisando/)).toBeNull();
        expect(screen.getByText('Tu carrito te espera')).toBeTruthy();
    });

    it('sin la marca, un texto en revisión dice que Meta lo está revisando', () => {
        render(<StrategyPreview preview={{ kind: 'messages', messages: [{ channel: 'whatsapp', template: 'wa_abandoned_cart_1', template_status: 'PENDING', text: 'Hola' }] }} />);
        expect(screen.getByText(/Meta lo está revisando/)).toBeTruthy();
        expect(screen.queryByText(/No sale por Imagina Whats/)).toBeNull();
    });
});
