import { afterEach, describe, expect, it, vi } from 'vitest';
import { deviceKind, guidedBrowser } from './device';
import { fakeDevice } from './testDevice';

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    Reflect.deleteProperty(navigator, 'maxTouchPoints');
});

describe('en qué se está viendo la app', () => {
    it.each([
        ['iphone', 'iphone', true],
        ['iphoneChrome', 'iphone', false],
        ['iphoneInstagram', 'iphone', false],
        ['android', 'android', true],
        ['androidSamsung', 'android', false],
        ['androidInstagram', 'android', false],
        ['androidFirefox', 'android', false],
        ['windows', 'computer', true],
        ['windowsEdge', 'computer', true],
        ['windowsFirefox', 'computer', false],
        ['mac', 'computer', false],
    ] as const)('%s: %s, con los pasos de su navegador: %s', (agent, device, guided) => {
        fakeDevice(agent);
        expect(deviceKind()).toBe(device);
        expect(guidedBrowser()).toBe(guided);
    });

    it('el iPad se presenta como un Mac con pantalla táctil', () => {
        fakeDevice('mac', { touch: 5 });
        expect(deviceKind()).toBe('iphone');
        expect(guidedBrowser()).toBe(true);
    });
});
