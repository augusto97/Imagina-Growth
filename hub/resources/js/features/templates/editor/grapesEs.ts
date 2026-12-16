/**
 * Lo que la traducción de GrapesJS y de grapesjs-mjml deja en inglés en los paneles «Estilo» y «Ajustes».
 * GrapesJS busca primero `styleManager.properties.<id>` y `traitManager.traits.labels.<nombre>`: con estas
 * claves cada propiedad y cada ajuste del correo sale en español aunque el plugin le haya puesto un nombre.
 */
export const STYLE_LABELS: Record<string, string> = {
    width: 'Ancho',
    height: 'Alto',
    'max-width': 'Ancho máximo',
    'min-height': 'Alto mínimo',
    margin: 'Margen',
    'margin-top-sub': 'Arriba',
    'margin-right-sub': 'Derecha',
    'margin-bottom-sub': 'Abajo',
    'margin-left-sub': 'Izquierda',
    padding: 'Espacio interior',
    'padding-top-sub': 'Arriba',
    'padding-right-sub': 'Derecha',
    'padding-bottom-sub': 'Abajo',
    'padding-left-sub': 'Izquierda',
    'inner-padding': 'Espacio dentro del botón',
    'vertical-align': 'Alineación vertical',
    'icon-size': 'Tamaño del ícono',
    'font-family': 'Letra',
    'font-size': 'Tamaño de la letra',
    'font-weight': 'Grosor de la letra',
    'font-style': 'Cursiva',
    'letter-spacing': 'Espacio entre letras',
    'line-height': 'Interlineado',
    'text-align': 'Alineación del texto',
    'text-decoration': 'Subrayado o tachado',
    'text-transform': 'Mayúsculas',
    align: 'Alineación',
    color: 'Color',
    'background-color': 'Color de fondo',
    'container-background-color': 'Fondo del bloque',
    'background-url': 'Imagen de fondo (enlace)',
    'background-repeat': 'Repetir la imagen',
    'background-size': 'Tamaño de la imagen',
    'background-position': 'Posición de la imagen',
    'border-radius': 'Esquinas redondeadas',
    'border-top-left-radius-sub': 'Arriba a la izquierda',
    'border-top-right-radius-sub': 'Arriba a la derecha',
    'border-bottom-right-radius-sub': 'Abajo a la derecha',
    'border-bottom-left-radius-sub': 'Abajo a la izquierda',
    border: 'Borde',
    'border-width-sub': 'Grosor',
    'border-style-sub': 'Estilo',
    'border-color-sub': 'Color',
    'border-detached': 'Un borde por lado',
    'border-width': 'Grosor del borde',
    'border-style': 'Estilo del borde',
    'border-color': 'Color del borde',
};

export const TRAIT_LABELS: Record<string, string> = {
    id: 'Identificador',
    title: 'Texto al pasar el mouse',
    alt: 'Texto si la imagen no carga',
    href: 'Enlace',
    src: 'Imagen',
    target: 'Abrir en',
    rel: 'Relación del enlace',
    'full-width': 'Ocupar todo el ancho',
    'css-class': 'Clase CSS',
    hamburger: 'Menú plegable en el celular',
    'ico-color': 'Color del ícono del menú',
    'ico-size': 'Tamaño del ícono del menú',
    mode: 'Disposición',
    name: 'Red social',
};

type Messages = Record<string, unknown>;

const objectAt = (source: Messages, key: string): Messages => {
    const value = source[key];
    return value !== null && typeof value === 'object' ? (value as Messages) : {};
};

/** La traducción de GrapesJS con lo que le falta; no cambia el objeto que recibe. */
export function withEditorSpanish(es: Messages): Messages {
    const styleManager = objectAt(es, 'styleManager');
    const traitManager = objectAt(es, 'traitManager');
    const traits = objectAt(traitManager, 'traits');
    return {
        ...es,
        styleManager: { ...styleManager, properties: { ...objectAt(styleManager, 'properties'), ...STYLE_LABELS } },
        traitManager: { ...traitManager, traits: { ...traits, labels: { ...objectAt(traits, 'labels'), ...TRAIT_LABELS } } },
    };
}
