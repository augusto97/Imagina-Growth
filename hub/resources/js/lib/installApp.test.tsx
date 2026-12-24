import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { installApp, useInstallState, watchInstall } from './installApp';
import { fakeDevice } from './testDevice';

/* Instalar la app con un botón (0.85.0): el navegador avisa una vez, al cargar, que se puede. */
const State = () => <p>{useInstallState()}</p>;
const state = () => screen.getByText(/inside|installed|ready|manual/).textContent;

function offer(outcome: 'accepted' | 'dismissed' = 'accepted') {
    const e = Object.assign(new Event('beforeinstallprompt', { cancelable: true }), { prompt: vi.fn(() => Promise.resolve()), userChoice: Promise.resolve({ outcome }) });
    act(() => void window.dispatchEvent(e));
    return e;
}

beforeEach(() => {
    localStorage.clear();
    fakeDevice('android');
    watchInstall();
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('instalar la app', () => {
    it('con el aviso del navegador hay botón, y al aceptar queda instalada', async () => {
        const e = offer();
        expect(e.defaultPrevented).toBe(true); // sin la franja propia de Chrome
        render(<State />);
        expect(state()).toBe('ready');
        await act(async () => expect(await installApp()).toBe(true));
        expect(e.prompt).toHaveBeenCalledOnce();
        expect(state()).toBe('installed');
    });

    it('si la persona dice que no, quedan los pasos a mano; con otro aviso vuelve el botón', async () => {
        offer('dismissed');
        render(<State />);
        await act(async () => expect(await installApp()).toBe(false));
        expect(state()).toBe('manual');
        await act(async () => expect(await installApp()).toBe(false)); // el mismo aviso no sirve dos veces
        offer();
        expect(state()).toBe('ready');
    });

    it('recuerda que está instalada, y si el navegador la vuelve a ofrecer es que la quitaron', () => {
        render(<State />);
        act(() => void window.dispatchEvent(new Event('appinstalled')));
        expect(state()).toBe('installed');
        expect(localStorage.getItem('igr-app-installed')).toBe('1');
        offer();
        expect(state()).toBe('ready');
        expect(localStorage.getItem('igr-app-installed')).toBeNull();
    });

    it('dentro de la app instalada lo dice, y el navegador del mismo celular se entera', () => {
        fakeDevice('android', { installed: true });
        watchInstall();
        render(<State />);
        expect(state()).toBe('inside');
        expect(localStorage.getItem('igr-app-installed')).toBe('1');
    });
});
