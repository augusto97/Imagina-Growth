import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Lo que mejora con JavaScript en la página donde alguien aprueba una campaña (0.94.0): el correo toma su alto, no se responde dos veces y el
 * foco va a lo que pasó. Se prueba el mismo script que sirve el hub (`approvals/_script.blade.php`).
 */

const blade = readFileSync(resolve(__dirname, '../../../views/approvals/_script.blade.php'), 'utf8');
const script = blade.slice(blade.indexOf('<script nonce="{{ $nonce }}">') + '<script nonce="{{ $nonce }}">'.length, blade.lastIndexOf('</script>'));

function page(extra = '') {
    document.body.innerHTML = `
        <form data-form data-sending="Enviando…">${extra}
            <div class="mail"><iframe data-mail title="El correo completo"></iframe></div>
            <p class="mail-more"><button type="button" data-more data-less="Ver menos" aria-expanded="false" hidden>Ver todo el correo</button></p>
            <button type="submit" class="btn yes" name="do" value="approve:aqi_1">Aprobar</button>
        </form>`;
    // eslint-disable-next-line @typescript-eslint/no-implied-eval, @typescript-eslint/no-unsafe-call -- es el script de la página, tal cual lo sirve el hub
    new Function(script)();
}

const frame = () => document.querySelector('iframe') as HTMLIFrameElement;
const more = () => document.querySelector('[data-more]') as HTMLButtonElement;

/** El correo terminó de cargar y mide esto. */
function arrives(height: number) {
    Object.defineProperty((frame().contentDocument as Document).body, 'scrollHeight', { value: height, configurable: true });
    frame().dispatchEvent(new Event('load'));
}

beforeEach(() => {
    vi.useFakeTimers();
    Element.prototype.scrollIntoView = () => undefined;
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('el correo', () => {
    it('largo se ve cortado, y «Ver todo el correo» lo abre y lo cierra', () => {
        page();
        arrives(1400);
        expect(frame().style.height).toBe('460px');
        expect(frame().parentElement?.className).toContain('cut');
        expect(more().hidden).toBe(false);

        more().click();
        expect(frame().style.height).toBe('1402px');
        expect(frame().parentElement?.className).not.toContain('cut');
        expect(more().textContent).toBe('Ver menos');
        expect(more().getAttribute('aria-expanded')).toBe('true');

        more().click();
        expect(frame().style.height).toBe('460px');
        expect(more().textContent).toBe('Ver todo el correo');
    });

    it('corto toma su alto y no ofrece ver más', () => {
        page();
        arrives(300);
        expect(frame().style.height).toBe('302px');
        expect(more().hidden).toBe(true);
    });
});

describe('responder', () => {
    it('dos toques seguidos mandan una sola vez', () => {
        page();
        const form = document.querySelector('form') as HTMLFormElement;
        const send = () => {
            const event = new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: document.querySelector<HTMLButtonElement>('.btn') });
            form.dispatchEvent(event);
            return event.defaultPrevented;
        };
        expect(send()).toBe(false);
        expect(document.querySelector('.btn')?.textContent).toBe('Enviando…');
        expect(send()).toBe(true);
    });

    it('el foco va a lo que acaba de pasar', () => {
        page('<p role="status" tabindex="-1" data-focus>Listo, quedó aprobada.</p>');
        expect(document.activeElement?.textContent).toBe('Listo, quedó aprobada.');
    });
});
