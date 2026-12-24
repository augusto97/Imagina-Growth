/*
 * El botón flotante a la medida (0.59.0, plugin 0.1.21, docs/diseno/chat-web.md §8), compartido por el chat de la web
 * (igr-w-chat.js) y el botón de WhatsApp (igr-w-wa.js): el hub manda solo lo que cambia respecto a lo de fábrica
 * (`LauncherStyle::publish`) y aquí solo se aplica. Las formas, los colores y los tamaños son variables CSS con el valor
 * de siempre como respaldo en la hoja de cada paquete; un widget sin cambios se ve igual que antes.
 */
import { pageSignal, placed, type Placed } from './dom';
import type { Ctx, Design, Live, Rule } from './types';

/**
 * Las variables CSS del hub (`vars`) como estilo en línea (solo nombres `--…`; el hub las arma de sus tablas). Un valor
 * que cierra la declaración o carga algo (`;`, llaves, `url(`) no entra (0.67.0, G18).
 */
export function cssVars(d: Design): string {
    let s = '';
    for (const k in d.vars) {
        const v = String(d.vars[k]);
        if (k[1] == '-' && !/[;{}<>]|url\(/i.test(v)) s += k + ':' + v + ';';
    }
    return s;
}

/** A los N segundos (`time`) o al bajar el N % de la página (`scroll`; si no se puede bajar, ya); sin regla, ya. */
export function when(r: Rule | undefined, fn: () => void): void {
    const here = __WEB__ && pageSignal();
    const { mode, value } = r || {};
    const v = Number(value) || 0;
    if (mode == 'time') return void setTimeout(__WEB__ ? () => (here as AbortSignal).aborted || fn() : fn, v * 1e3);
    if (mode != 'scroll') return fn();
    const on = (): void => {
        if (__WEB__ && (here as AbortSignal).aborted) return removeEventListener('scroll', on);
        const max = document.documentElement.scrollHeight - innerHeight;
        if (max > 0 && (scrollY / max) * 100 < v) return;
        removeEventListener('scroll', on);
        fn();
    };
    addEventListener('scroll', on, { passive: true });
    on();
}

/**
 * Muestra el botón cuando toca (`design.appear`). Si espera, la vista (frecuencia y `widget.shown`) se cuenta al aparecer
 * y devuelve `false` para que el runtime no la cuente antes (0.55.0).
 */
export function appear(live: Live, x: Ctx, show: () => void, now?: boolean): false | void {
    const r = live.design.appear;
    if (__WEB__) (placed(live.id) as Placed).wait = (at) => void appear(live, x, show, at);
    if (!r || now) return show();
    when(r, () => {
        show();
        x.mark(live, 'view');
        x.track('widget.shown', live);
    });
    return false;
}

/** Llama la atención tres veces a los `delay` segundos: `zp` latido, `zb` salto, `zs` sacudida (nada con menos movimiento). */
export function nudge(el: Element, a: Design['animation']): void {
    const { kind, delay } = a || {};
    if (kind) setTimeout(() => el.classList.add('z' + kind[0]), (Number(delay) || 0) * 1e3);
}

export const NUDGE_CSS =
    '@media (prefers-reduced-motion:no-preference){.zp{animation:igzp 1s 3}.zb{animation:igzb 1s 3}.zs{animation:igzs .6s 3}' +
    '@keyframes igzp{50%{transform:scale(1.12)}}@keyframes igzb{40%{transform:translateY(-12px)}}@keyframes igzs{25%{transform:rotate(-10deg)}75%{transform:rotate(10deg)}}}';
