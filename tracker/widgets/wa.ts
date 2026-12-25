/*
 * Widget de WhatsApp (igr-w-wa.js, M12): botón flotante con el texto prellenado y el
 * token corto de atribución (tracker/CLAUDE.md §5) que el hub cruza con el mensaje
 * entrante. Envía `cta.clicked` con `wa_ref` antes de abrir WhatsApp.
 *
 * Con contexto (0.30.0, W9; plugin 0.1.10): el color que eligió el comerciante (`bg` y `fg`, ya legibles desde el hub),
 * un saludo arriba del botón según el horario del negocio (`hours`, en la hora del negocio: «Te respondemos en minutos»
 * o «Te respondemos mañana a las 8:00»; se cierra con su X y no vuelve en la sesión) y, en la ficha de un producto, el
 * texto con el nombre y la dirección del producto (`product`).
 *
 * «Llamar por WhatsApp» (0.36.0, plugin 0.1.13): si el hub manda `call` (el número tiene las llamadas de WhatsApp
 * activas y el comerciante lo encendió), un segundo botón redondo arriba del principal con el enlace `wa.me/call/…`.
 * El hub decide todo; aquí solo se pinta el enlace (el paquete tiene un tope de 3 KB).
 */
import { h, overlayHost, place, register, shadow } from './lib/dom';
import { appear, cssVars, nudge, NUDGE_CSS } from './lib/launcher';
import { waGreeting, waLink, waProductText } from './lib/wa';

const CSS =
    // 0.59.0 (plugin 0.1.21): tamaño, forma, sombra y separación como variables del hub, con lo de siempre de respaldo.
    // `--igb` (0.78.0): lo que mide una barra de abajo mientras se ve (lib/pin.ts). `--igs` (0.84.0): lo que sube si otro
    // botón ya está en su esquina.
    ':host{--g:calc(var(--igb,0px) + var(--igs,0px));--y:calc(var(--ob,20px) + var(--g));--x:var(--os,20px);--z:calc(var(--y) + var(--bs,56px) + 10px)}' +
    'a{position:fixed;bottom:var(--y);right:var(--x);z-index:2147482998;display:flex;align-items:center;gap:8px;min-width:var(--bs,56px);height:var(--bs,56px);padding:0 16px;border-radius:var(--br,999px);background:var(--b);color:var(--f);text-decoration:none;font-weight:600;box-shadow:var(--sh,0 6px 20px rgba(0,0,0,.25))}' +
    '.left{right:auto;left:var(--x)}svg{height:50%;flex:none;fill:currentColor}a span{white-space:nowrap}.i{padding:0;justify-content:center}.i span{display:none}' +
    'p{position:fixed;bottom:var(--z);right:var(--x);z-index:2147482998;margin:0;max-width:min(260px,calc(100vw - 40px));padding:10px 34px 10px 14px;border-radius:14px;background:#fff;color:#111827;font-size:14px;line-height:1.35;box-shadow:0 6px 20px rgba(0,0,0,.18);cursor:pointer}' +
    '.c{bottom:var(--z);min-width:44px;height:44px;padding:0;justify-content:center;font-size:20px}.u{bottom:calc(var(--z) + 56px)}' +
    'p button{position:absolute;top:4px;right:4px;width:26px;height:26px;border:0;border-radius:99px;background:none;color:#4b5563;font-size:18px;line-height:1;cursor:pointer}' +
    '@media (max-width:600px){:host{--y:calc(var(--obm,var(--ob,20px)) + var(--g));--x:var(--osm,var(--os,20px))}a span{display:none}a{padding:0 14px}.ml{right:auto;left:var(--x)}.mr{left:auto;right:var(--x)}}' +
    NUDGE_CSS;

const ICON =
    'M16 3C8.8 3 3 8.7 3 15.8c0 2.5.7 4.9 2 7L3 29l6.4-2c2 1.1 4.3 1.7 6.6 1.7 7.2 0 13-5.7 13-12.8S23.2 3 16 3zm0 23.4c-2.1 0-4.1-.6-5.9-1.6l-.4-.2-3.8 1.2 1.2-3.7-.3-.4a10.4 10.4 0 0 1-1.7-5.8C5.1 9.9 10 5.1 16 5.1s10.9 4.8 10.9 10.7S22 26.4 16 26.4zm6-8c-.3-.2-1.9-.9-2.2-1s-.5-.2-.7.2-.8 1-1 1.2-.4.2-.7.1a8.9 8.9 0 0 1-4.4-3.8c-.3-.6.3-.5 1-1.7.1-.2 0-.4 0-.5l-1-2.4c-.3-.6-.5-.5-.7-.5h-.6c-.2 0-.6.1-.9.4-.3.3-1.2 1.1-1.2 2.8s1.2 3.2 1.4 3.4c.2.2 2.4 3.7 5.8 5.1 2.2.9 3 1 4.1.8.7-.1 1.9-.8 2.2-1.5.3-.7.3-1.4.2-1.5l-.6-.4z';

/** El saludo cerrado no vuelve en la sesión (memoria de la sesión, sin identificadores). */
const SEEN = 'igr_wa_g';

register({
    wa_widget: (_host, live, x) => {
        const wa = live?.raw.wa;
        const number = String(wa?.number || '').replace(/\D/g, '');
        if (!live || !wa || number.length < 8 || number.length > 15) throw new Error('wa');
        const d = live.design;
        const host = overlayHost('wa');
        // Solo colores `#…` y la llamada a `https://wa.me/` (la que arma el hub, CallingAccount::callLink): lo demás que
        // llegue no entra al estilo ni al enlace (0.67.0, G18).
        const hex = (v: string | undefined, def: string): string => (/^#[0-9a-f]{3,8}$/i.test(v as string) ? (v as string) : def);
        host.setAttribute('style', cssVars(d) + '--b:' + hex(wa.bg, '#13803A') + ';--f:' + hex(wa.fg, '#fff'));
        const root = shadow(host, CSS);
        // El lado (y desde la 0.59.0, otro lado en el celular).
        const mp = d.mobile_position;
        const side = (wa.position === 'left' ? ' left' : '') + (mp == 'left' || mp == 'right' ? ' m' + mp[0] : '');
        // Lo que se escribe en el editor («Texto del botón») es el título; `cta` queda para los widgets de antes.
        const label = live.content.title || live.content.cta || 'Escríbenos por WhatsApp';
        let text = waProductText(wa.product, (window as { igrPage?: { type?: string; product?: { name?: string } } }).igrPage, location.origin + location.pathname) || wa.text || '';
        const a = h('a', { href: 'https://wa.me/' + number + (text ? '?text=' + encodeURIComponent(text) : ''), target: '_blank', rel: 'noopener', class: (side + (d.launcher == 'icon' || d.launcher == 'rounded' ? ' i' : '')).trim(), 'aria-label': label });
        a.innerHTML = '<svg viewBox="0 0 32 32" aria-hidden="true" focusable="false"><path d="' + ICON + '"/></svg>';
        a.append(h('span', null, label));
        const call = wa.call && /^https:\/\/wa\.me\//.test(wa.call.url) ? wa.call : null;
        const ca = call ? h('a', { href: call.url, target: '_blank', rel: 'noopener', class: 'c' + side, 'aria-label': call.label, title: call.label }, '📞') : null;
        if (__WEB__) {
            // En la página nueva pregunta por el producto que se está viendo.
            place(live.id, host, () => {
                text = waProductText(wa.product, (window as { igrPage?: { type?: string; product?: { name?: string } } }).igrPage, location.origin + location.pathname) || wa.text || '';
                a.href = 'https://wa.me/' + number + (text ? '?text=' + encodeURIComponent(text) : '');
            });
        }
        nudge(a, d.animation);
        a.addEventListener('click', () => {
            // Referencia corta en el mensaje si el sitio tiene activa la atribución de WhatsApp.
            a.href = waLink(x, number, text, label);
            x.mark(live, 'submit');
            x.track('widget.submitted', live);
            x.flush();
        });
        let seen = false;
        try {
            seen = sessionStorage.getItem(SEEN) === '1';
        } catch {
            /* sin almacenamiento */
        }
        const greeting = wa.hours && !seen ? waGreeting(wa.hours) : '';
        // 0.59.0: aparece al cargar, a los N segundos o al bajar el N % de la página.
        return appear(live, x, () => {
            root.append(a);
            if (ca) root.append(ca);
            x.stack(1, a, ca || a);
            if (!greeting) return;
            const close = h('button', { type: 'button', 'aria-label': 'Cerrar' }, '×');
            const p = h('p', { role: 'status', class: (side + (call ? ' u' : '')).trim() }, greeting, close);
            p.addEventListener('click', (e) => {
                if (e.target !== close) return a.click();
                p.remove();
                try {
                    sessionStorage.setItem(SEEN, '1');
                } catch {
                    /* sin almacenamiento */
                }
            });
            root.prepend(p);
        });
    },
});
