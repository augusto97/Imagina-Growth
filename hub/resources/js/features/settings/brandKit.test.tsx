import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { BrandKitCard } from './BrandKitCard';
import { type BrandKit, canUseWebLogo, kitNotice, logoFileProblem, normalizeHex, swatches } from './brandKit';

const detected = (patch: Partial<NonNullable<BrandKit['detected']>> = {}): NonNullable<BrandKit['detected']> => ({
    url: 'https://tienda.co/',
    at: '2026-12-11T10:00:00Z',
    status: 'ok',
    color: '#E11D48',
    colors: ['#E11D48', '#0F766E', '#2563EB'],
    logo_url: 'https://tienda.co/logo.png',
    logo_source: 'custom_logo',
    applied: ['color', 'logo'],
    reviewed: false,
    running: false,
    ...patch,
});

const kit = (patch: Partial<BrandKit> = {}): BrandKit => ({
    color: '#E11D48',
    text: '#FFFFFF',
    logo_url: 'https://growth.test/marca/negocio/logo-aaaaaaaaaaaaaaaaaaaaaaaa.png',
    logo_uploaded: true,
    logo_typed: '',
    detected: detected(),
    ...patch,
});

describe('kit de marca: lógica', () => {
    it('normaliza un color completo y descarta lo demás', () => {
        expect(normalizeHex(' #e11d48 ')).toBe('#E11D48');
        expect(normalizeHex('#e11')).toBeNull();
        expect(normalizeHex('rojo')).toBeNull();
        expect(normalizeHex(null)).toBeNull();
    });

    it('avisa mientras lee, cuando hay algo de la web por revisar y cuando la lectura falló', () => {
        expect(kitNotice(undefined)).toBe('none');
        expect(kitNotice(kit({ detected: null }))).toBe('none');
        expect(kitNotice(kit({ detected: detected({ running: true }) }))).toBe('running');
        expect(kitNotice(kit())).toBe('review');
        expect(kitNotice(kit({ detected: detected({ reviewed: true }) }))).toBe('none');
        expect(kitNotice(kit({ detected: detected({ applied: [], status: 'failed' }) }))).toBe('failed');
        // Leyó pero no llenó nada (ya tenía su marca): nada que preguntar.
        expect(kitNotice(kit({ detected: detected({ applied: [] }) }))).toBe('none');
    });

    it('ofrece los colores de la web sin el que ya está y el logo de la web solo si no subió uno', () => {
        expect(swatches(kit(), '#E11D48')).toEqual(['#0F766E', '#2563EB']);
        expect(swatches(kit({ detected: null }), null)).toEqual([]);
        expect(canUseWebLogo(kit())).toBe(false);
        expect(canUseWebLogo(kit({ logo_uploaded: false }))).toBe(true);
        expect(canUseWebLogo(kit({ logo_uploaded: false, detected: detected({ logo_url: null }) }))).toBe(false);
    });

    it('revisa el archivo antes de subirlo: nada de SVG ni de más de 2 MB', () => {
        expect(logoFileProblem({ type: 'image/png', size: 10_000 })).toBeNull();
        expect(logoFileProblem({ type: 'image/webp', size: 10_000 })).toBeNull();
        expect(logoFileProblem({ type: 'image/svg+xml', size: 1_000 })).toBe('type');
        expect(logoFileProblem({ type: 'application/pdf', size: 1_000 })).toBe('type');
        expect(logoFileProblem({ type: 'image/jpeg', size: 3 * 1024 * 1024 })).toBe('size');
    });
});

describe('kit de marca: tarjeta', () => {
    afterEach(cleanup);

    function renderCard(data: BrandKit, abilities: string[] = ['viewDashboards', 'manageWorkspace']) {
        const workspace = { id: 'ws_1', name: 'Pinturas', abilities, connections: { site: 'connected', channels: [] } } as unknown as Workspace;
        const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;
        const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
        client.setQueryData(['ws', 'ws_1', 'brand-kit'], data);
        return render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <BrandKitCard />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
    }

    it('muestra «Tomado de tu web» con Confirmar y Cambiar, el logo y la paleta', () => {
        renderCard(kit());
        expect(screen.getByText('Tomamos tu logo y tus colores de tu web')).toBeTruthy();
        expect(screen.getByText(/tienda\.co/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Sí, es mi marca' })).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Cambiar' })).toBeTruthy();
        expect(screen.getByAltText('Logo de tu negocio').getAttribute('src')).toContain('/marca/negocio/');
        expect(screen.getByRole('button', { name: 'Usar #0F766E' })).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Volver a leer de mi web' })).toBeTruthy();
    });

    it('sin permiso para cambiarla no ofrece botones', () => {
        renderCard(kit({ detected: null, logo_uploaded: false, logo_url: '' }), ['viewDashboards']);
        expect(screen.getByText('Todavía no tienes logo')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Guardar el color' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Volver a leer de mi web' })).toBeNull();
    });
});
