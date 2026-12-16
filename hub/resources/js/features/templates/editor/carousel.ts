import type { EmailCatalog } from '../api';
import { type BlockContext, themeOf } from './blocks';

/*
 * Carrusel de productos del correo (modulos.md M08, 0.34.0, revisión de módulos M13). El bloque es Liquid: los
 * productos salen del catálogo del espacio de trabajo **al enviar** (`catalogo.*` y `recomendaciones.*` del hub,
 * `EmailCatalog`), así el correo siempre muestra lo que hay hoy en la tienda. Al soltar el bloque se elige de dónde
 * salen (`CarouselSourceDialog`); sin elegir, quedan las novedades.
 *
 * En el celular las tarjetas se deslizan de lado; en los programas de correo que no deslizan (Outlook de escritorio)
 * quedan una debajo de la otra. Los bucles van dentro de <div>, nunca entre etiquetas de tabla (blocks.ts).
 */

export const CAROUSEL_BLOCK_ID = 'igr-product-carousel';

export type CarouselSource = 'novedades' | 'en_oferta' | 'mas_vendidos' | 'para_ti' | 'categoria';

/** Orden en el que se ofrecen. */
export const CAROUSEL_SOURCES: CarouselSource[] = ['novedades', 'en_oferta', 'mas_vendidos', 'para_ti', 'categoria'];

/** Cuántos productos lleva el carrusel (el tope del hub, `EmailCatalog::LIMIT`). */
export const CAROUSEL_LIMIT = 8;

export interface CarouselChoice {
    source: CarouselSource;
    /** El ID de la categoría de la tienda (solo con `categoria`). */
    category?: string | null;
}

export const DEFAULT_CAROUSEL: CarouselChoice = { source: 'novedades' };

/** El ID de una categoría que se puede poner en Liquid (letras y números, como `EmailCatalog::categoryOf`), o null. */
export function categoryId(raw: string | null | undefined): string | null {
    const id = (raw ?? '').trim();
    return /^[0-9A-Za-z]{1,40}$/.test(id) ? id : null;
}

/** El nombre de la lista para `GET templates/catalog?list=`, o null si falta la categoría. */
export function catalogParam(choice: CarouselChoice): string | null {
    if (choice.source !== 'categoria') return choice.source;
    const id = categoryId(choice.category);
    return id ? `categoria_${id}` : null;
}

/** La lista de Liquid del bucle, o null si falta la categoría. */
export function carouselList(choice: CarouselChoice): string | null {
    switch (choice.source) {
        case 'novedades':
            return 'catalogo.novedades';
        case 'en_oferta':
            return 'catalogo.en_oferta';
        case 'mas_vendidos':
            return 'recomendaciones.mas_vendidos';
        case 'para_ti':
            return 'recomendaciones.para_ti';
        case 'categoria': {
            const param = catalogParam(choice);
            return param ? `catalogo.${param}` : null;
        }
    }
}

/** ¿Se puede poner? (una categoría necesita su ID). */
export function canPlaceCarousel(choice: CarouselChoice): boolean {
    return carouselList(choice) !== null;
}

/** Cuántos productos (o categorías) tiene hoy una lista, para el diálogo; null si no se sabe sin pedirlos. */
export function sourceCount(catalog: EmailCatalog | undefined, source: CarouselSource): number | null {
    if (!catalog?.available) return null;
    if (source === 'novedades' || source === 'en_oferta') return catalog.lists[source];
    if (source === 'categoria') return catalog.categories.length;
    return null;
}

/** El título de muestra del bloque; con una categoría, su nombre. */
export function carouselTitle(ctx: BlockContext, choice: CarouselChoice, categoryName?: string | null): string {
    const name = (categoryName ?? '').trim();
    if (choice.source === 'categoria' && name !== '') return name;
    return ctx.t(`templates.blockCopy.carouselTitle.${choice.source}`);
}

/**
 * Texto para dentro del MJML: sin etiquetas ni Liquid (un nombre de categoría viene de la tienda). Las llaves se
 * quitan: el editor decodifica las entidades y al exportar volverían a ser Liquid.
 */
export function escapeText(value: string): string {
    return value.replace(/[{}]/g, '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

const CARD_WIDTH = 150;

/** El MJML del bloque. Con una elección sin lista (categoría sin ID) quedan las novedades. */
export function carouselContent(ctx: BlockContext, choice: CarouselChoice = DEFAULT_CAROUSEL, title?: string | null): string {
    const placed = canPlaceCarousel(choice) ? choice : DEFAULT_CAROUSEL;
    const list = carouselList(placed) ?? 'catalogo.novedades';
    const heading = escapeText(title && title.trim() !== '' ? title.trim() : carouselTitle(ctx, placed));
    const c = (key: string) => ctx.t(`templates.blockCopy.${key}`);
    const { ink: INK, muted: MUTED, line: LINE, paper, radius } = themeOf(ctx);
    const card =
        `<div style="display:inline-block;white-space:normal;width:${CARD_WIDTH}px;vertical-align:top;margin:0 12px 12px 0;scroll-snap-align:start;text-align:left">` +
        `<a href="{{ p.url }}" style="color:${INK};text-decoration:none">` +
        `{% if p.imagen and p.imagen != "" %}<img src="{{ p.imagen }}" alt="" width="${CARD_WIDTH}" height="${CARD_WIDTH}" style="width:${CARD_WIDTH}px;height:${CARD_WIDTH}px;object-fit:cover;border-radius:8px;border:1px solid ${LINE};display:block;margin-bottom:8px">{% endif %}` +
        `<span style="display:block;font-weight:600">{{ p.nombre }}</span>` +
        `{% if p.en_oferta %}<s style="color:${MUTED}">{{ p.precio_normal | moneda }}</s> {% endif %}<span style="font-weight:600">{{ p.precio | moneda }}</span>` +
        `</a></div>`;
    const row =
        `<div style="overflow-x:auto;overflow-y:hidden;white-space:nowrap;-webkit-overflow-scrolling:touch;scroll-snap-type:x mandatory">` +
        `{% for p in ${list} limit: ${CAROUSEL_LIMIT} %}${card}{% endfor %}</div>`;
    const button =
        `<mj-button href="{{ tienda.url }}" align="left" background-color="${ctx.brand}" color="${ctx.onBrand}" font-size="15px" font-weight="600" border-radius="${radius}px" inner-padding="12px 22px">${escapeText(c('carouselCta'))}</mj-button>`;

    return (
        `<mj-section padding="12px 24px" background-color="${paper}"><mj-column>` +
        `<mj-text font-size="20px" line-height="28px" font-weight="700" color="${INK}" padding-bottom="2px">${heading}</mj-text>` +
        `<mj-text font-size="13px" line-height="18px" color="${MUTED}" padding-top="0" padding-bottom="10px">${escapeText(c('carouselHint'))}</mj-text>` +
        `<mj-text font-size="14px" line-height="20px" color="${INK}" padding-top="0" padding-bottom="0">${row}</mj-text>` +
        button +
        `</mj-column></mj-section>`
    );
}
