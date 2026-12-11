/*
 * Quiz (igr-w-quiz.js, M12): preguntas con ramas, formulario opcional al final y los
 * productos que responde el hub. Desde la 0.34.0 (W12): barra de progreso, opciones con
 * imagen en tarjetas y el resultado en una rejilla de dos o tres columnas.
 */
import { CARDS_CSS, h, productCard, register, safeUrl, uid } from './lib/dom';
import { capture, frame, head, send, sent, success, type Frame } from './lib/forms';
import type { Ctx, Live, Question, SubmitResult } from './lib/types';

const CSS =
    // Las opciones con el estilo del botón secundario (`s`): siguen el fondo y el texto del tema.
    '.qo{display:grid;gap:8px;margin:12px 0}.qo button{text-align:left}.qo button:hover{border-color:var(--a)}' +
    // Con imagen: tarjetas de dos columnas, la foto arriba y el texto abajo.
    '.qi{grid-template-columns:1fr 1fr}.qi button{display:flex;flex-direction:column;gap:6px;padding:6px;text-align:center}.qi img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:6px}' +
    // La barra de progreso con el color de la marca.
    '.qp{height:6px;margin:4px 0 10px;border-radius:3px;background:rgba(127,127,127,.2);overflow:hidden}.qp i{display:block;height:100%;background:var(--a);transition:width .3s}' +
    CARDS_CSS +
    // El resultado en rejilla: dos columnas en el celular y tres con espacio.
    '.qg .pg{grid-template-columns:repeat(2,1fr);gap:12px}@media(min-width:560px){.qg .pg{grid-template-columns:repeat(3,1fr)}}';

/** Productos del resultado del quiz, en rejilla. */
function products(x: Ctx): (res: SubmitResult) => Node | null {
    return (res) => (res.products && res.products.length ? h('div', { class: 'qg' }, h('ul', { class: 'pg' }, ...res.products.slice(0, 9).map((p) => productCard(p, x.currency)))) : null);
}

/** La siguiente pregunta de una opción: la que dice `next`, o la que sigue en la lista. */
const nextOf = (qs: Question[], i: number, next: string | null | undefined): string | undefined => (next === null ? undefined : next ?? qs[i + 1]?.id);

/**
 * Cuántas preguntas quedan como mucho desde `id`: con ramas, el camino más largo, sin contar dos veces una pregunta
 * (un salto hacia atrás no da vueltas) y con lo ya calculado guardado (hasta 20 preguntas de 12 opciones).
 */
function remaining(qs: Question[], id: string | undefined, memo: Record<string, number>, seen: string[] = []): number {
    const i = qs.findIndex((q) => q.id === id);
    const q = qs[i];
    if (!q || seen.includes(q.id)) return 0;
    if (memo[q.id] != null) return memo[q.id] as number;
    let most = 0;
    for (const o of q.options) most = Math.max(most, remaining(qs, nextOf(qs, i, o.next), memo, seen.concat(q.id)));
    return (memo[q.id] = 1 + most);
}

/** Quiz con ramas: cada opción lleva a `next` (o a la siguiente pregunta) y al final, al formulario o al resultado. */
function quiz(f: Frame, live: Live, x: Ctx): void {
    const qs: Question[] = live.raw.quiz?.questions ?? [];
    const answers: Record<string, string> = {};
    const path: string[] = [];
    const memo: Record<string, number> = {};
    const keep = Array.from(f.box.children).filter((n) => n.classList.contains('x'));
    // El título se queda en cada paso: el diálogo o la sección conservan su nombre accesible.
    const title = (): Node[] => (live.content.title ? [h('h2', { id: f.box.getAttribute('data-title') ?? '' }, live.content.title)] : []);
    const finish = (): void => {
        const c = live.content;
        if (c.fields?.length || c.steps?.length) {
            // Las respuestas viajan con el formulario final.
            capture(f, live, x, { answers, products: products(x) });
            return;
        }
        const wait = h('p', { role: 'status' }, 'Buscando tu resultado…');
        f.box.replaceChildren(...keep, ...title(), wait);
        void send(live, x, { step: 1, fields: {}, consents: {}, answers }).then((r) => {
            if (r.status === 200) {
                sent(f, live, x);
                f.box.replaceChildren(...keep, ...title(), success(live, x, r.data ?? {}, products(x)));
            } else wait.textContent = 'No pudimos mostrar tu resultado.';
        });
    };
    const ask = (qid: string | undefined): void => {
        const q = qs.find((y) => y.id === qid);
        if (!q) {
            finish();
            return;
        }
        const tid = uid('q');
        const pics = q.options.some((o) => safeUrl(o.image));
        const opts = h('div', { class: pics ? 'qo qi' : 'qo', role: 'group', 'aria-labelledby': tid });
        for (const o of q.options) {
            const img = safeUrl(o.image);
            const b = h('button', { type: 'button', class: 's' }, img ? h('img', { src: img, alt: '', loading: 'lazy' }) : null, o.label);
            b.addEventListener('click', () => {
                answers[q.id] = o.key;
                path.push(q.id);
                ask(nextOf(qs, qs.indexOf(q), o.next));
            });
            opts.append(b);
        }
        // «Pregunta 2 de 4»: el total es el camino más largo que queda (con ramas puede terminar antes).
        const n = path.length + 1;
        const total = path.length + remaining(qs, q.id, memo);
        const label = 'Pregunta ' + n + ' de ' + total;
        const bar = h('div', { class: 'qp', role: 'progressbar', 'aria-label': label, 'aria-valuemin': '1', 'aria-valuemax': String(total), 'aria-valuenow': String(n) }, h('i', { style: 'width:' + Math.round((n / total) * 100) + '%' }));
        const back = path.length ? h('button', { type: 'button', class: 's' }, 'Atrás') : null;
        back?.addEventListener('click', () => {
            const prev = path.pop();
            if (prev) delete answers[prev];
            ask(prev);
        });
        const nodes = path.length ? title() : head(f, live.content.title, live.content.body, live.content.image ?? live.design.image);
        f.box.replaceChildren(...keep, ...nodes, h('p', { class: 'sm' }, label), bar, h('h3', { id: tid }, q.text), opts, back ?? '');
        (opts.querySelector('button') as HTMLElement | null)?.focus();
    };
    ask(qs[0]?.id);
}

register({
    quiz: (host, live, x) => {
        if (live) quiz(frame(live, x, host ? 'inline' : 'center', host, CSS), live, x);
    },
});
