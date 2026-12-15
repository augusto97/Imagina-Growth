import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { ContactProfile } from '../api';
import type { Business } from '../business';
import { ProfileHeader } from './ProfileHeader';

/* El perfil del contacto (0.57.0): «Avisos del navegador» en el bloque de consentimiento, con navegador y sistema en palabras. */

const workspace = {
    id: 'ws_1',
    name: 'Tenis del Eje',
    slug: 'eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageContacts'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const store: Business = { store: true, services: false, servicesOnly: false, leads: false, vertical: null };
const services: Business = { store: false, services: true, servicesOnly: true, leads: true, vertical: null };

const profile = (push?: ContactProfile['push']): ContactProfile =>
    ({
        id: 'ct_1',
        name: 'Laura Gómez',
        first_name: 'Laura',
        last_name: 'Gómez',
        email: null,
        phone: null,
        pii_visible: true,
        relationship: null,
        city: null,
        region_code: null,
        country: 'CO',
        lifecycle_stage: null,
        tags: [],
        rfm: null,
        consents: { 'email.marketing': { status: 'granted', at: '2026-11-01' } },
        push,
    }) as unknown as ContactProfile;

beforeEach(() => {
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response(JSON.stringify({ data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } }))));
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(p: ContactProfile, business: Business) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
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

const badge = () => document.querySelector('[data-contact-push]');

describe('«Avisos del navegador» en el perfil', () => {
    it('dice en cuántos navegadores, cuáles, en qué sistema y desde cuándo', () => {
        show(
            profile({
                active: 2,
                browsers: [
                    { browser: 'chrome', platform: 'android', source: 'cart', since: '2026-12-10' },
                    { browser: 'brave', platform: 'windows', source: 'raro', since: '2026-12-12' },
                ],
            }),
            store,
        );
        const el = badge() as HTMLElement;
        expect(el.textContent).toContain('Avisos del navegador');
        expect(el.textContent).toMatch(/2 navegadores: Chrome en Android, desde el 10 .*dic.* 2026, aceptó en el carrito; Otro navegador en Windows, desde el 12 .*dic.* 2026$/);
        expect(el.querySelector('.lucide-bell-ring')).not.toBeNull();
    });

    it('en una tienda, sin suscripciones (o con un hub de antes), lo dice sin marcarlo', () => {
        show(profile(), store);
        const el = badge() as HTMLElement;
        expect(el.textContent).toContain('Avisos del navegador');
        expect(el.textContent).toContain('No recibe avisos del navegador');
    });

    it('un negocio de servicios no lo ve si no tiene ninguno', () => {
        show(profile({ active: 0, browsers: [] }), services);
        expect(badge()).toBeNull();
    });
});
