/*
 * Ruleta (igr-w-wheel.js, M12). El premio lo decide el hub: la ruleta solo gira hasta
 * esa casilla (sin animación si se pide menos movimiento).
 */
import { ink, lum, mix } from './lib/color';
import { h, register } from './lib/dom';
import { capture, frame, type Frame } from './lib/forms';
import { POPUP_CSS, extras } from './lib/popup';
import type { Ctx, Live } from './lib/types';

const CSS =
    '.ws{display:flex;flex-wrap:wrap;gap:20px;align-items:center;justify-content:center}.wb{position:relative;width:240px;height:240px;flex:none}' +
    '.wh{width:100%;height:100%;border-radius:50%;border:4px solid #fff;box-shadow:0 0 0 2px var(--a);position:relative;overflow:hidden}' +
    '.wl{position:absolute;left:50%;top:50%;width:46%;margin-top:-10px;height:20px;transform-origin:0 50%;text-align:right;padding-right:8px;font-weight:700;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    // Mitad izquierda: la etiqueta va del borde hacia el centro, así nunca queda de cabeza.
    '.wl.f{left:auto;right:50%;transform-origin:100% 50%;text-align:left;padding:0 0 0 8px}' +
    '.pt{position:absolute;left:50%;top:-6px;margin-left:-10px;border:10px solid transparent;border-top:18px solid #111827;z-index:1}' +
    // Celular (W2): la ruleta más pequeña para que el botón quepa en la hoja.
    '@media (max-width:600px){.wb{width:180px;height:180px}.ws{gap:12px}}' +
    POPUP_CSS;

/**
 * Colores de las casillas con el color de la marca: la marca y un tono claro (u oscuro, si la marca es clara)
 * intercalados; con un número impar, la última va en el tono intermedio, así dos casillas vecinas nunca son del mismo
 * color (tampoco la última con la primera). El texto de cada una es el que se lee sobre ella (4,5:1).
 */
export function paint(accent: string | undefined, n: number): { bg: string; fg: string }[] {
    const a = lum(accent) >= 0 ? (accent as string) : '#1d4ed8';
    const b = lum(a) > 0.45 ? mix(a, '#000000', 0.55) : mix(a, '#ffffff', 0.8);
    const out: { bg: string; fg: string }[] = [];
    for (let i = 0; i < n; i++) {
        const bg = n > 1 && n % 2 && i === n - 1 ? mix(a, b, 0.5) : i % 2 ? b : a;
        out.push({ bg, fg: ink(bg) });
    }
    return out;
}

/** Ruleta: el hub decide el premio y la ruleta gira hasta esa casilla. */
function wheel(f: Frame, live: Live, x: Ctx): void {
    const slices = (live.content.slices ?? []).slice(0, 12);
    const n = Math.max(slices.length, 1);
    const seg = 360 / n;
    const colors = paint(live.design.accent, slices.length);
    const grad = colors.map((c, i) => c.bg + ' ' + i * seg + 'deg ' + (i + 1) * seg + 'deg').join(',');
    const disc = h('div', { class: 'wh', style: 'background:conic-gradient(' + (grad || 'var(--a) 0 360deg') + ')' });
    const labels = slices.map((s, i) => h('span', { class: 'wl', style: 'color:' + colors[i]?.fg }, s.label));
    // Cada etiqueta se lee derecha con la ruleta quieta y donde se detiene (`r`, el giro de la ruleta).
    const orient = (r: number): void =>
        labels.forEach((l, i) => {
            const t = (i + 0.5) * seg - 90;
            const at = (((t + r) % 360) + 360) % 360;
            const flip = at > 90 && at < 270;
            l.classList.toggle('f', flip);
            l.style.transform = 'rotate(' + (flip ? t - 180 : t) + 'deg)';
        });
    orient(0);
    disc.append(...labels);
    const wb = h('div', { class: 'wb', 'aria-hidden': 'true' }, h('span', { class: 'pt' }), disc);
    const side = h('div', { style: 'flex:1;min-width:220px' });
    const keep = Array.from(f.box.children).filter((n2) => n2.classList.contains('x'));
    f.box.replaceChildren(...keep, h('div', { class: 'ws' }, wb, side), h('p', { class: 'sr' }, 'Premios posibles: ' + slices.map((s) => s.label).join(', ') + '.'));
    capture(f, live, x, {
        into: side,
        extras,
        after: (res, fin) => {
            const idx = slices.findIndex((s) => s.key === res.prize?.key);
            // Sin premio (el cupón no se pudo crear): no gira a ninguna casilla, el mensaje del hub lo explica (0.81.0).
            if (idx < 0) return fin();
            const reduce = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
            const r = 360 * 5 - (idx + 0.5) * seg;
            orient(r);
            disc.style.transition = reduce ? 'none' : 'transform 4s cubic-bezier(.17,.67,.2,1)';
            disc.style.transform = 'rotate(' + r + 'deg)';
            setTimeout(fin, reduce ? 0 : 4200);
        },
    });
}

register({
    spin_wheel: (host, live, x) => {
        if (live) wheel(frame(live, x, host ? 'inline' : 'center', host, CSS), live, x);
    },
});
