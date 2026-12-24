import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { followUpLine } from '@/features/inbox/followUp';
import { whyKey, type OneByOneItem } from '@/features/segments/oneByOne';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import type { ContactProfile } from '../api';
import type { Business } from '../business';
import { ProfileHeader } from './ProfileHeader';

/* Sin promociones mientras reclama (0.91.0): la ficha lo dice junto a los canales, y cada pantalla que muestra el motivo lo dice en palabras. */

const workspace = { id: 'ws_1', name: 'Tenis del Eje', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageContacts'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };
const business: Business = { store: false, services: true, servicesOnly: true, leads: false, vertical: null };
const profile = (paused?: ContactProfile['promos_paused']) =>
    ({ id: 'ct_1', name: 'Laura Gómez', email: null, phone: null, pii_visible: true, relationship: null, city: null, region_code: null, lifecycle_stage: null, tags: [], rfm: null, consents: { 'email.marketing': { status: 'granted', at: '2026-11-01' } }, promos_paused: paused }) as unknown as ContactProfile;

function show(p: ContactProfile) {
    render(
        <QueryClientProvider client={new QueryClient()}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <MemoryRouter>
                        <ProfileHeader profile={p} business={business} services={undefined} />
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

afterEach(cleanup);

describe('Sin promociones mientras reclama', () => {
    it('la ficha dice que tiene permiso, pero que ahora no, y por qué', () => {
        show(profile('open_case'));
        expect(screen.getByText('Correo')).toBeTruthy();
        expect(screen.getByText('Por ahora sin promociones: tiene un reclamo abierto')).toBeTruthy();
    });

    it('sin un reclamo no dice nada, tampoco con un hub de antes', () => {
        for (const paused of [null, undefined]) {
            show(profile(paused));
            expect(screen.queryByText(/Por ahora sin promociones/)).toBeNull();
            cleanup();
        }
    });

    it('el motivo se entiende en la campaña, la automatización, el chat, las reseñas, los avisos y «Escribirles uno a uno»', () => {
        for (const key of ['campaigns.reasons', 'inbox.followUp.reasons', 'reviews.requests.reasons', 'onsiteCommerce.reason', 'segments.oneByOne.why']) expect(i18n.exists(`${key}.open_case`), key).toBe(true);
        expect(i18n.t(followUpLine({ state: 'blocked', step: 1, total: 3, at: null, channel: null, via: null, paid: false, reason: 'open_case' }, 'whatsapp').reason ?? '')).toBe('tiene un reclamo abierto');
        const item = { sent: null, reach: { mode: 'template', reason: null }, policy: { status: 'deny', reason: 'open_case' } } as unknown as OneByOneItem;
        expect(i18n.t(whyKey(item) ?? '')).toContain('Tiene un reclamo abierto');
    });
});
