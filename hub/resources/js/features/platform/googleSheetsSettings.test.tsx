import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { GUIDE_LINKS, type GuideStep, PLATFORM_GUIDES, stepStatus, stepValues } from '@/features/guides/model';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { SettingsSectionCard } from './SettingsSectionCard';
import type { SettingField, SettingsSection } from './settings-api';

/* Google Sheets en Plataforma → Ajustes → Google (0.90.0): qué pueden hacer ya los negocios, qué falta y cómo se pone. */

const t = i18n.getFixedT('es-CO');
const workspace = { id: 'ws_1', name: 'Café del Eje', locale: 'es-CO', currency: 'COP', abilities: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', email: 'admin@imagina.test', is_platform_admin: true }, workspaces: [workspace] } as unknown as Me;

function field(key: string, patch: Partial<SettingField> = {}): SettingField {
    return { key, type: 'text', options: null, min: null, max: null, generate: null, value: null, fallback: null, source: null, configured: false, hint: null, ...patch };
}

const sites = ['https://growth.imagina.cloud/*', 'https://docs.google.com/*'];
function google(info: Partial<SettingsSection['info']> = {}, key = false): SettingsSection {
    return {
        key: 'google',
        fields: [field('client_id'), field('client_secret', { type: 'secret' }), field('picker_key', { type: 'secret', configured: key, source: key ? 'panel' : null }), field('project_number')],
        info: { configured: true, callback_url: 'https://growth.imagina.cloud/oauth/google/callback', picker: { ready: false, project: '123456789012' }, sheets_off: false, guide: { picker_sites: sites, google_project: '123456789012' }, ...info },
    };
}

function show(section: SettingsSection) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <SettingsSectionCard section={section} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
});
afterEach(() => cleanup());

describe('Google Sheets en los ajustes de la plataforma', () => {
    it('sin la clave dice qué ya funciona y qué falta, con el número del proyecto ya puesto', () => {
        show(google());
        expect(screen.getByText(t('platformSettings.google.sheets.key'))).toBeVisible();
        expect(screen.getByLabelText(t('platformSettings.fields.google.project_number.label'))).toHaveAttribute('placeholder', '123456789012, el de tu ID de cliente');
    });

    it('con la clave y sin el número lo pide, y con los dos dice que está lista', () => {
        show(google({ picker: { ready: false, project: null } }, true));
        expect(screen.getByText(t('platformSettings.google.sheets.project'))).toBeVisible();
        cleanup();
        show(google({ picker: { ready: true, project: '123456789012' } }, true));
        expect(screen.getByText(t('platformSettings.google.sheets.ready'))).toBeVisible();
    });

    it('si Google dijo que la API no está activada lo avisa y abre la guía en cómo se arregla', () => {
        show(google({ sheets_off: true }));
        expect(screen.getByText(t('platformSettings.google.sheets.offTitle'))).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: t('guides.ui.howToFix') }));
        const problem = screen.getByText('Ningún negocio puede guardar en sus hojas de Google');
        expect(problem).toBeVisible();
        expect(document.querySelector(`a[href="${GUIDE_LINKS.googleSheetsApi}?project=123456789012"]`)).not.toBeNull();
    });

    it('sin el cliente de Google no habla de las hojas', () => {
        show(google({ configured: false }));
        expect(screen.queryByText(t('platformSettings.google.sheets.key'))).toBeNull();
    });

    it('la guía trae el paso con las dos direcciones a las que se limita la clave', () => {
        const step = PLATFORM_GUIDES.google.steps.find((s) => s.id === 'sheets') as GuideStep;
        expect(stepValues(step, google()).map((v) => v.list)).toEqual([sites]);
        expect(stepStatus(step, google())).toBe('todo');
        expect(stepStatus(step, google({ picker: { ready: true, project: '1' } }))).toBe('done');
        expect(PLATFORM_GUIDES.google.steps.find((s) => s.id === 'project')?.links).toEqual(expect.arrayContaining(['googleSheetsApi', 'googleDriveApi']));
        expect(JSON.stringify(t('guides.platform.google.steps.sheets.body', { returnObjects: true }))).toContain('Google Picker API');
    });
});
