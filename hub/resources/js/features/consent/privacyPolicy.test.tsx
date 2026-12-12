import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { PrivacyPolicyGuide } from './PrivacyPolicyGuide';
import { contactProblem, defaultPurposes, policyLaw, policyProcessors, policySections, policyText, policyTitle, type PolicyInput } from './privacyPolicy';

/*
 * La política de privacidad guiada (0.34.0, revisión de módulos M13): un texto base con lo que hace la plataforma, por
 * país y según lo que el negocio usa, para revisar con un abogado. Los textos reales de es-CO: una clave que falta sale
 * tal cual y la prueba lo nota.
 */

const t = i18n.t.bind(i18n);

const input = (over: Partial<PolicyInput> = {}): PolicyInput => ({
    business: 'Moda Andina S.A.S.',
    platform: 'Imagina Growth',
    country: 'CO',
    contact: 'datos@modaandina.co',
    purposes: { whatsapp: true, email: true, sms: false, analytics: true, ads: false, ai: true },
    date: '2026-12-11',
    locale: 'es-CO',
    ...over,
});

const all = (sections: ReturnType<typeof policySections>) => sections.flatMap((s) => [s.title, ...s.paragraphs, ...(s.items ?? [])]).join('\n');

afterEach(cleanup);

describe('el texto de la política', () => {
    it('en Colombia cita la Ley 1581, la Ley 2300 y los plazos, con el responsable y su contacto', () => {
        const sections = policySections(t, input());
        const text = all(sections);
        expect(policyTitle(t, 'CO')).toBe('Política de tratamiento de datos personales');
        expect(sections.map((s) => s.key)).toEqual([
            'responsible',
            'data',
            'purposes',
            'consent',
            'processors',
            'transfer',
            'rights',
            'exercise',
            'retention',
            'validity',
        ]);
        expect(text).toContain('Moda Andina S.A.S. es responsable del tratamiento');
        expect(text).toContain('escríbenos a datos@modaandina.co');
        expect(text).toContain('Ley 1581 de 2012');
        expect(text).toContain('Superintendencia de Industria y Comercio');
        expect(text).toContain('Ley 2300 de 2023');
        expect(text).toContain('10 días hábiles');
        expect(text).toContain('fuera de Colombia');
        expect(text).toContain('Vigente desde el 11 de diciembre de 2026');
        expect(text).toContain('la plataforma Imagina Growth, operada por Imagina La Web S.A.S.');
        expect(all(policySections(t, input({ platform: 'Agencia Norte' })))).toContain('la plataforma Agencia Norte');
        // Ninguna clave sin texto.
        expect(text).not.toMatch(/consent\.policyGuide/);
    });

    it('solo nombra lo que el negocio marcó, con sus proveedores', () => {
        const base = all(policySections(t, input()));
        expect(base).toContain('por WhatsApp, solo si lo autorizas');
        expect(base).not.toContain('SMS');
        expect(base).not.toContain('TikTok');
        expect(base).toContain('Anthropic');
        expect(base).toContain('Amazon Web Services');
        const minimal = policySections(t, input({ purposes: { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false } }));
        expect(minimal.find((s) => s.key === 'processors')?.items).toEqual([t('consent.policyGuide.processor.hetzner')]);
        expect(minimal.find((s) => s.key === 'purposes')?.paragraphs).toHaveLength(1);
        expect(all(minimal)).not.toContain('las páginas que ves');
    });

    it('con llamadas de WhatsApp dice qué se guarda, que no se graban y nombra a Meta (0.35.0)', () => {
        const none = { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false };
        const withCalls = all(policySections(t, input({ purposes: none, calls: true })));
        expect(withCalls).toContain('No grabamos ni transcribimos las llamadas.');
        expect(withCalls).toContain(t('consent.policyGuide.processor.meta'));
        expect(all(policySections(t, input()))).not.toContain('No grabamos');
        expect(policyProcessors(none, true)).toEqual(['hetzner', 'meta']);
    });

    it('los proveedores según el uso: Meta con WhatsApp o anuncios; Google y TikTok solo con anuncios', () => {
        const none = { whatsapp: false, email: false, sms: false, analytics: false, ads: false, ai: false };
        expect(policyProcessors(none)).toEqual(['hetzner']);
        expect(policyProcessors({ ...none, ads: true })).toEqual(['hetzner', 'meta', 'google', 'tiktok']);
        expect(policyProcessors({ ...none, whatsapp: true, sms: true })).toEqual(['hetzner', 'meta', 'twilio']);
    });

    it('en México es el aviso de privacidad, con derechos ARCO y las finalidades secundarias', () => {
        const text = all(policySections(t, input({ country: 'MX' })));
        expect(policyTitle(t, 'MX')).toBe('Aviso de privacidad');
        expect(text).toContain('derechos ARCO');
        expect(text).toContain('son secundarias');
        expect(text).not.toContain('Ley 2300');
        expect(text).toContain('fuera de México');
    });

    it('en Venezuela cita el artículo 28 y para otro país no cita leyes', () => {
        expect(all(policySections(t, input({ country: 'VE' })))).toContain('artículo 28 de la Constitución');
        expect(policyTitle(t, 'VE')).toBe('Política de privacidad');
        const other = all(policySections(t, input({ country: 'PE' })));
        expect(policyLaw('PE')).toBe('other');
        expect(other).not.toMatch(/Ley|Constitución/);
        expect(other).toContain('15 días hábiles');
    });

    it('el contacto es un correo o un número', () => {
        expect(contactProblem('')).toBe('missing');
        expect(contactProblem('datos@tienda.co')).toBeNull();
        expect(contactProblem('+57 300 123 4567')).toBeNull();
        expect(contactProblem('(300) 123-4567')).toBeNull();
        expect(contactProblem('escríbenos')).toBe('invalid');
        expect(contactProblem('a@b')).toBe('invalid');
    });

    it('lo marcado al abrir: la IA solo si el plan la trae', () => {
        expect(defaultPurposes(null)).toMatchObject({ whatsapp: true, email: true, analytics: true, sms: false, ads: false, ai: true });
        expect(defaultPurposes(['inbox']).ai).toBe(false);
        expect(defaultPurposes(['ai_agent']).ai).toBe(true);
    });

    it('el texto para copiar lleva el título, las secciones y los proveedores con guiones', () => {
        const sections = policySections(t, input());
        const text = policyText('Política', sections);
        expect(text.startsWith('Política\n\nQuién es el responsable\n')).toBe(true);
        expect(text).toContain('\n- Hetzner');
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    legal_name: 'Moda Andina S.A.S.',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageWorkspace'],
    modules: ['inbox'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(children: ReactNode) {
    return (
        <TooltipProvider>
            <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
        </TooltipProvider>
    );
}

describe('PrivacyPolicyGuide', () => {
    it('pide el contacto, avisa que es un borrador para el abogado y arma el texto según lo marcado', async () => {
        const user = userEvent.setup();
        render(wrap(<PrivacyPolicyGuide emphasize />));
        await user.click(screen.getByRole('button', { name: 'Armar la política con una guía' }));
        const dialog = screen.getByRole('dialog');
        expect(within(dialog).getByText('Borrador para revisar con un abogado')).toBeTruthy();
        expect(within(dialog).getByLabelText<HTMLInputElement>('Nombre o razón social del responsable').value).toBe('Moda Andina S.A.S.');
        // Sin contacto no hay texto ni botón de copiar.
        expect(within(dialog).getByText('Completa el nombre y el contacto para ver el texto.')).toBeTruthy();
        expect(within(dialog).queryByRole('button', { name: 'Copiar el texto' })).toBeNull();
        await user.type(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'), 'nada');
        expect(within(dialog).getByText('Escribe un correo o un número de teléfono.')).toBeTruthy();
        await user.clear(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'));
        await user.type(within(dialog).getByLabelText('Correo o WhatsApp para temas de datos personales'), 'datos@modaandina.co');
        const preview = within(dialog).getByTestId('policy-preview');
        expect(within(preview).getByText('Política de tratamiento de datos personales')).toBeTruthy();
        // El plan no trae IA: el asistente no aparece hasta que se marca.
        expect(preview.textContent).not.toContain('Anthropic');
        await user.click(within(dialog).getByRole('switch', { name: 'Atender con un asistente de IA' }));
        expect(within(dialog).getByTestId('policy-preview').textContent).toContain('Anthropic');
        expect(within(dialog).getByRole('button', { name: 'Copiar el texto' })).toBeTruthy();
    });
});
