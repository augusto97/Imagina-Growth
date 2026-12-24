/*
 * Comprobar quién es en el chat de la web (igr-w-verify.js, 0.90.0, plugin 0.1.31; docs/diseno/chat-web.md §12): la tarjeta
 * donde la persona escribe su correo o su WhatsApp y después el código de seis números que le llegó. Va aparte del chat y
 * solo baja cuando el negocio lo encendió, hay algo que comprobar y el chat está abierto.
 *
 * El hub manda qué mostrar (`check`: escribir el correo, el código, venció o ya está) y el texto de cada error; aquí no se
 * decide nada ni se sabe si ese correo es de alguien. El código no pasa por los mensajes ni se guarda en el navegador.
 * Vive dentro del Shadow DOM del chat y usa sus colores (claro y oscuro) y sus tarjetas (`.kc`, `.bt`, `.ln`, `.e`).
 */
import { h, register, uid } from './lib/dom';
import type { ChatCheck, ChatUi } from './lib/types';

const CSS =
    // 16 px: con menos, el iPhone agranda la página al tocar el campo.
    '.kc.vk input{font-size:16px}.kc.vk .vc{font-size:22px;letter-spacing:.25em;text-align:center}.vk .bt{min-height:42px}' +
    '.vk p{overflow-wrap:anywhere}.vk p.vo{margin-top:6px;font-size:13px}.vr{display:flex;flex-wrap:wrap;justify-content:center;gap:0 6px;margin-top:4px}' +
    '.vk .ln{margin:0;padding:11px 6px}.vk .ln:disabled{opacity:.75;text-decoration:none;cursor:default}';

let ui: ChatUi;
let k: ChatCheck | null = null;
let card: HTMLFormElement | null = null;
/** Lo que muestra la tarjeta: se pinta otra vez solo si cambia, nunca mientras la persona escribe lo mismo que se le pide. */
let view = '';
/** «Cambiar el correo»: vuelve a pedirlo aunque haya un código en camino. */
let other = false;
/** Lo que escribió, por si lo corrige; solo en memoria. */
let typed = '';
let busy = false;
let out: HTMLElement | null = null;
let clock: ReturnType<typeof setTimeout> | undefined;
let ends = 0;
let next = 0;
/** El mismo código reintentado va con el mismo `client_id`: si el primero sí llegó, el hub contesta lo mismo. */
let last = '';
let cid = '';

/** Seis números seguidos o «482 913», también dentro del mensaje completo que copió. */
const six = (v: string): string => (/(?:^|\D)(\d{3})[ .-]?(\d{3})(?!\d)/.exec(v) ?? []).slice(1).join('');

const leave = (): void => {
    void ui.ask('/end', { leave: true }).then(() => ui.restart());
};

/** «Salir de este chat» en el menú, mientras este navegador tenga lo comprobado: para un computador prestado. */
function exit(on: boolean): void {
    if (on === !!out) return;
    if (on) {
        out = h('button', { type: 'button' }, 'Salir de este chat');
        out.addEventListener('click', leave);
        ui.mu.append(out);
    } else {
        out?.remove();
        out = null;
    }
    ui.paint();
}

/** @param acted  la persona acaba de tocar algo: el cursor va al paso que sigue */
function show(acted?: boolean, msg = '', ok?: boolean): void {
    const at = (ui.list.getRootNode() as ShadowRoot).activeElement;
    // Si escribía en la tarjeta (o en el mensaje, y el chat se bloqueó), sigue en el paso nuevo; si no, el cursor no se mueve.
    const here = acted || !!card?.contains(at) || (!!at && !!k?.locked);
    clearTimeout(clock);
    exit(k?.step === 'done');
    if (!k || k.step === 'done') {
        if (card?.isConnected && (k || msg)) {
            const p = h('p', { class: 'dy', role: 'status', tabindex: -1, style: 'outline:0' }, k ? h('span', { 'aria-hidden': 'true' }, '✓ ') : null, k ? 'Listo, ya comprobamos que eres tú.' : msg);
            card.replaceWith(p);
            if (here) p.focus();
        } else {
            card?.remove();
            if (here) ui.ta.focus();
        }
        card = null;
        view = typed = '';
        other = false;
        return;
    }
    const now = Date.now();
    ends = now + (k.expires_in ?? 0) * 1e3;
    next = now + (k.resend_in ?? 0) * 1e3;
    const via = k.via ?? [];
    const s = other ? 'to' : k.step === 'code' && !(k.left && k.expires_in) ? 'gone' : k.step;
    const v = [s, k.channel, k.to, via, k.locked].join('|');
    const drawn = !card?.isConnected || v !== view;
    if (!card || drawn) {
        view = v;
        card?.remove();
        card = draw(s, k, via);
        ui.list.append(card);
    } else if (card.nextSibling && !here) ui.list.append(card); // sigue al final de la conversación
    const inp = card.querySelector('input');
    const note = card.querySelector('[role=alert]');
    if (note && (msg || acted)) {
        note.textContent = msg;
        note.className = ok ? 'vo' : 'e';
        inp?.setAttribute('aria-invalid', String(!!msg && !ok));
    }
    if (acted || (here && drawn)) (inp ?? card.querySelector('button'))?.focus();
    if (acted) inp?.select();
    if (s === 'code') beat();
    // Con el error y la cuenta atrás ya puestos: sin esto, sus últimos botones quedaban detrás de la caja de texto.
    if ((drawn || acted || msg) && !card.nextSibling) ui.down();
}

/** La cuenta atrás de «Mandar otro» y del código. */
function beat(): void {
    const again = card?.querySelector<HTMLButtonElement>('.vr button');
    const wait = Math.ceil((next - Date.now()) / 1e3);
    if (!again || !k) return;
    again.disabled = wait > 0;
    again.textContent = 'Mandar otro' + (wait > 0 ? ' en ' + wait + ' s' : '');
    if (Date.now() >= ends) {
        k.expires_in = 0;
        return show();
    }
    clock = setTimeout(beat, 1e3);
}

function run(path: string, body: Record<string, unknown>, ok = ''): void {
    if (busy) return;
    busy = true;
    const b = card?.querySelector<HTMLButtonElement>('.bt');
    if (b) b.disabled = true;
    void ui.ask(path, body).then((r) => {
        busy = false;
        if (b) b.disabled = false;
        if (r.status === 401) return; // el chat ya siguió con otro código o empezó de nuevo
        const d = r.data;
        const fine = r.status === 200;
        if (d.check !== undefined) k = d.check;
        // Sin el correo de antes (cambió en su ficha), lo escribe.
        if (fine || d.error === 'invalid_address') other = !fine;
        show(true, fine ? ok : d.message || 'No se pudo enviar. Revisa tu conexión e inténtalo otra vez.', fine);
    });
}

/** La tarjeta de cada paso. */
function draw(s: string, c: ChatCheck, via: string[]): HTMLFormElement {
    const wa = c.channel === 'whatsapp';
    const what = wa ? 'WhatsApp' : 'correo';
    const both = via.length > 1;
    const tel = via[0] === 'whatsapp' && !both;
    const mine = both ? 'correo o tu WhatsApp' : tel ? 'WhatsApp' : 'correo';
    const min = Math.ceil((c.expires_in ?? 0) / 60);
    const [title, text, main] = (
        {
            to: ['Comprueba que eres tú', 'Escribe el ' + mine.replace('tu', 'el') + ' que usas con nosotros y te mandamos un código.', 'Mandarme el código'],
            code: ['Escribe el código', 'Si tenemos tu ' + what + ' ' + c.to + ', te llegó un código de seis números. Vence en ' + min + (min === 1 ? ' minuto.' : ' minutos.'), 'Comprobar'],
            gone: ['Ese código ya no sirve', 'Pide otro para seguir.', 'Mandarme otro'],
            locked: ['Comprueba otra vez que eres tú', 'Ya pasó un día. Para seguir en este chat te mandamos un código a tu ' + what + ' ' + c.to + '.', 'Mandarme el código'],
        } as Record<string, [string, string, string]>
    )[s] as [string, string, string];
    const err = uid('e');
    const code = s === 'code';
    const label = code ? 'Código de seis números' : 'Tu ' + mine;
    const inp =
        code || s === 'to'
            ? h('input', {
                  type: tel && !code ? 'tel' : code || both ? 'text' : 'email',
                  inputmode: code ? 'numeric' : tel ? 'tel' : 'email',
                  autocomplete: code ? 'one-time-code' : tel ? 'tel' : 'email',
                  autocapitalize: 'none',
                  class: code ? 'vc' : null,
                  'aria-label': label,
                  'aria-describedby': err,
                  placeholder: code ? '000000' : label,
              })
            : null;
    const link = (t: string, fn: () => void, more?: Record<string, string>): HTMLElement => {
        const b = h('button', { type: 'button', class: 'ln', ...more }, t);
        b.addEventListener('click', fn);
        return b;
    };
    const again = (): void => run('', { again: true }, s === 'locked' ? '' : 'Listo, pedimos otro código.');
    const form = h(
        'form',
        { class: 'kc vk', 'aria-label': title, novalidate: true },
        h('style', null, CSS),
        h('b', null, title),
        h('p', null, text),
        inp,
        h('p', { class: 'e', role: 'alert', id: err }),
        h('button', { type: 'submit', class: 'bt' }, main),
        code ? h('p', { class: 'vo' }, '¿No te llegó? ' + (wa ? 'Revisa que el número esté bien.' : 'Revisa el correo no deseado.')) : null,
        h(
            'div',
            { class: 'vr' },
            code ? link('Mandar otro', again, { 'aria-live': 'off' }) : null,
            code || s === 'gone' ? link(both ? 'Usar otro' : 'Cambiar el ' + what, () => ((other = true), show(true))) : null,
            other && c.step === 'code' ? link('Ya tengo el código', () => ((other = false), show(true))) : null,
            c.locked ? link('Empezar otro chat', leave) : other ? null : link('Ahora no', () => run('/end', {})),
        ),
    );
    if (inp && !code) {
        inp.value = typed;
        inp.addEventListener('input', () => (typed = inp.value));
    }
    const go = (): void => {
        if (!inp) return again();
        if (!code) return typed.trim() ? run('', { to: typed.trim() }) : show(true, 'Escribe tu ' + mine + '.');
        const n = six(inp.value);
        if (!n) return show(true, 'Escribe los seis números del código.');
        if (n !== last) cid = ui.uuid();
        last = n;
        run('/code', { code: n, client_id: cid });
    };
    // Con los seis números puestos (escritos, pegados o del teclado) no hace falta tocar nada más.
    if (code)
        inp?.addEventListener('input', () => {
            const n = six(inp.value);
            if (n && !busy) {
                inp.value = n;
                go();
            }
        });
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        go();
    });
    return form;
}

register({
    chat_check: (_h, _l, _x, slot) => {
        ui = slot as unknown as ChatUi;
        if (busy) return; // la respuesta de lo que acaba de tocar viene en camino
        k = ui.k && { ...ui.k };
        show(false, k?.error);
    },
});
