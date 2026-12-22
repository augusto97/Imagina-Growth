import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { CampaignHoldNotice } from './CampaignHold';
import type { CampaignDetail, CampaignHold } from './types';

/* Una campaña detenida por el canal, la plantilla o el plan (0.77.0): el motivo, quién la reanuda y dónde se arregla. */

const hold: CampaignHold = { reason: 'channel_problem', message: 'Meta no puede cobrarte los mensajes.', at: '2026-11-17T15:00:00Z', auto: true, ready: false };
const show = (over: Partial<CampaignHold> | null, status = 'paused') =>
    render(
        <MemoryRouter>
            <CampaignHoldNotice campaign={{ id: 'cmp_1', channel: 'whatsapp', status, hold: over === null ? null : { ...hold, ...over } } as unknown as CampaignDetail} workspaceId="ws_1" />
        </MemoryRouter>,
    );

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('El aviso de la campaña en pausa', () => {
    it('dice el motivo, que sigue sola y dónde se arregla', () => {
        show({});
        expect(screen.getByText('La campaña quedó en pausa')).toBeTruthy();
        expect(screen.getByText(/Meta no puede cobrarte los mensajes\. Los que faltan siguen pendientes y la campaña sigue sola/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Revisar el canal' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
    });

    it('la plantilla y el plan llevan a su pantalla, y sin seguir sola pide reanudarla', () => {
        show({ reason: 'template', auto: false });
        expect(screen.getByText(/cuando lo arregles, reanúdala/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver las plantillas' }).getAttribute('href')).toBe('/w/ws_1/canales/plantillas-whatsapp');
        cleanup();
        show({ reason: 'billing_suspended' });
        expect(screen.getByRole('link', { name: 'Ver el plan' }).getAttribute('href')).toBe('/w/ws_1/facturacion');
    });

    it('ya arreglada después de un día, invita a revisarla y reanudarla', () => {
        show({ auto: false, ready: true });
        expect(screen.getByText('Ya puedes reanudar la campaña')).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull();
    });

    it('la que pausó una persona no lleva aviso', () => {
        const { container } = show(null);
        expect(container.innerHTML).toBe('');
        cleanup();
        expect(show({}, 'sending').container.innerHTML).toBe('');
    });
});
