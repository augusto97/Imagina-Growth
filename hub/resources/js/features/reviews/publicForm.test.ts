import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/*
 * La página donde el comprador deja su reseña (0.84.0: S8, S33 y S38). Corre el mismo programa de
 * `resources/views/reviews/form.blade.php`, con sus textos, sobre un formulario como el que arma esa plantilla.
 */

const blade = readFileSync(resolve(process.cwd(), 'resources/views/reviews/form.blade.php'), 'utf8');
const program = (/<script>([\s\S]*?)<\/script>/.exec(blade)?.[1] ?? '').replace(/@json\(__\('((?:[^'\\]|\\.)*)'\)\)/g, (_, text: string) => JSON.stringify(text));

const MB = 1024 * 1024;
const file = (name: string, type: string, mb: number): File => {
    const f = new File(['x'], name, { type });
    Object.defineProperty(f, 'size', { value: Math.round(mb * MB) });
    return f;
};
const $ = (selector: string) => document.querySelector(selector) as HTMLInputElement;
const text = (selector: string) => $(selector).textContent.trim();
const scroll = vi.fn();
let picked: File[] = [];
let submitted = 0;

function open(over: { rating?: number; author?: string } = {}) {
    const stars = [1, 2, 3, 4, 5].map((n) => `<input type="radio" id="star-${n}" name="rating" value="${n}" ${over.rating === n ? 'checked' : ''}><label for="star-${n}">★</label>`).join('');
    document.body.innerHTML = `<form id="review-form" action="/r/tok" novalidate>
        <div class="stars" id="stars" role="radiogroup" data-n="${over.rating ?? 0}">${stars}</div><div id="stars-hint"></div><p id="rating-error"></p>
        <input type="text" id="title" name="title"><textarea id="body" name="body"></textarea>
        <strong id="drop-title">Agregar fotos o video</strong><input type="file" id="media" multiple data-max="5" data-video="20" data-image="10" data-total="20.9">
        <div id="previews"></div><p id="media-error"></p>
        <input type="text" id="author_name" name="author_name" value="${over.author ?? 'Ana R.'}"><p id="author-error"></p>
        <p id="form-error" role="alert"></p><button type="submit" id="submit">Enviar mi reseña</button></form>`;
    const input = $('#media');
    Object.defineProperty(input, 'files', { configurable: true, get: () => picked, set: (v: File[]) => (picked = Array.from(v)) });
    // eslint-disable-next-line @typescript-eslint/no-implied-eval, @typescript-eslint/no-unsafe-call -- es el programa de nuestra propia plantilla
    new Function(program)();
    $('#review-form').addEventListener('submit', (e) => {
        if (!e.defaultPrevented) submitted += 1;
        e.preventDefault();
    });
}
const choose = async (...files: File[]) => {
    picked = files;
    $('#media').dispatchEvent(new Event('change'));
    await new Promise((r) => setTimeout(r, 0));
};

beforeEach(() => {
    picked = [];
    submitted = 0;
    sessionStorage.clear();
    Element.prototype.scrollIntoView = scroll.mockClear();
    HTMLFormElement.prototype.requestSubmit = vi.fn();
    vi.stubGlobal('DataTransfer', class {
        files: File[] = [];
        items = { add: (f: File) => this.files.push(f) };
    });
    URL.createObjectURL = () => 'blob:x';
});
afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('la página de reseña', () => {
    it('avisa del video pesado al elegirlo, antes de subir nada, y deja las fotos', async () => {
        open({ rating: 5 });
        await choose(file('sala.jpg', 'image/jpeg', 2), file('uso.mp4', 'video/mp4', 34.2));
        expect(text('#media-error')).toBe('Ese video pesa 34 MB; el máximo son 20 MB. Elige uno más corto o envía tu reseña sin él.');
        expect(picked.map((f) => f.name)).toEqual(['sala.jpg']);
        expect(text('#drop-title')).toBe('1 archivo listo · Cambiar');
        await choose(file('uso.mp4', 'video/mp4', 20.4));
        expect(text('#media-error')).toContain('pesa 20,4 MB');
        await choose(file('uso.mp4', 'video/mp4', 12));
        expect(text('#media-error')).toBe('');
        expect(picked).toHaveLength(1);
    });

    it('cuenta juntos el video y las fotos, y dice si hay archivos de más', async () => {
        open({ rating: 5 });
        await choose(file('uso.mp4', 'video/mp4', 19.8), file('a.jpg', 'image/jpeg', 0.9), file('b.jpg', 'image/jpeg', 0.9));
        expect(text('#media-error')).toBe('El video y las fotos pesan 21,6 MB juntos; el máximo son 20 MB. Elige un video más corto o menos fotos.');
        expect(picked.map((f) => f.name)).toEqual(['a.jpg', 'b.jpg']);
        await choose(file('1.mp4', 'video/mp4', 2), file('2.mp4', 'video/mp4', 2));
        expect(text('#media-error')).toBe('Solo puedes subir un video.');
        expect(picked.map((f) => f.name)).toEqual(['1.mp4']);
        await choose(...[1, 2, 3, 4, 5, 6].map((n) => file(`${n}.jpg`, 'image/jpeg', 1)));
        expect(text('#media-error')).toBe('Puedes subir hasta 5 archivos: dejamos los primeros 5.');
    });

    it('sin estrellas lleva a la persona hasta ellas y lo dice también junto al botón', () => {
        open();
        $('#submit').click();
        expect(submitted).toBe(0);
        expect(text('#rating-error')).toBe('Elige de 1 a 5 estrellas.');
        expect(text('#form-error')).toBe('Elige de 1 a 5 estrellas.');
        expect(document.activeElement?.id).toBe('star-1');
        expect(scroll).toHaveBeenCalled();
        $('#star-4').click();
        expect(text('#rating-error')).toBe('');
        expect(text('#form-error')).toBe('');
        expect($('#stars').getAttribute('data-n')).toBe('4');
        expect(text('#stars-hint')).toBe('Bueno');
        $('#submit').click();
        expect(submitted).toBe(1);
        expect(text('#submit')).toBe('Enviando…');
    });

    it('sin nombre no sube nada: lleva al nombre', () => {
        open({ rating: 5, author: ' ' });
        $('#submit').click();
        expect(submitted).toBe(0);
        expect(text('#author-error')).toBe('Escribe tu nombre, como quieres que aparezca.');
        expect(document.activeElement?.id).toBe('author_name');
    });

    it('si el envío falla y vuelve, encuentra lo que había escrito', () => {
        open({ rating: 3 });
        $('#body').value = 'Rinde muchísimo';
        $('#body').dispatchEvent(new Event('input', { bubbles: true }));
        $('#submit').click();
        open();
        expect($('#body').value).toBe('Rinde muchísimo');
        expect($('#star-3').checked).toBe(true);
        expect(text('#stars-hint')).toBe('Regular');
    });

    it('las estrellas van de 1 a 5, para que las flechas del teclado suban y bajen como se espera', () => {
        expect(blade).toMatch(/@for \(\$i = 1; \$i <= 5; \$i\+\+\)/);
        expect(blade).not.toContain('row-reverse');
    });
});
