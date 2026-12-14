import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { PLATFORM_GUIDES } from '@/features/guides/model';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { SettingsSectionCard } from './SettingsSectionCard';
import type { SettingField, SettingsSection } from './settings-api';

/* Páginas legales (0.42.0): la sección de Ajustes con las direcciones para Meta y Google, y las guías que las muestran. */

const t = i18n.getFixedT('es-CO');
const workspace = { id: 'ws_1', name: 'Café del Eje', locale: 'es-CO', currency: 'COP', abilities: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', email: 'admin@imagina.test', is_platform_admin: true }, workspaces: [workspace] } as unknown as Me;

function field(key: string, patch: Partial<SettingField> = {}): SettingField {
    return { key, type: 'text', options: null, min: null, max: null, generate: null, value: null, fallback: null, source: null, configured: false, hint: null, ...patch };
}

const base = 'https://growth.imagina.cloud/legal';
function legal(configured: boolean): SettingsSection {
    return {
        key: 'legal',
        fields: [field('company_name'), field('contact_email', { type: 'email' }), field('country', { type: 'enum', options: ['CO', 'MX', 'VE', 'other'] })],
        info: {
            configured,
            email: configured ? 'privacidad@imagina.cloud' : null,
            privacy_url: `${base}/privacidad`,
            terms_url: `${base}/terminos`,
            deletion_url: `${base}/borrado-de-datos`,
            deletion_callback_url: `${base}/meta/borrado`,
            pages: { privacy: `${base}/privacidad`, terms: `${base}/terminos`, deletion: `${base}/borrado-de-datos` },
        },
    };
}

function wrap(node: React.ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
        </QueryClientProvider>
    );
}

afterEach(() => cleanup());

describe('Páginas legales en Ajustes de la plataforma', () => {
    it('muestra las cuatro direcciones para copiar, los enlaces para verlas y la nota del abogado', () => {
        render(wrap(<SettingsSectionCard section={legal(true)} />));

        for (const url of [`${base}/privacidad`, `${base}/terminos`, `${base}/borrado-de-datos`, `${base}/meta/borrado`]) {
            expect(screen.getByText(url)).toBeVisible();
        }
        expect(screen.getByRole('link', { name: t('platformSettings.legal.view.privacy') })).toHaveAttribute('href', `${base}/privacidad`);
        expect(screen.getByRole('link', { name: t('platformSettings.legal.view.deletion') })).toHaveAttribute('rel', 'noopener noreferrer');
        expect(screen.getByText(t('platformSettings.legal.lawyer'))).toBeVisible();
        expect(screen.queryByText(t('platformSettings.legal.noEmail'))).toBeNull();
        expect(screen.getByText(t('platformSettings.options.legal.country.MX'))).toBeInTheDocument();
    });

    it('sin correo de contacto avisa que falta', () => {
        render(wrap(<SettingsSectionCard section={legal(false)} />));
        expect(screen.getByText(t('platformSettings.legal.noEmail'))).toBeVisible();
    });

    it('las guías de Meta y Google piden las direcciones legales donde se registran', () => {
        const meta = PLATFORM_GUIDES.meta.steps;
        expect(meta.find((s) => s.id === 'legal')?.values).toEqual(['privacy_url', 'terms_url', 'deletion_callback_url', 'deletion_url']);
        expect(meta.find((s) => s.id === 'app')?.values).toEqual(expect.arrayContaining(['privacy_url', 'terms_url', 'deletion_callback_url']));
        expect(PLATFORM_GUIDES.google.steps.find((s) => s.id === 'branding')?.values).toEqual(expect.arrayContaining(['privacy_url', 'terms_url']));
        for (const key of ['privacy_url', 'terms_url', 'deletion_url', 'deletion_callback_url']) {
            expect(i18n.exists(`guides.values.${key}`, { lng: 'es-CO' }), key).toBe(true);
        }
        // La guía ya no manda a publicarlas en otro sitio.
        expect(JSON.stringify(t('guides.platform.meta.before', { returnObjects: true }))).not.toContain('publícalas en el sitio de tu empresa');
    });
});
