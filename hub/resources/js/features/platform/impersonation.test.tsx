import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Impersonation } from '@/api/types';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { api, ApiError } from '@/lib/api';
import type { ClientMember } from './api';
import { ImpersonateButton, ImpersonateForm } from './ImpersonateForm';
import { BAR_HEIGHT, ImpersonationFrame } from './ImpersonationBar';
import {
    canImpersonate,
    firstName,
    IMPERSONATION_ENDED_FLAG,
    IMPERSONATION_MAX_HOURS,
    impersonationEndsAt,
    isImpersonationEnded,
    safePath,
    takeEndedFlag,
} from './impersonation';

/*
 * «Entrar como esta persona» (0.68.0, modulos.md M22): desde la ficha del cliente se entra a la cuenta de una persona con
 * un motivo, la página se carga completa como ella, la franja de arriba dice a quién se ve y «Volver a mi cuenta» regresa.
 */

const assign = vi.fn();

beforeEach(() => {
    assign.mockReset();
    vi.stubGlobal('location', {
        href: window.location.href,
        origin: window.location.origin,
        pathname: window.location.pathname,
        search: window.location.search,
        hash: window.location.hash,
        assign,
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
});

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return <QueryClientProvider client={client}>{node}</QueryClientProvider>;
}

const member: ClientMember = {
    id: 'usr_m',
    name: 'Mayerli Gómez',
    email: 'mayerli@cafe.co',
    role: 'agent',
    review_until: null,
    can_review: true,
    can_impersonate: true,
};

const impersonation: Impersonation = {
    id: 'imp_1',
    by: 'Augusto',
    user: 'Mayerli Gómez',
    started_at: '2026-12-17T15:00:00Z',
    expires_at: '2026-12-17T15:30:00Z',
    needs_two_factor: true,
};

describe('lógica de la entrada', () => {
    it('solo acepta rutas propias del panel', () => {
        expect(safePath('/w/ws_1/inicio')).toBe('/w/ws_1/inicio');
        expect(safePath('//otro.sitio/robar')).toBe('/');
        expect(safePath('https://otro.sitio')).toBe('/');
        expect(safePath('')).toBe('/');
    });

    it('se ofrece solo cuando el hub lo permite y usa el primer nombre', () => {
        expect(canImpersonate({ can_impersonate: true })).toBe(true);
        expect(canImpersonate({ can_impersonate: false })).toBe(false);
        expect(canImpersonate({})).toBe(false);
        expect(firstName('  Mayerli   Gómez ')).toBe('Mayerli');
        expect(firstName('', 'mayerli@cafe.co')).toBe('mayerli@cafe.co');
    });

    it('dura como máximo las horas del hub', () => {
        const ends = impersonationEndsAt({ started_at: '2026-12-17T15:00:00Z' });
        expect(ends?.toISOString()).toBe(new Date(Date.parse('2026-12-17T15:00:00Z') + IMPERSONATION_MAX_HOURS * 3_600_000).toISOString());
        expect(impersonationEndsAt({ started_at: 'no es fecha' })).toBeNull();
    });

    it('reconoce el fin de la entrada y avisa una sola vez', () => {
        expect(isImpersonationEnded(401, { reason: 'impersonation_ended' })).toBe(true);
        expect(isImpersonationEnded(401, { reason: 'other' })).toBe(false);
        expect(isImpersonationEnded(403, { reason: 'impersonation_ended' })).toBe(false);
        expect(isImpersonationEnded(401, null)).toBe(false);

        window.sessionStorage.setItem(IMPERSONATION_ENDED_FLAG, '1');
        expect(takeEndedFlag()).toBe(true);
        expect(takeEndedFlag()).toBe(false);
        expect(takeEndedFlag(null)).toBe(false);
    });
});

describe('«Entrar como…» en la ficha del cliente', () => {
    const form = (
        <Dialog open>
            <DialogContent>
                <DialogTitle>Cliente</DialogTitle>
                <ImpersonateForm member={member} workspace={{ id: 'ws_c', name: 'Café Sierra' }} onCancel={() => undefined} />
            </DialogContent>
        </Dialog>
    );

    it('el botón dice el primer nombre', () => {
        const onClick = vi.fn();
        render(<ImpersonateButton member={member} onClick={onClick} />);
        fireEvent.click(screen.getByRole('button', { name: 'Entrar a la cuenta de Mayerli Gómez' }));
        expect(screen.getByText('Entrar como Mayerli')).toBeTruthy();
        expect(onClick).toHaveBeenCalledOnce();
    });

    it('explica lo que pasa, pide el motivo y carga la página como la persona', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ redirect: '/w/ws_c/inicio', expires_at: '2026-12-17T15:30:00Z' });
        render(wrap(form));

        expect(screen.getByText(/su menú, sus permisos y sus pantallas/)).toBeTruthy();
        expect(screen.getByText('Lo que no se puede hacer adentro')).toBeTruthy();
        expect(screen.getByText(/30 minutos sin actividad o a las 2 horas/)).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: /Entrar como Mayerli/ }));
        expect(await screen.findByText('Escribe el motivo (al menos 5 letras).')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: '  No le carga la bandeja  ' } });
        fireEvent.click(screen.getByRole('button', { name: /Entrar como Mayerli/ }));

        await waitFor(() => expect(assign).toHaveBeenCalledWith('/w/ws_c/inicio'));
        expect(post).toHaveBeenCalledWith('/api/platform/users/usr_m/impersonate', { reason: 'No le carga la bandeja', workspace_id: 'ws_c' });
    });

    it('muestra el motivo del rechazo del hub', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(422, 'validation', 'No se puede entrar como otra persona que administra la plataforma.', {
                reason: 'No se puede entrar como otra persona que administra la plataforma.',
            }),
        );
        render(wrap(form));
        fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'Revisar su menú' } });
        fireEvent.click(screen.getByRole('button', { name: /Entrar como Mayerli/ }));

        expect(await screen.findByText('No se puede entrar como otra persona que administra la plataforma.')).toBeTruthy();
        expect(assign).not.toHaveBeenCalled();
    });
});

describe('la franja de arriba', () => {
    it('dice a quién se ve, avisa la 2FA pendiente y vuelve a la cuenta', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ redirect: '/w/ws_admin/plataforma' });
        const { container } = render(
            wrap(
                <ImpersonationFrame impersonation={impersonation}>
                    <p>La app de la persona</p>
                </ImpersonationFrame>,
            ),
        );

        expect(screen.getByText('Estás dentro como Mayerli Gómez')).toBeTruthy();
        expect(screen.getByText('Sin verificación en dos pasos')).toBeTruthy();
        expect(screen.getByText('La app de la persona')).toBeTruthy();
        expect((container.firstChild as HTMLElement).style.getPropertyValue('--igr-top-bar')).toBe(BAR_HEIGHT);

        fireEvent.click(screen.getByRole('button', { name: /Volver/ }));
        await waitFor(() => expect(assign).toHaveBeenCalledWith('/w/ws_admin/plataforma'));
        expect(post).toHaveBeenCalledWith('/api/impersonation/leave');
    });
});
