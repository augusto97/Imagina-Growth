import { render, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { loadTexts } from '@/lib/i18n';
import { TemplateIssues } from './TemplateIssues';
import type { TemplateIssue } from './types';

const pending: TemplateIssue = { variant: 'A', code: 'pending', name: 'Promo', message: 'Meta todavía está revisando la plantilla «Promo».' };

beforeAll(async () => {
    await loadTexts(['campaigns']);
});

describe('la plantilla de WhatsApp que Meta no aprobó, en la revisión de la campaña', () => {
    it('no pinta nada si todas están aprobadas', () => {
        const { container } = render(
            <MemoryRouter>
                <TemplateIssues issues={[]} workspaceId="ws_1" />
            </MemoryRouter>,
        );
        expect(container.textContent).toBe('');
    });

    it('dice el motivo en palabras y lleva a las plantillas', () => {
        const { container } = render(
            <MemoryRouter>
                <TemplateIssues issues={[pending]} workspaceId="ws_1" />
            </MemoryRouter>,
        );
        const alert = within(container).getByRole('alert');
        expect(alert.textContent).toContain('no se puede aprobar');
        expect(alert.textContent).toContain('Meta todavía está revisando la plantilla «Promo».');
        expect(alert.textContent).not.toContain('Variante');
        expect(within(container).getByRole('link').getAttribute('href')).toBe('/w/ws_1/plantillas');
    });

    it('con varias variantes dice cuál es cada una', () => {
        const { container } = render(
            <MemoryRouter>
                <TemplateIssues issues={[pending, { ...pending, variant: 'B', code: 'rejected', message: 'Meta rechazó la plantilla «Otra».' }]} workspaceId="ws_1" />
            </MemoryRouter>,
        );
        const text = within(container).getByRole('alert').textContent;
        expect(text).toContain('Variante A');
        expect(text).toContain('Variante B');
        expect(text).toContain('Meta rechazó la plantilla «Otra».');
    });
});
