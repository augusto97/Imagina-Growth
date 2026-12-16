import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { absoluteUrl, cleanLine, displayUrl, drawPoster, posterCss, posterFrom, qrSizeMm, sampleQrSvg, urlFits, type PosterInput } from './poster';
import { QrShare } from './QrShare';
import { WhatsAppLinksPage } from './WhatsAppLinksPage';

const printPoster = vi.hoisted(() => vi.fn<(...args: unknown[]) => Promise<void>>());
vi.mock('./poster', async (importOriginal) => ({ ...(await importOriginal<typeof import('./poster')>()), printPoster }));

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'sonrisa',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageServices'],
    requires_two_factor: false,
    brand_kit: { color: '#0e7490' },
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode, ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const input = (over: Partial<PosterInput> = {}): PosterInput => ({
    title: 'Escríbenos por WhatsApp',
    hint: 'Escanea el código',
    business: 'Clínica Sonrisa',
    url: 'https://growth.imagina.cloud/p/abc/valoracion',
    showUrl: true,
    paper: 'letter',
    qrSrc: '/api/w/ws_1/capture/whatsapp-links/wl_1/qr?format=svg',
    logoUrl: 'https://cdn.sonrisa.co/logo.png',
    color: '#0e7490',
    ...over,
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    printPoster.mockReset().mockResolvedValue(undefined);
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('cartel para imprimir: reglas', () => {
    it('limpia los textos, deja el enlace legible y solo si cabe', () => {
        expect(cleanLine('  Escanea\n  y   escríbenos ', 60)).toBe('Escanea y escríbenos');
        expect(displayUrl('https://growth.imagina.cloud/p/abc/')).toBe('growth.imagina.cloud/p/abc');
        expect(urlFits('https://growth.imagina.cloud/p/abc/valoracion')).toBe(true);
        expect(urlFits(`https://wa.me/573001112233?text=${'Hola '.repeat(20)}`)).toBe(false);

        const long = posterFrom(input({ url: `https://wa.me/573001112233?text=${'x'.repeat(80)}` }), 'Escanea');
        expect(long.url).toBeNull();
        expect(posterFrom(input({ showUrl: false }), 'Escanea').url).toBeNull();
        expect(posterFrom(input(), 'Escanea').url).toBe('growth.imagina.cloud/p/abc/valoracion');
    });

    it('usa el título de fábrica si se borra, valida el color y el logo, y ajusta el QR a la hoja', () => {
        const poster = posterFrom(input({ title: '   ', color: 'rojo', logoUrl: 'javascript:alert(1)' }), 'Escanea y escríbenos');
        expect(poster.title).toBe('Escanea y escríbenos');
        expect(poster.color).toBeNull();
        expect(poster.logoUrl).toBeNull();
        expect(posterFrom(input(), 'x').color).toBe('#0E7490');
        expect(qrSizeMm('letter')).toBe(134);
        expect(qrSizeMm('half')).toBe(87);
        expect(posterCss(posterFrom(input({ paper: 'half' }), 'x'))).toContain('@page { size: 139.7mm 215.9mm; margin: 0; }');
        expect(posterCss(posterFrom(input({ paper: 'a4' }), 'x'))).toContain('@page { size: A4; margin: 0; }');
        expect(absoluteUrl('/api/w/ws_1/qr?format=svg', 'https://growth.imagina.cloud/w/ws_1/leads')).toBe('https://growth.imagina.cloud/api/w/ws_1/qr?format=svg');
    });

    it('dibuja la hoja con texto plano (nunca HTML) y espera el logo y el QR', () => {
        const doc = document.implementation.createHTMLDocument('');
        const images = drawPoster(doc, posterFrom(input({ title: '<img src=x onerror=alert(1)>Promo' }), 'x'), { qrAlt: 'Código QR' });

        expect(doc.querySelector('h1')?.textContent).toBe('<img src=x onerror=alert(1)>Promo');
        expect(doc.querySelectorAll('img')).toHaveLength(2);
        expect(images.map((i) => i.className)).toEqual(['logo', 'qr']);
        expect(doc.querySelector('.qr')?.getAttribute('alt')).toBe('Código QR');
        expect(doc.querySelector('.url')?.textContent).toBe('growth.imagina.cloud/p/abc/valoracion');
        expect(doc.querySelector('.business')?.textContent).toBe('Clínica Sonrisa');
        expect(doc.head.querySelector('style')?.textContent).toContain('@page { size: letter; margin: 0; }');
        expect(doc.title).toBe('<img src=x onerror=alert(1)>Promo');
    });
});

describe('cartel para imprimir: pantalla', () => {
    it('abre el cartel desde «Compartir», cambia los textos en la vista previa e imprime con la marca del negocio', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ color: '#0E7490', text: '#FFFFFF', logo_url: 'https://cdn.sonrisa.co/logo.png', logo_uploaded: true, logo_typed: '', detected: null });
        const user = userEvent.setup();
        render(
            wrap(
                <QrShare
                    url="https://growth.imagina.cloud/p/abc/valoracion"
                    qr={{ svg: '/api/w/ws_1/qr?format=svg', png: '/api/w/ws_1/qr?format=png' }}
                    name="Mostrador"
                    linkLabel="Enlace"
                    posterTitle="Escríbenos por WhatsApp"
                    posterHint="Escanea el código y te respondemos."
                />,
            ),
        );

        await user.click(screen.getByRole('button', { name: 'Cartel para imprimir' }));
        const dialog = await screen.findByRole('dialog');
        const preview = within(dialog).getByTestId('poster-preview');
        expect(within(preview).getByText('Escríbenos por WhatsApp')).toBeTruthy();
        expect(within(preview).getByText('Clínica Sonrisa')).toBeTruthy();
        expect(within(preview).getByText('growth.imagina.cloud/p/abc/valoracion')).toBeTruthy();

        const title = within(dialog).getByLabelText('Título');
        await user.clear(title);
        await user.type(title, 'Agenda tu valoración');
        expect(within(preview).getByText('Agenda tu valoración')).toBeTruthy();

        await user.click(within(dialog).getByRole('radio', { name: 'Media carta' }));
        await user.click(within(dialog).getByRole('switch', { name: /Poner el enlace/ }));
        expect(within(preview).queryByText('growth.imagina.cloud/p/abc/valoracion')).toBeNull();
        await within(dialog).findByRole('switch', { name: 'Poner el logo de tu negocio' });

        await user.click(within(dialog).getByRole('button', { name: 'Imprimir' }));
        expect(printPoster).toHaveBeenCalledTimes(1);
        const [poster, labels] = printPoster.mock.calls[0] as [Record<string, unknown>, { qrAlt: string }];
        expect(poster).toMatchObject({
            title: 'Agenda tu valoración',
            hint: 'Escanea el código y te respondemos.',
            business: 'Clínica Sonrisa',
            paper: 'half',
            url: null,
            color: '#0E7490',
            logoUrl: 'https://cdn.sonrisa.co/logo.png',
            qrSrc: '/api/w/ws_1/qr?format=svg',
        });
        expect(labels.qrAlt).toBe('Código QR de Mostrador');
    });

    it('con un enlace muy largo no ofrece ponerlo y lo dice', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ color: null, text: null, logo_url: '', logo_uploaded: false, logo_typed: '', detected: null });
        const user = userEvent.setup();
        render(
            wrap(
                <QrShare
                    url={`https://wa.me/573001112233?text=${encodeURIComponent('Hola, quiero información de la valoración gratis. Código QR-MOSTRADOR')}`}
                    qr={{ svg: '/qr.svg?x=1', png: '/qr.png?x=1' }}
                    name="Mostrador"
                    linkLabel="Enlace"
                />,
            ),
        );
        await user.click(screen.getByRole('button', { name: 'Cartel para imprimir' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).queryByRole('switch', { name: /Poner el enlace/ })).toBeNull();
        expect(within(dialog).getByText(/El enlace es muy largo/)).toBeTruthy();
        expect(within(within(dialog).getByTestId('poster-preview')).getByText('Escanea y escríbenos')).toBeTruthy();
        expect(within(dialog).queryByRole('switch', { name: 'Poner el logo de tu negocio' })).toBeNull();
    });
});

describe('WhatsApp con QR sin QR todavía (0.61.0)', () => {
    it('el QR de ejemplo es un SVG que siempre sale igual, con los cuadros de las esquinas', () => {
        const qr = sampleQrSvg();
        expect(qr.startsWith('data:image/svg+xml;utf8,')).toBe(true);
        expect(sampleQrSvg()).toBe(qr);
        const svg = decodeURIComponent(qr.slice('data:image/svg+xml;utf8,'.length));
        // Esquina de arriba a la izquierda: borde lleno, anillo vacío, centro lleno.
        expect(svg).toContain('<rect x="2" y="2" width="1" height="1"/>');
        expect(svg).not.toContain('<rect x="3" y="3" width="1" height="1"/>');
        expect(svg).toContain('<rect x="5" y="5" width="1" height="1"/>');
    });

    it('muestra el cartel y el mensaje de ejemplo, y una idea llena el QR nuevo', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.includes('/whatsapp-links') ? { data: [], from: '2026-11-16' } : { whatsapp_number: '+57 300 000 0000', whatsapp_accounts: [] }),
        );
        render(wrap(<WhatsAppLinksPage />, { ...workspace, abilities: [...workspace.abilities, 'manageMarketing'] }));
        expect(await screen.findByText('Convierte tu local en una fuente de clientes')).toBeInTheDocument();
        expect(screen.getByText('Ejemplo')).toBeInTheDocument();
        expect(screen.getByRole('figure', { name: 'Cartel de ejemplo para imprimir' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /Vitrina o fachada/ }));
        const sheet = await screen.findByRole('dialog');
        expect(within(sheet).getByLabelText('Dónde lo vas a poner')).toHaveValue('QR de la vitrina');
        expect(within(sheet).getByLabelText('Mensaje con el que te escriben')).toHaveValue('Hola, vi su vitrina y quiero saber más');
    });
});

