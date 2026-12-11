import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { REVIEW_SHORTCODES, summaryNote } from './logic';
import { SettingsTab } from './SettingsTab';
import type { ReviewSettings, ReviewSettingsResponse, ReviewStorefrontOptions } from './types';

/*
 * «Reseñas que venden» (0.34.0, W10 y W12): los interruptores del resumen con IA y de «Escribir reseña», lo que se dice
 * del resumen según la IA y las reseñas, el aviso del plugin anterior al 0.1.12 y los códigos para copiar.
 */

const workspace = {
    id: 'ws_1', name: 'Pinturas del Eje', slug: 'eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageMarketing'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const settings: ReviewSettings = {
    request: {
        enabled: false, trigger: 'completed', days: 7, category_days: [], channels: ['email'], email_template_id: null, whatsapp_template_id: null,
        sms_template_id: null, skip_reviewed: true, kind: 'marketing', reclassify_reason: null, link_days: 60,
    },
    moderation: { mode: 'manual' },
    google_review_url: null,
    publish_to_store: true,
    reply_author: null,
    storefront: { ai_summary: true, write: true },
};
const storefront = (over: Partial<ReviewStorefrontOptions> = {}): ReviewStorefrontOptions => ({ plugin: { version: '0.1.12', old_sites: [] }, ai_available: true, summaries: 2, min_reviews: 3, ...over });
const response = (over: Partial<ReviewStorefrontOptions> = {}, s: ReviewSettings = settings): ReviewSettingsResponse => ({
    settings: s,
    options: { templates: { email: [], whatsapp: [], sms: [] }, categories: [], loyalty_active: false, rewards: { review: 0, media: 0 }, photos_supported: true, can_reclassify: true, storefront: storefront(over) },
});

let calls: { url: string; method: string; body: unknown }[] = [];
let current: ReviewSettingsResponse;

beforeEach(() => {
    calls = [];
    current = response();
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            calls.push({ url, method: init?.method ?? 'GET', body });
            const out = body ? { ...current, settings: body as ReviewSettings } : current;
            return Promise.resolve(new Response(JSON.stringify(out), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <SettingsTab />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('reseñas que venden', () => {
    it('dice qué pasa con el resumen según el interruptor, la IA y las reseñas', () => {
        expect(summaryNote(false, storefront())).toBe('off');
        expect(summaryNote(true, storefront({ ai_available: false }))).toBe('noAi');
        expect(summaryNote(true, storefront({ summaries: 0 }))).toBe('waiting');
        expect(summaryNote(true, storefront())).toBe('ready');
        expect(REVIEW_SHORTCODES.map((s) => s.code)).toContain('[igr_reviews layout="carousel"]');
    });

    it('apaga «Escribir reseña» y lo guarda con los demás ajustes', async () => {
        show();
        expect(await screen.findByText('En la ficha del producto')).toBeTruthy();
        expect(screen.getByText('2 productos ya muestran su resumen.')).toBeTruthy();
        await userEvent.click(screen.getByRole('switch', { name: 'Botón «Escribir reseña»' }));
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PUT')).toBe(true));
        const put = calls.find((c) => c.method === 'PUT');
        expect((put?.body as ReviewSettings).storefront).toEqual({ ai_summary: true, write: false });
    });

    it('sin IA lo dice y con un plugin anterior avisa qué sitios actualizar', async () => {
        current = response({ ai_available: false, plugin: { version: '0.1.12', old_sites: [{ id: 'st_1', name: 'Tienda Eje', plugin_version: '0.1.10' }] } });
        show();
        expect(await screen.findByText('La IA no está disponible en tu cuenta: los resúmenes se escriben cuando vuelva.')).toBeTruthy();
        expect(screen.getByText('Actualiza el plugin a la 0.1.12')).toBeTruthy();
        expect(screen.getByText('Tienda Eje (versión 0.1.10)')).toBeTruthy();
    });

    it('muestra dónde aparecen las reseñas con los códigos para copiar', async () => {
        show();
        expect(await screen.findByText('Dónde aparecen en tu tienda')).toBeTruthy();
        expect(screen.getByDisplayValue('[igr_reviews]')).toBeTruthy();
        expect(screen.getByDisplayValue('[igr_reviews layout="badge"]')).toBeTruthy();
    });
});
