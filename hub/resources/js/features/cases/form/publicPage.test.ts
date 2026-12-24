import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Las páginas públicas de los casos con mala señal (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): lo escrito y las fotos no se pierden, cada archivo
 * se reintenta solo y nada se manda dos veces. Se prueba el mismo script que sirve el hub (`cases/_script.blade.php`).
 */

const blade = readFileSync(resolve(__dirname, '../../../../views/cases/_script.blade.php'), 'utf8');
const script = blade.slice(blade.indexOf('>', blade.indexOf('<script')) + 1, blade.lastIndexOf('</script>'));

const texts = {
    sending: 'Enviando…', waiting: 'Terminando de subir tus archivos…', check: 'Falta algo.', offline: 'No hay conexión.', failed: 'No pudimos enviarlo.', stuck: 'Un archivo no subió.', uploading: 'Subiendo… :percent %',
    ready: 'Listo', lost: 'No subió.', retry: 'Reintentar', remove: 'Quitar', many: 'Hasta 5.', big: 'Pesa mucho.', type: 'No se puede subir.', heic: 'Es HEIC.', locked: 'Tiene clave.', write: 'Escríbenos por WhatsApp', refresh: 'Ver cómo quedó',
};

const page = () => `<body><form method="post" action="/p/pk/pqr" data-case-form data-draft="igr-pqr" data-upload="/p/pk/pqr/archivo" data-texts='${JSON.stringify(texts)}'>
    <input type="hidden" name="t" value="sello1"><input type="text" id="website" name="website">
    <fieldset data-need="Elige."><label><input type="radio" name="kind" value="claim" id="kind-1"></label><label><input type="radio" name="kind" value="return" id="kind-2"></label><p class="err" id="kind-error"></p></fieldset>
    <textarea id="what" name="what" data-need="Cuéntanos."></textarea><p class="err" id="what-error"></p>
    <div data-files data-max="5" data-mb="10"><div class="drop"><input type="file" id="photos" name="photos[]" multiple></div><ul class="files"></ul><p class="err" id="photos-error"></p></div>
    <input type="email" id="email" name="email" data-need="Correo o WhatsApp." data-or="phone"><p class="err" id="email-error"></p><input type="tel" id="phone" name="phone"><p class="err" id="phone-error"></p>
    <p class="err" data-say></p><button type="submit" data-send>Enviar</button></form></body>`;

interface Sent {
    url: string;
    data: FormData;
    answer: (status: number, body?: unknown) => void;
    aborted: boolean;
}

let sent: Sent[] = [];

/** La petición número `n`, desde cero. */
function call(n: number): Sent {
    const found = sent[n];
    if (!found) throw new Error('No salió la petición ' + String(n));
    return found;
}

class FakeRequest {
    upload = {};
    onload?: () => void;
    onerror?: () => void;
    onabort?: () => void;
    status = 0;
    responseText = '';
    private url = '';
    private entry?: Sent;
    open(_: string, url: string) {
        this.url = url;
    }
    setRequestHeader() {}
    send(data: FormData) {
        this.entry = { url: this.url, data, aborted: false, answer: (status, body) => {
            this.status = status;
            this.responseText = JSON.stringify(body ?? null);
            (status === 0 ? this.onerror : this.onload)?.();
        } };
        sent.push(this.entry);
    }
    abort() {
        if (this.entry) this.entry.aborted = true;
        this.onabort?.();
    }
}

function load() {
    document.documentElement.className = 'js';
    document.documentElement.innerHTML = page();
    // eslint-disable-next-line @typescript-eslint/no-implied-eval, @typescript-eslint/no-unsafe-call -- es el script de la página, tal cual lo sirve el hub
    new Function(script)();
}

function one(selector: string, inside: ParentNode = document): HTMLInputElement {
    const found = inside.querySelector<HTMLInputElement>(selector);
    if (!found) throw new Error('No está ' + selector);
    return found;
}
const el = (id: string) => one('#' + id);
const write = (id: string, value: string) => {
    el(id).value = value;
    el(id).dispatchEvent(new Event('input', { bubbles: true }));
};
const send = () => one('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
const say = () => one('[data-say]').textContent;
const rows = () => [...document.querySelectorAll('.files li')].map((li) => one('.name b', li).textContent + ' · ' + one('.name span', li).textContent);
const button = (label: string) => one(`[aria-label="${label}"]`);

function attach(...files: File[]) {
    Object.defineProperty(el('photos'), 'files', { value: files, configurable: true });
    el('photos').dispatchEvent(new Event('change', { bubbles: true }));
}

function fill() {
    el('kind-1').click();
    write('what', 'Llegó roto');
    write('email', 'luz@ejemplo.com');
}

const pdf = (name: string) => new File(['%PDF'], name, { type: 'application/pdf' });

beforeEach(() => {
    sent = [];
    sessionStorage.clear();
    window.location.hash = '';
    vi.stubGlobal('XMLHttpRequest', FakeRequest);
    Element.prototype.scrollIntoView = vi.fn();
    load();
});

afterEach(() => vi.unstubAllGlobals());

describe('el formulario público de un caso', () => {
    it('dice qué falta en su campo, lleva el foco al primero y no manda nada', () => {
        send();
        expect([el('kind-error').textContent, el('what-error').textContent, el('email-error').textContent]).toEqual(['Elige.', 'Cuéntanos.', 'Correo o WhatsApp.']);
        expect(document.activeElement).toBe(el('kind-1'));
        expect([say(), sent.length]).toEqual(['Falta algo.', 0]);

        // Con uno de los dos basta: al escribir el teléfono se quita lo del correo.
        write('phone', '300');
        expect(el('email-error').textContent).toBe('');
        expect(el('email').hasAttribute('aria-invalid')).toBe(false);
    });

    it('sin red no pierde nada: lo mismo sale en el segundo intento, y un solo toque manda uno', () => {
        fill();
        send();
        send();
        expect(sent).toHaveLength(1);
        expect(one('[data-send]').disabled).toBe(true);
        call(0).answer(0);
        expect([say(), one('[data-send]').textContent, el('what').value]).toEqual(['No hay conexión.', 'Enviar', 'Llegó roto']);

        send();
        expect(call(1).data.get('t')).toBe('sello1');
        expect(call(1).data.has('photos[]')).toBe(false);
        call(1).answer(200, { url: '#listo' });
        expect(window.location.hash).toBe('#listo');
        expect(sessionStorage.getItem('igr-pqr')).toBeNull();
    });

    it('los archivos suben de uno en uno, y al enviar espera a que terminen', () => {
        fill();
        attach(pdf('uno.pdf'), pdf('dos.pdf'));
        expect(sent.map((s) => s.url)).toEqual(['/p/pk/pqr/archivo']);
        send();
        expect(one('[data-send]').textContent).toBe('Terminando de subir tus archivos…');
        call(0).answer(200, { key: 'k1', size: '4 KB', locked: false });
        call(1).answer(200, { key: 'k2', size: '5 KB', locked: true });
        expect(rows()).toEqual(['uno.pdf · 4 KB · Listo', 'dos.pdf · Tiene clave.']);
        expect(call(2).url).toBe('/p/pk/pqr');
        expect(call(2).data.getAll('files[]')).toEqual(['k1', 'k2']);
    });

    it('si uno no subió no lo manda sin decirlo: se reintenta o se quita', () => {
        fill();
        attach(pdf('uno.pdf'));
        call(0).answer(0);
        expect(rows()).toEqual(['uno.pdf · No subió.']);
        send();
        expect([say(), sent.length]).toEqual(['Un archivo no subió.', 1]);
        expect(document.activeElement).toBe(button('Reintentar: uno.pdf'));

        // Al volver la señal sigue solo.
        window.dispatchEvent(new Event('online'));
        expect(sent).toHaveLength(2);
        call(1).answer(422, { error: 'Ese archivo no se puede subir.' });
        expect(button('Reintentar: uno.pdf').hidden).toBe(true);
        button('Quitar: uno.pdf').click();
        expect(rows()).toEqual([]);
        send();
        expect(call(2).url).toBe('/p/pk/pqr');
    });

    it('con la página abierta desde hace horas pide otro sello y sigue, una sola vez', () => {
        attach(pdf('uno.pdf'));
        call(0).answer(409, { stamp: 'sello2' });
        expect(call(1).data.get('t')).toBe('sello2');
        call(1).answer(409, { stamp: 'sello3' });
        expect(sent).toHaveLength(2);
        expect(rows()).toEqual(['uno.pdf · No subió.']);
    });

    it('si se recarga la página, vuelve lo escrito y los archivos que ya habían subido', () => {
        fill();
        attach(pdf('uno.pdf'));
        call(0).answer(200, { key: 'k1', size: '4 KB', locked: false });
        load();
        expect([el('what').value, el('email').value, el('kind-1').checked, rows()]).toEqual(['Llegó roto', 'luz@ejemplo.com', true, ['uno.pdf · 4 KB · Listo']]);
        send();
        expect(call(1).data.getAll('files[]')).toEqual(['k1']);
    });

    it('lo que rechaza el servidor queda en su campo, y un tope dice por dónde más escribir', () => {
        fill();
        send();
        call(0).answer(422, { errors: { email: 'Ese correo no está bien escrito.' }, notice: null, stamp: 'sello9', files: [] });
        expect([el('email-error').textContent, document.activeElement === el('email')]).toEqual(['Ese correo no está bien escrito.', true]);
        send();
        expect(call(1).data.get('t')).toBe('sello9');
        call(1).answer(429, { errors: {}, notice: 'Hoy no se guardó.', ways: { whatsapp: 'https://wa.me/57300' } });
        expect(say()).toContain('Hoy no se guardó.');
        expect(one('[data-say] a').getAttribute('href')).toBe('https://wa.me/57300');
    });

    it('no deja pasar más de cinco ni algo que no es una foto o un PDF', () => {
        attach(...['1', '2', '3', '4', '5', '6'].map((n) => pdf(n + '.pdf')));
        expect([rows().length, el('photos-error').textContent, one('.drop').className]).toEqual([5, 'Hasta 5.', 'drop full']);
        load();
        attach(new File(['a'], 'notas.docx', { type: 'application/msword' }));
        expect(rows()).toEqual(['notas.docx · No se puede subir.']);
    });
});
