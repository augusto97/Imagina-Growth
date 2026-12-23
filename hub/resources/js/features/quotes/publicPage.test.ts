import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * El cotizador público con teclado (0.84.0, K30): las flechas eligen sin saltar de paso, «Siguiente» o Enter avanzan, y si algo
 * está mal el foco va a ese campo. Se prueba el mismo script que sirve el hub (`quotes/page.blade.php`).
 */

const blade = readFileSync(resolve(__dirname, '../../../views/quotes/page.blade.php'), 'utf8');
const script = blade.slice(blade.indexOf('<script nonce="{{ $nonce }}">') + '<script nonce="{{ $nonce }}">'.length, blade.lastIndexOf('</script>'));

function page({ phoneError = false, areaError = false } = {}) {
    document.body.innerHTML = `
        <div class="progress"><div data-fill></div><span data-count></span></div><p data-live></p>
        <form id="q" data-l-step="Paso :n de :total" data-l-pick="Elige una opción para seguir." data-l-number="Escribe un número válido." data-l-range="Entre :min y :max." data-l-busy="Calculando…">
            <fieldset data-step data-type="select" data-required="1"><legend>Servicio</legend>
                <input type="radio" name="a[s]" value="a" id="r1"><input type="radio" name="a[s]" value="b" id="r2"><p data-error></p></fieldset>
            <fieldset data-step data-type="number" data-required="1"><legend>Área</legend>
                <button type="button" data-dec>−</button><input type="number" id="area" name="a[area]" value="40" step="1" min="5" data-min="5" data-max="100"${areaError ? ' aria-invalid="true"' : ''}><button type="button" data-inc>+</button>
                <p data-error>${areaError ? 'Entre 5 y 100.' : ''}</p></fieldset>
            <fieldset data-step data-type="contact" data-required="1"><legend>Tus datos</legend>
                <input id="name" name="c[first_name]"><input id="phone" name="c[phone]"${phoneError ? ' aria-invalid="true"' : ''}>${phoneError ? '<p data-error>Revisa el teléfono.</p>' : ''}</fieldset>
            <button type="button" data-back hidden>Atrás</button><button type="button" data-next hidden>Siguiente</button><button type="submit" data-submit>Ver</button>
        </form>`;
    // eslint-disable-next-line @typescript-eslint/no-implied-eval, @typescript-eslint/no-unsafe-call -- es el script de la página, tal cual lo sirve el hub
    new Function(script)();
}

const el = (id: string) => document.getElementById(id) as HTMLInputElement;
const step = () => document.querySelector('[data-count]')?.textContent;
const key = (target: HTMLElement, name: string) => target.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true }));

function pick(id: string) {
    el(id).checked = true;
    el(id).dispatchEvent(new Event('change', { bubbles: true }));
}

beforeEach(() => {
    vi.useFakeTimers();
    window.scrollTo = () => undefined;
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
    document.documentElement.className = '';
});

describe('elegir', () => {
    it('con las flechas del teclado no salta de paso; Enter o «Siguiente» sí', () => {
        page();
        key(el('r1'), 'ArrowDown');
        pick('r2');
        vi.advanceTimersByTime(1000);
        expect(step()).toBe('Paso 1 de 3');

        key(el('r2'), 'Enter');
        expect(step()).toBe('Paso 2 de 3');
        expect(document.activeElement).toBe(el('area'));
    });

    it('en el último paso Enter envía, como siempre', () => {
        page({ phoneError: true });
        expect(step()).toBe('Paso 3 de 3');
        expect(key(el('phone'), 'Enter')).toBe(true);
    });

    it('tocar una opción sigue de una vez', () => {
        page();
        el('r1').dispatchEvent(new Event('pointerdown', { bubbles: true }));
        pick('r1');
        vi.advanceTimersByTime(1000);
        expect(step()).toBe('Paso 2 de 3');
    });

    it('Enter sin elegir nada lo dice ahí mismo y no salta', () => {
        page();
        key(el('r1'), 'Enter');
        expect(step()).toBe('Paso 1 de 3');
        expect(document.querySelector('fieldset [data-error]')?.textContent).toBe('Elige una opción para seguir.');
        expect(document.activeElement).toBe(el('r1'));
    });
});

describe('si algo está mal', () => {
    it('el foco va al campo con el error, no al primero del paso', () => {
        page({ phoneError: true });
        expect(step()).toBe('Paso 3 de 3');
        expect(document.activeElement).toBe(el('phone'));
    });

    it('también si el error está en el primer campo que se ve al abrir', () => {
        page({ areaError: true });
        expect(step()).toBe('Paso 2 de 3');
        expect(document.activeElement).toBe(el('area'));
    });

    it('sin errores, al abrir no se mueve el foco', () => {
        page();
        expect(document.activeElement).toBe(document.body);
    });
});
