import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useComposerText } from './chatBus';
import { ShipmentRow } from './ShipmentRow';
import { type ShipmentFacts, shipmentLine, shipmentMessage, shipmentTone } from './shipment';

/*
 * El envío del pedido en el perfil del chat (0.49.0): el chip, la guía, la novedad y «Poner en el mensaje» con el
 * enlace para seguirlo (lo manda quien atiende, no sale solo).
 */

const facts = (over: Partial<ShipmentFacts> = {}): ShipmentFacts => ({
    status: 'out_for_delivery',
    status_label: 'En reparto',
    carrier: 'Servientrega',
    tracking_number: 'SV 123',
    tracking_page: 'https://growth.test/envio/abc',
    carrier_url: null,
    detail: null,
    updated_at: '2026-12-10T10:00:00Z',
    delivered_at: null,
    ...over,
});

afterEach(cleanup);

describe('el envío en el chat', () => {
    it('el color, la línea y el texto para el cliente', () => {
        expect(shipmentTone('delivered')).toBe('success');
        expect(shipmentTone('exception')).toBe('warning');
        expect(shipmentTone('returned')).toBe('warning');
        expect(shipmentTone('canceled')).toBe('outline');
        expect(shipmentTone('in_transit')).toBe('info');
        expect(shipmentLine({ carrier: 'Servientrega', tracking_number: 'SV 123' })).toBe('Servientrega · SV 123');
        expect(shipmentLine({ carrier: ' ', tracking_number: 'SV 123' })).toBe('SV 123');
        expect(shipmentLine({ carrier: null, tracking_number: null })).toBe('');
        const words = { intro: 'Estado de tu envío:', follow: 'Síguelo aquí:' };
        expect(shipmentMessage(facts(), words)).toBe('Estado de tu envío: En reparto (Servientrega · SV 123). Síguelo aquí: https://growth.test/envio/abc');
        expect(shipmentMessage(facts({ carrier: null, tracking_number: null }), words)).toBe('Estado de tu envío: En reparto. Síguelo aquí: https://growth.test/envio/abc');
    });

    it('la fila pone el texto en el editor del chat y abre la página del envío', async () => {
        const user = userEvent.setup();
        const got = vi.fn();
        function Listener() {
            useComposerText('cnv_1', got);
            return null;
        }
        render(
            <>
                <Listener />
                <ShipmentRow conversationId="cnv_1" shipment={facts({ status: 'exception', status_label: 'Con novedad', detail: 'Nadie en casa' })} />
            </>,
        );
        expect(screen.getByText('Con novedad')).toBeTruthy();
        expect(screen.getByText('Nadie en casa')).toBeTruthy();
        expect(screen.getByRole('link', { name: /Ver envío/ }).getAttribute('href')).toBe('https://growth.test/envio/abc');
        await user.click(screen.getByRole('button', { name: 'Poner en el mensaje' }));
        expect(got).toHaveBeenCalledWith('Estado de tu envío: Con novedad (Servientrega · SV 123). Síguelo aquí: https://growth.test/envio/abc');
    });
});
