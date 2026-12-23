/*
 * El nombre de la pestaña, y del historial (0.84.0): «(3) Leads · Imagina Growth». El número lo pone la bandeja (`titleWithCount`), la
 * marca la pone `lib/brand.ts` y la pantalla la dice el menú o, en un detalle, su propio título («Carlos Osorio»).
 */

const COUNT = /^\(\d+\+?\)\s+/;

let brand: string | null = null;
let route: { name: string; detail: boolean } | null = null;
let heading = '';

/** Cómo se llama la pantalla que se está viendo ('' si todavía no se sabe). */
export function pageName(): string {
    if (route === null || route.detail) return heading || (route?.name ?? '');
    return route.name;
}

function paint(): void {
    const count = COUNT.exec(document.title)?.[0] ?? '';
    brand ??= document.title.slice(count.length);
    const name = pageName();
    const title = `${count}${name === '' ? '' : `${name} · `}${brand}`;
    if (document.title !== title) document.title = title;
}

export function setTitleBrand(name: string): void {
    brand = name;
    paint();
}

/** El nombre que le da el menú; `detail` si es algo de adentro (una persona, una campaña). null fuera del panel. */
export function setRouteName(next: { name: string; detail: boolean } | null): void {
    route = next;
    paint();
}

/** El título (`h1`) que la pantalla muestra. */
export function setHeadingName(name: string): void {
    if (name === heading) return;
    heading = name;
    paint();
}
