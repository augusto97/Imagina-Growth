import type { Component, Editor } from 'grapesjs';
import { type DocEdits, type DocNode, type DocSnapshot, EMAIL_FONTS, type EmailFont, LINK_STYLE_RE, linkColorOf, linkStyle } from './documentStyle';

/*
 * El puente entre «Estilo del correo» (`documentStyle.ts`, puro) y GrapesJS: saca la foto del correo del lienzo y
 * aplica el plan (cabecera `<mj-head>`, `<mj-body>` y cada elemento). Lo que solo se ve en el lienzo —la letra web y el
 * color de los enlaces, que el plugin de MJML no pinta— va en una hoja de estilos propia dentro del iframe.
 */

const STYLE_ID = 'igr-doc-style';

function bodyOf(editor: Editor): Component | undefined {
    return editor.getWrapper()?.findType('mj-body')[0];
}

function headOf(editor: Editor): Component | undefined {
    return editor.getWrapper()?.findType('mj-head')[0];
}

function tagOf(c: Component): string {
    const tag: unknown = c.get('tagName');
    return typeof tag === 'string' ? tag.toLowerCase() : '';
}

/** Los elementos MJML del cuerpo en orden (sin las fichas de Liquid ni los textos sueltos). */
export function bodyNodes(editor: Editor): Component[] {
    const out: Component[] = [];
    const walk = (c: Component) => {
        c.components().forEach((child: Component) => {
            if (tagOf(child).startsWith('mj-')) {
                out.push(child);
                walk(child);
            }
        });
    };
    const body = bodyOf(editor);
    if (body) walk(body);
    return out;
}

function attributesNode(editor: Editor, create: boolean): Component | undefined {
    const head = headOf(editor);
    if (!head) return undefined;
    const found = head.components().filter((c: Component) => tagOf(c) === 'mj-attributes')[0];
    if (found !== undefined || !create) return found;
    return head.append('<mj-attributes></mj-attributes>')[0];
}

function linkStyleNode(editor: Editor): Component | undefined {
    return headOf(editor)
        ?.components()
        .find((c: Component) => tagOf(c) === 'mj-style' && LINK_STYLE_RE.test(innerText(c)));
}

/** El texto de un `<mj-style>`: GrapesJS lo guarda en el propio componente o en un texto hijo. */
function innerText(c: Component): string {
    const own: unknown = c.get('content');
    if (typeof own === 'string' && own.trim() !== '') return own;
    return c
        .components()
        .map((child: Component) => {
            const content: unknown = child.get('content');
            return typeof content === 'string' && content !== '' ? content : child.toHTML();
        })
        .join('');
}

export function docSnapshot(editor: Editor): { snapshot: DocSnapshot; nodes: Component[] } {
    const nodes = bodyNodes(editor);
    const defaults: Record<string, Record<string, string>> = {};
    attributesNode(editor, false)
        ?.components()
        .forEach((c: Component) => {
            defaults[tagOf(c)] = { ...(c.getAttributes() as Record<string, string>) };
        });
    const link = linkStyleNode(editor);
    const snapshot: DocSnapshot = {
        body: { ...((bodyOf(editor)?.getAttributes() ?? {}) as Record<string, string>) },
        defaults,
        link: link ? linkColorOf(innerText(link)) : null,
        nodes: nodes.map((c): DocNode => ({ tag: tagOf(c), attrs: { ...(c.getAttributes() as Record<string, string>) } })),
    };
    return { snapshot, nodes };
}

function fontName(font: EmailFont): string {
    return font.stack.split(',')[0]?.trim().replace(/^['"]|['"]$/g, '') ?? font.label;
}

const WEB_FONT_NAMES = new Set(EMAIL_FONTS.filter((f) => f.href).map((f) => fontName(f).toLowerCase()));

/**
 * Aplica el plan. Lo que cambia en la cabecera (los valores por defecto) o en el cuerpo (el ancho) obliga a volver a
 * pintar todo el cuerpo, porque el plugin compila cada bloque una sola vez con la cabecera y el ancho guardados:
 * `onHeadChanged` los borra antes de pintar.
 */
export function applyDocEdits(editor: Editor, nodes: Component[], edits: DocEdits, onHeadChanged: () => void): void {
    const head = headOf(editor);
    const body = bodyOf(editor);
    const headChanged = Object.keys(edits.defaults).length > 0 || edits.link !== null || edits.webFont !== undefined;
    if (head && headChanged) {
        const attrs = attributesNode(editor, Object.keys(edits.defaults).length > 0);
        for (const [tag, values] of Object.entries(edits.defaults)) {
            const existing = attrs?.components().find((c: Component) => tagOf(c) === tag);
            if (existing) existing.addAttributes(values);
            else attrs?.append(`<${tag} ${Object.entries(values).map(([k, v]) => `${k}="${v.replace(/"/g, '&quot;')}"`).join(' ')}></${tag}>`);
        }
        if (edits.link !== null) {
            const node = linkStyleNode(editor);
            if (node) node.components(linkStyle(edits.link));
            else head.append(`<mj-style>${linkStyle(edits.link)}</mj-style>`);
        }
        if (edits.webFont !== undefined) {
            head.components()
                .filter((c: Component) => tagOf(c) === 'mj-font' && WEB_FONT_NAMES.has(String(c.getAttributes().name ?? '').toLowerCase()))
                .forEach((c: Component) => c.remove());
            if (edits.webFont?.href) head.append(`<mj-font name="${fontName(edits.webFont)}" href="${edits.webFont.href}"></mj-font>`);
        }
    }
    const bodyChanged = Object.keys(edits.body).length > 0;
    if (body && bodyChanged) body.addAttributes(edits.body);
    for (const edit of edits.nodes) {
        nodes[edit.index]?.addAttributes(edit.attrs);
    }
    if (headChanged || bodyChanged) onHeadChanged();
    if (body && (Object.keys(edits.defaults).length > 0 || bodyChanged)) {
        // Los bloques que dependen de los valores por defecto (sin color o letra propios) o del ancho se compilan otra vez.
        body.view?.render();
    }
    syncCanvasDocStyle(editor);
    editor.refresh({ tools: true });
}

/** Lo que el lienzo necesita además del MJML: la letra web cargada y el color de los enlaces del texto. */
export function syncCanvasDocStyle(editor: Editor): void {
    const doc = editor.Canvas.getDocument();
    if (!doc?.head) return;
    const { snapshot } = docSnapshot(editor);
    let style = doc.getElementById(STYLE_ID);
    if (!style) {
        style = doc.createElement('style');
        style.id = STYLE_ID;
        doc.head.appendChild(style);
    }
    const imports = headOf(editor)
        ?.components()
        .filter((c: Component) => tagOf(c) === 'mj-font')
        .map((c: Component) => String(c.getAttributes().href ?? ''))
        .filter((href) => /^https:\/\/fonts\.googleapis\.com\//.test(href))
        .map((href) => `@import url("${href}");`)
        .join('');
    // Sin `!important`: un enlace con su color propio (el del pie, por ejemplo) se queda con el suyo.
    const links = snapshot.link ? `[data-gjs-type="mj-text"] a{color:${snapshot.link}}` : '';
    style.textContent = `${imports}${links}`;
}
