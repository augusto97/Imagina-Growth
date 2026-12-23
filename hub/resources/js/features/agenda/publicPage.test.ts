import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * La página pública de reservas con teclado y lector (0.84.0, K18): al pasar de mes el foco se queda en la flecha y se dice el
 * mes; «¿Con quién?» cambia el calendario ahí mismo, sin recargar con la primera flecha ni mover el foco. Se prueba el mismo
 * script que sirve el hub (`bookings/_script.blade.php`).
 */

const blade = readFileSync(resolve(__dirname, '../../../views/bookings/_script.blade.php'), 'utf8');
const script = blade.slice(blade.indexOf('<script>') + '<script>'.length, blade.indexOf('</script>'));

interface Page {
    month: string;
    prev?: string;
    next?: string;
    who?: string;
    day?: string;
}

function page({ month, prev, next, who = '', day }: Page): string {
    const arrow = (url: string | undefined, dir: 'prev' | 'next', label: string) =>
        url ? `<a class="arrow" href="${url}" data-nav data-dir="${dir}" aria-label="${label}"></a>` : '<span class="arrow" aria-disabled="true"></span>';
    return `<!DOCTYPE html><html><body>
        <aside><ul class="meta" data-live="meta"><li>${who === '' ? '60 min' : `Con ${who}`}</li></ul></aside>
        <form method="get" action="/p/pk/reservar/valoracion" class="staff">
            <input type="hidden" name="utm_source" value="ig"><input type="hidden" name="mes" value="2026-12">
            <select id="persona" name="persona" data-autosubmit>
                <option value="">Con quien esté disponible</option><option value="sf_1"${who === 'Laura' ? ' selected' : ''}>Laura</option><option value="sf_2"${who === 'Andrés' ? ' selected' : ''}>Andrés</option>
            </select>
        </form>
        <div id="picker" data-picker data-status="${month}: 12 días con horarios libres">
            <strong data-month tabindex="-1">${month}</strong>${arrow(prev, 'prev', 'Mes anterior')}${arrow(next, 'next', 'Mes siguiente')}
            <a class="d" href="/p/pk/reservar/valoracion?mes=2027-01&dia=2027-01-05#horarios" data-nav>5</a>
            ${day ? `<div class="times" id="horarios" tabindex="-1"><h3>${day}</h3></div>` : ''}
        </div></body></html>`;
}

const fetched: { url: string; answer: (html: string) => void }[] = [];
const submitted = vi.fn();

function load(first: Page) {
    document.documentElement.innerHTML = page(first).replace(/^<!DOCTYPE html><html>|<\/html>$/g, '');
    // eslint-disable-next-line @typescript-eslint/no-implied-eval, @typescript-eslint/no-unsafe-call -- es el script de la página, tal cual lo sirve el hub
    new Function(script)();
}

const settle = () => vi.waitFor(() => expect(document.querySelector('[aria-busy]')).toBeNull());
const arrow = (name: string) => document.querySelector<HTMLElement>(`[aria-label="${name}"]`);
const status = () => document.querySelector('[data-picker-status]')?.textContent;

beforeEach(() => {
    fetched.length = 0;
    submitted.mockClear();
    window.history.replaceState({}, '', '/p/pk/reservar/valoracion?utm_source=ig&mes=2026-12');
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string) => new Promise((ok) => fetched.push({ url, answer: (html) => ok(new Response(html, { status: 200 })) }))),
    );
    vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(submitted);
    Element.prototype.scrollIntoView = () => undefined;
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.useRealTimers();
    document.documentElement.innerHTML = '<head></head><body></body>';
});

describe('pasar de mes', () => {
    it('deja el foco en la misma flecha y dice el mes nuevo', async () => {
        load({ month: 'Diciembre de 2026', next: '/p/pk/reservar/valoracion?mes=2027-01' });
        arrow('Mes siguiente')?.focus();
        arrow('Mes siguiente')?.click();
        fetched[0]?.answer(page({ month: 'Enero de 2027', prev: '/p/pk/reservar/valoracion?mes=2026-12', next: '/p/pk/reservar/valoracion?mes=2027-02' }));
        await settle();

        await vi.waitFor(() => expect(document.querySelector('[data-month]')?.textContent).toBe('Enero de 2027'));
        expect(document.activeElement).toBe(arrow('Mes siguiente'));
        expect(status()).toBe('Enero de 2027: 12 días con horarios libres');
        expect(window.location.search).toBe('?mes=2027-01');
    });

    it('si ya no hay más meses, el foco queda en el nombre del mes', async () => {
        load({ month: 'Diciembre de 2026', next: '/p/pk/reservar/valoracion?mes=2027-01' });
        arrow('Mes siguiente')?.focus();
        arrow('Mes siguiente')?.click();
        fetched[0]?.answer(page({ month: 'Enero de 2027', prev: '/p/pk/reservar/valoracion?mes=2026-12' }));
        await vi.waitFor(() => expect(document.querySelector('[data-month]')?.textContent).toBe('Enero de 2027'));
        expect(document.activeElement).toBe(document.querySelector('[data-month]'));
    });

    it('al elegir un día, el foco va a sus horas como antes', async () => {
        load({ month: 'Enero de 2027' });
        document.querySelector<HTMLElement>('a.d')?.click();
        fetched[0]?.answer(page({ month: 'Enero de 2027', day: 'Martes 5 de enero' }));
        await vi.waitFor(() => expect(document.querySelector('#horarios')).not.toBeNull());
        expect(document.activeElement?.id).toBe('horarios');
    });
});

describe('«¿Con quién?»', () => {
    function choose(value: string) {
        const select = document.querySelector<HTMLSelectElement>('#persona');
        if (!select) throw new Error('Falta la lista');
        select.focus();
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        return select;
    }

    it('cambia el calendario sin recargar, con el mes que se está viendo, y el foco sigue en la lista', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        load({ month: 'Diciembre de 2026', next: '/p/pk/reservar/valoracion?mes=2027-01' });
        window.history.replaceState({}, '', '/p/pk/reservar/valoracion?utm_source=ig&mes=2027-01');

        // Con las flechas del teclado se pasa por varias personas: solo se pide la última.
        choose('sf_1');
        const select = choose('sf_2');
        expect(submitted).not.toHaveBeenCalled();
        vi.advanceTimersByTime(400);
        vi.useRealTimers();
        expect(fetched).toHaveLength(1);
        const asked = new URL(fetched[0]?.url ?? '', 'http://localhost');
        expect(asked.pathname).toBe('/p/pk/reservar/valoracion');
        expect(Object.fromEntries(asked.searchParams)).toEqual({ utm_source: 'ig', mes: '2027-01', persona: 'sf_2' });

        fetched[0]?.answer(page({ month: 'Enero de 2027', who: 'Andrés', day: 'Martes 5 de enero' }));
        await vi.waitFor(() => expect(document.querySelector('[data-month]')?.textContent).toBe('Enero de 2027'));
        expect(document.activeElement).toBe(select);
        expect(select.value).toBe('sf_2');
        expect(document.querySelector('[data-live=meta]')?.textContent).toBe('Con Andrés');
        expect(status()).toBe('Enero de 2027: 12 días con horarios libres');
    });

    it('una respuesta vieja que llega tarde no pisa la última, y volver atrás pone a la persona de antes', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        load({ month: 'Diciembre de 2026' });
        choose('sf_1');
        vi.advanceTimersByTime(400);
        const select = choose('sf_2');
        vi.advanceTimersByTime(400);
        vi.useRealTimers();
        fetched[1]?.answer(page({ month: 'Febrero de 2027', who: 'Andrés' }));
        await vi.waitFor(() => expect(document.querySelector('[data-month]')?.textContent).toBe('Febrero de 2027'));
        fetched[0]?.answer(page({ month: 'Enero de 2027', who: 'Laura' }));
        await new Promise((r) => setTimeout(r, 20));
        expect(document.querySelector('[data-month]')?.textContent).toBe('Febrero de 2027');

        window.dispatchEvent(new PopStateEvent('popstate'));
        fetched[2]?.answer(page({ month: 'Diciembre de 2026', who: '' }));
        await vi.waitFor(() => expect(document.querySelector('[data-month]')?.textContent).toBe('Diciembre de 2026'));
        expect(select.value).toBe('');
    });
});
