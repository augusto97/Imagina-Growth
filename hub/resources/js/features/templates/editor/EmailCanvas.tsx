import grapesjs, { type Component, type Editor } from 'grapesjs';
import 'grapesjs/dist/css/grapes.min.css';
import grapesjsMjmlImport from 'grapesjs-mjml';
import mjmlEsImport from 'grapesjs-mjml/locale/es';
import es from 'grapesjs/locale/es';
import { CodeXml, Layers, LayoutGrid, Maximize2, Minimize2, Monitor, MousePointerClick, Paintbrush, Redo2, SlidersHorizontal, Smartphone, Sparkles, SquareDashed, Undo2, type LucideIcon } from 'lucide-react';
import { forwardRef, useCallback, useEffect, useImperativeHandle, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { SegmentedControl } from '@/components/ui/segmented';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Tooltip } from '@/components/ui/tooltip';
import { useCopilotStatus } from '@/features/copilot/api';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import type { TemplateCategory } from '../api';
import { BLANK_EMAIL_MJML } from '../content';
import { AiEmailDialog } from './AiEmailDialog';
import { type AiEmail, aiCategory, aiEmailBody, aiSubjectLine, withBodyContent } from './aiEmail';
import { iconSvg } from './blockIcons';
import { BLOCK_CATEGORIES, type BlockContext, INK, blocksFor, textOn } from './blocks';
import { EDITOR_TABS, EMAIL_DEVICES, type EditorTab, type EmailDevice, deviceCommand, deviceFromName, droppedRecently, tabOnSelect, withBodyWidth, withHead } from './canvasUi';
import { CAROUSEL_BLOCK_ID, type CarouselChoice, carouselContent } from './carousel';
import { CarouselSourceDialog } from './CarouselSourceDialog';
import { VIDEO_BLOCK_ID, videoContent } from './video';
import { type PlacedVideo, VideoLinkDialog } from './VideoLinkDialog';
import { applyDocEdits, docSnapshot, syncCanvasDocStyle } from './docStyleCanvas';
import { DocumentStylePanel } from './DocumentStylePanel';
import { withEditorSpanish } from './grapesEs';
import { DOC_DEFAULTS, type DocSnapshot, type DocStyle, blockLook, hasEdits, planDocStyle, readDocStyle } from './documentStyle';
import './email-editor.css';
import { LIQUID_ATTR, type Translate, liquidChip, normalizeMjml, wrapLiquid } from './liquid';
import { type PathItem, SelectionPath } from './SelectionPath';
import { VariablePicker } from './VariablePicker';

/*
 * Editor de correo de arrastrar y soltar (GrapesJS + MJML, modulos.md M08).
 * Pesa varios cientos de KB: solo se carga en la pantalla del editor (lazy).
 * El MJML se compila a HTML aquí mismo con el MJML del plugin; el hub guarda los
 * dos y el proyecto de GrapesJS (el editor vuelve a abrir desde el MJML, ver abajo).
 *
 * La interfaz es propia (0.61.0): GrapesJS solo pinta el lienzo y sus paneles (bloques, estilo, ajustes y capas) se
 * montan en las pestañas de la derecha. Arriba del lienzo va una barra con Escritorio o Celular (el celular dentro de un
 * marco de teléfono), las variables, deshacer y rehacer, los contornos, el código y la pantalla completa. Los contornos
 * punteados de todos los bloques ya no salen de entrada: solo al pasar el mouse o al elegir uno, o con su botón.
 *
 * En el lienzo, el Liquid del texto se ve como fichas legibles (`liquid.ts`) y al exportar vuelve a ser el Liquid
 * de siempre; las imágenes cuya dirección es una variable se ven como una imagen de muestra.
 *
 * Al soltar el carrusel de productos se pregunta de dónde salen (`CarouselSourceDialog`) y el bloque se cambia por el
 * de esa lista; si se cierra sin elegir, quedan las novedades.
 *
 * 0.63.0: debajo de la barra va la ruta de lo elegido («Correo › Sección › Columna › Texto», `SelectionPath`) y, sin
 * nada elegido, «Estilo» muestra el estilo de todo el correo (`DocumentStylePanel`, `documentStyle.ts`). El lienzo se
 * vuelve a medir cuando la página se desplaza: GrapesJS guarda dónde está el lienzo y solo lo recalcula si se mueve la
 * ventana, así que al bajar por la página el recuadro del bloque bajo el mouse salía corrido y se elegía otro.
 */

/**
 * Los paquetes UMD o CommonJS llegan, según el empaquetador, como el valor o como `{ default: valor }`. Se
 * desenvuelve hasta llegar al valor.
 */
function unwrapDefault<T>(mod: T): T {
    let current: unknown = mod;
    for (let i = 0; i < 3 && typeof current === 'object' && current !== null && 'default' in current; i++) {
        current = current.default;
    }
    return current as T;
}

const grapesjsMjml = unwrapDefault(grapesjsMjmlImport);
const mjmlEs = unwrapDefault(mjmlEsImport);

/** Lo que solo se ve en el lienzo (nunca va en el correo): fichas de Liquid, imágenes de muestra y el `<mj-head>` oculto. */
const PLACEHOLDER_IMG = `data:image/svg+xml,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80"><rect width="120" height="80" fill="#eef2ff"/><g fill="none" stroke="#a5b4fc" stroke-width="2.5" stroke-linejoin="round"><rect x="42" y="25" width="36" height="30" rx="4"/><circle cx="51" cy="34" r="3"/><path d="M44 52l11-11 8 8 5-5 8 8"/></g></svg>',
)}`;
/*
 * Fichas: el dato del contacto en un tinte suave de la marca, sin borde, del tamaño del texto que lo rodea; las
 * condiciones y listas («Si hay logo», «Por cada producto») en gris, pequeñas y con un rombo de decisión; el «fin»,
 * apenas un contorno. El correo, con su ancho real y una sombra alrededor de sus secciones (un solo papel, sin cortes
 * entre ellas) y aire arriba y abajo en el escritorio. El bloque elegido, con el color de la app; los contornos de
 * todos, solo con su botón y tenues.
 */
const CANVAS_CSS = `
[data-gjs-type="mj-head"]{display:none!important}
.igr-lq{display:inline-block;border-radius:4px;padding:0 .3em;margin:0 1px;font-size:.92em;line-height:1.4;font-weight:500;white-space:nowrap;vertical-align:baseline;cursor:default;user-select:none;font-style:normal;letter-spacing:0;text-transform:none;text-decoration:none}
.igr-lq--var{background:rgba(99,91,255,.1);color:#4338ca;box-shadow:inset 0 0 0 1px rgba(99,91,255,.16)}
.igr-lq--logic{background:#f1f5f9;color:#475569;box-shadow:inset 0 0 0 1px #e2e8f0;font-family:Inter,ui-sans-serif,system-ui,sans-serif;font-size:11px;line-height:18px;padding:0 7px 0 6px;border-radius:999px;vertical-align:middle;font-weight:500}
.igr-lq--logic::before{content:"";display:inline-block;width:5px;height:5px;margin:0 5px 1px 1px;border-radius:1px;background:#94a3b8;transform:rotate(45deg);vertical-align:middle}
.igr-lq--end{background:transparent;color:#94a3b8;box-shadow:inset 0 0 0 1px #e2e8f0;font-family:Inter,ui-sans-serif,system-ui,sans-serif;font-size:10px;line-height:16px;padding:0 6px;border-radius:999px;vertical-align:middle;font-weight:500}
img[src*="{{"],img[src*="%7B%7B"],img[src=""]{content:url("${PLACEHOLDER_IMG}");min-height:40px;min-width:40px;background:#eef2ff;object-fit:cover}
[data-gjs-type="mj-body"]>div{background:transparent!important}
@media (min-width:640px){[data-gjs-type="mj-body"]>div{padding:36px 0 56px}}
[data-gjs-type="mj-body"]>div>[data-gjs-type]>div>div{box-shadow:0 0 0 1px rgba(15,23,42,.06),0 10px 30px -10px rgba(15,23,42,.18);clip-path:inset(0 -48px)}
[data-gjs-type="mj-body"]>div>[data-gjs-type]:first-child>div>div{clip-path:inset(-48px -48px 0 -48px)}
[data-gjs-type="mj-body"]>div>[data-gjs-type]:last-child>div>div{clip-path:inset(0 -48px -48px -48px)}
[data-gjs-type="mj-body"]>div>[data-gjs-type]:only-child>div>div{clip-path:none}
.gjs-selected{outline:2px solid oklch(0.53 0.2 282)!important;outline-offset:-2px!important}
.gjs-dashed [data-gjs-highlightable]{outline:1px dashed rgba(99,91,255,.35)!important;outline-offset:-1px!important}
`;
const CANVAS_CSS_URL = `data:text/css;charset=utf-8,${encodeURIComponent(CANVAS_CSS)}`;

const OUTLINE_COMMAND = 'core:component-outline';
/** Avisa que la cabecera o el ancho del correo cambiaron («Estilo del correo»): el lienzo vuelve a leerlos. */
const HEAD_CHANGED = 'igr:head-changed';
const TAB_ICON: Record<EditorTab, LucideIcon> = { blocks: LayoutGrid, style: Paintbrush, settings: SlidersHorizontal, layers: Layers };

export interface EmailOutput {
    mjml: string;
    html: string;
    state: string;
    errors: string[];
}

export interface EmailCanvasHandle {
    /** Inserta una variable en el texto que se está editando. false si no hay ninguno. */
    insertVariable: (expr: string) => boolean;
    setDevice: (device: EmailDevice) => void;
    output: () => EmailOutput | null;
}

interface Props {
    mjml: string | null;
    state: string | null;
    readOnly?: boolean;
    /** Qué bloques se ofrecen: sin tienda no hay carrito, cupón ni puntos; sin servicios, ni citas ni cotizaciones. */
    business?: { store: boolean; services: boolean };
    /** Color de la marca (#RRGGBB) para los botones de los bloques y la paleta. */
    brand?: string | null;
    /** La categoría de la plantilla: el correo de «Crear con IA» de una de utilidad solo informa. */
    category?: TemplateCategory;
    /** «Crear con IA» con «Usar también el asunto y el preencabezado»: sin esto, no se ofrece llenarlos. */
    onSubjectLines?: (lines: { subject: string; preheader: string }) => void;
    onChange: (output: EmailOutput) => void;
}

function compile(editor: Editor): EmailOutput {
    const mjml = String(editor.runCommand('mjml-code') ?? '');
    const result = editor.runCommand('mjml-code-to-html') as { html?: string; errors?: { formattedMessage?: string; message?: string }[] } | undefined;
    return {
        mjml,
        html: result?.html ?? '',
        state: JSON.stringify(editor.getProjectData()),
        errors: (result?.errors ?? []).map((e) => e.formattedMessage ?? e.message ?? '').filter((m) => m !== ''),
    };
}

/** Lo que el parser de GrapesJS lee: MJML que el parser HTML entiende y el Liquid del texto como fichas. */
export function prepareForCanvas(input: string): string {
    return wrapLiquid(normalizeMjml(input));
}

/**
 * Fichas de Liquid: un componente que en el lienzo se ve como «Nombre del negocio» o «Si hay logo» y al exportar
 * devuelve la expresión tal cual. No se selecciona ni se arrastra: es parte de su texto (se borra con la tecla de
 * borrar al editarlo).
 */
function liquidPlugin(t: Translate) {
    return (editor: Editor) => {
        // Una imagen cuya dirección es una variable (`{{ tienda.logo }}`) no carga en el lienzo. GrapesJS cambiaba su
        // `src` en la página por su ícono de imagen rota y, al terminar de editar ese texto, ese ícono quedaba guardado
        // en lugar de la variable. Sin ese reemplazo el `src` no se toca y el CSS del lienzo muestra la imagen de muestra.
        editor.Components.addType('image', { model: { defaults: { fallback: '' } } });
        editor.Components.addType('igr-liquid', {
            isComponent: (el: HTMLElement) => {
                const expr = typeof el.getAttribute === 'function' ? el.getAttribute(LIQUID_ATTR) : null;
                return expr !== null ? { type: 'igr-liquid', liquid: expr, components: [] } : false;
            },
            model: {
                defaults: {
                    tagName: 'span',
                    liquid: '',
                    draggable: false,
                    droppable: false,
                    copyable: false,
                    selectable: false,
                    hoverable: false,
                    highlightable: false,
                    layerable: false,
                    editable: false,
                    stylable: false,
                    badgable: false,
                },
                toHTML() {
                    const raw: unknown = this.get('liquid');
                    return typeof raw === 'string' ? raw : '';
                },
            },
            view: {
                onRender({ el, model }: { el: HTMLElement; model: { get: (k: string) => unknown } }) {
                    const raw = model.get('liquid');
                    const expr = typeof raw === 'string' ? raw : '';
                    const chip = liquidChip(expr, t);
                    el.textContent = chip.label;
                    el.className = `igr-lq igr-lq--${chip.kind}`;
                    el.setAttribute('contenteditable', 'false');
                    el.setAttribute(LIQUID_ATTR, expr);
                    el.setAttribute('title', expr);
                },
            },
        });
    };
}

type MjmlParser = (mjml: string, options?: object) => unknown;

/** Lo de la cabecera del correo que cambia cómo se ven los bloques: los valores por defecto y las fuentes. */
function canvasHead(editor: Editor): string {
    const head = editor.getWrapper()?.findType('mj-head')[0];
    if (!head) return '';
    return head
        .components()
        .filter((c: Component) => ['mj-attributes', 'mj-font'].includes(c.get('tagName') ?? ''))
        .map((c: Component) => c.toHTML())
        .join('');
}

/**
 * El plugin de MJML compila cada bloque del lienzo por separado y sin el `<mj-head>` del correo, así que no aplicaba
 * sus `<mj-attributes>`: las secciones blancas se veían del gris del fondo y la letra era otra. Se envuelve su
 * compilador para ponerle esa cabecera (`withHead`) y el ancho del correo (`withBodyWidth`); el correo completo, que
 * ya los trae, se compila igual.
 */
function headInCanvas(editor: Editor, { opt }: { opt: { mjmlParser: MjmlParser } }) {
    const base = opt.mjmlParser;
    let cached: { head: string; width: string } | null = null;
    editor.on(`update ${HEAD_CHANGED}`, () => {
        cached = null;
    });
    opt.mjmlParser = (mjml, options) => {
        cached ??= { head: canvasHead(editor), width: String(editor.getWrapper()?.findType('mj-body')[0]?.getAttributes().width ?? '') };
        return base(withBodyWidth(withHead(mjml, cached.head), cached.width), options);
    };
}

/** Lo elegido y lo que lo contiene, desde la sección hasta el bloque (sin el cuerpo del correo). */
function selectionPath(editor: Editor): Component[] {
    const out: Component[] = [];
    let current: Component | undefined = editor.getSelected();
    while (current && !['mj-body', 'wrapper', 'mjml'].includes(String(current.get('type')))) {
        out.unshift(current);
        current = current.parent();
    }
    return out;
}

function sameStyle(a: DocStyle, b: DocStyle): boolean {
    return (Object.keys(a) as (keyof DocStyle)[]).every((k) => a[k] === b[k]);
}

/** Botón de ícono de la barra del lienzo, con su nombre al pasar el mouse. */
function ToolButton({ label, icon: Icon, onClick, disabled, pressed }: { label: string; icon: LucideIcon; onClick: () => void; disabled?: boolean; pressed?: boolean }) {
    return (
        <Tooltip content={label} side="bottom">
            <Button
                type="button"
                variant="ghost"
                size="icon"
                className={cn('igr:size-8 igr:text-muted-foreground igr:hover:text-foreground', pressed && 'igr:bg-brand-soft igr:text-brand-soft-foreground igr:hover:bg-brand-soft')}
                aria-label={label}
                aria-pressed={pressed}
                disabled={disabled}
                onClick={onClick}
            >
                <Icon />
            </Button>
        </Tooltip>
    );
}

/** Lo que se ve en «Estilo» o «Ajustes» sin un bloque elegido. */
function PickHint({ children }: { children: ReactNode }) {
    return (
        <div className="igr:flex igr:flex-col igr:items-center igr:gap-3 igr:px-6 igr:py-12 igr:text-center">
            <span className="igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-xl igr:bg-muted igr:text-muted-foreground">
                <MousePointerClick className="igr:size-5" aria-hidden />
            </span>
            <p className="igr:max-w-[240px] igr:text-[13px] igr:leading-relaxed igr:text-muted-foreground">{children}</p>
        </div>
    );
}

export const EmailCanvas = forwardRef<EmailCanvasHandle, Props>(function EmailCanvas({ mjml, state, readOnly = false, business, brand, category = 'marketing', onSubjectLines, onChange }, ref) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // «Crear con IA» solo con permiso de usar la IA y la IA disponible para este negocio.
    const canAi = useCan('useAi') && !readOnly;
    const copilot = useCopilotStatus(workspace.id, canAi);
    const aiReady = canAi && copilot.data?.available === true;
    const [aiOpen, setAiOpen] = useState(false);
    const container = useRef<HTMLDivElement>(null);
    const blocksEl = useRef<HTMLDivElement>(null);
    const styleEl = useRef<HTMLDivElement>(null);
    const traitsEl = useRef<HTMLDivElement>(null);
    const layersEl = useRef<HTMLDivElement>(null);
    const editorRef = useRef<Editor | null>(null);
    const onChangeRef = useRef(onChange);
    useLayoutEffect(() => {
        onChangeRef.current = onChange;
    });
    // El carrusel recién soltado, esperando que se elija de dónde salen sus productos.
    const [carousel, setCarousel] = useState<{ place: (choice: CarouselChoice, title: string | null) => void } | null>(null);
    // El video recién soltado, esperando su enlace.
    const [video, setVideo] = useState<{ place: (video: PlacedVideo) => void } | null>(null);
    // Rearma los bloques del panel con el estilo del correo (lo pone el efecto que crea el editor).
    const rethemeRef = useRef<(snapshot: DocSnapshot, style: DocStyle) => void>(() => undefined);
    // El contexto de los bloques con el estilo del correo de ahora (lo usa «Crear con IA»).
    const ctxRef = useRef<BlockContext | null>(null);
    const [device, setDeviceState] = useState<EmailDevice>('desktop');
    const [tab, setTab] = useState<EditorTab>('blocks');
    const [selected, setSelected] = useState(false);
    const [outlines, setOutlines] = useState(false);
    const [history, setHistory] = useState({ undo: false, redo: false });
    // La ruta de lo elegido (`cid` → componente para volver a elegirlo con un clic).
    const [path, setPath] = useState<PathItem[]>([]);
    const pathRef = useRef(new Map<string, Component>());
    // «Estilo del correo»: lo que muestra el panel y lo que ya tiene el correo (el punto de partida del plan).
    const [docStyle, setDocStyle] = useState<DocStyle>(DOC_DEFAULTS);
    const appliedRef = useRef<DocStyle>(DOC_DEFAULTS);
    const docTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
    // «Pantalla completa» ocupa toda la ventana del navegador (no la del sistema): así los menús y las ventanas de la
    // app, que se abren fuera del editor, se siguen viendo encima.
    const [expanded, setExpanded] = useState(false);
    // En el celular, Escritorio y Celular van como íconos para que la barra quepa.
    const phone = useMedia(PHONE_QUERY);

    useEffect(() => {
        if (!container.current) return;
        const translate: Translate = (key, opts) => (opts ? t(key, opts) : t(key));
        const brandColor = brand && /^#[0-9a-f]{6}$/i.test(brand) ? brand : INK;
        // El editor abre desde el MJML (la fuente de verdad que se envía); el proyecto guardado solo si no hay MJML.
        let projectData: object | undefined;
        if ((!mjml || mjml.trim() === '') && state) {
            try {
                projectData = JSON.parse(state) as object;
            } catch {
                projectData = undefined;
            }
        }
        const editor = grapesjs.init({
            container: container.current,
            height: '100%',
            width: 'auto',
            fromElement: false,
            storageManager: false,
            telemetry: false,
            i18n: { locale: 'es', detectLocale: false, messages: { es: withEditorSpanish(es) } },
            parser: { optionsHtml: { preParser: (input: string) => prepareForCanvas(input) } },
            canvas: { styles: [CANVAS_CSS_URL] },
            // Sin los paneles de GrapesJS: la barra y las pestañas son de la app.
            panels: { defaults: [] },
            deviceManager: { devices: EMAIL_DEVICES.map((d) => ({ ...d })) },
            ...(blocksEl.current ? { blockManager: { appendTo: blocksEl.current } } : {}),
            ...(styleEl.current ? { styleManager: { appendTo: styleEl.current } } : {}),
            ...(traitsEl.current ? { traitManager: { appendTo: traitsEl.current } } : {}),
            // Las capas empiezan en el cuerpo del correo: sin «Mjml» ni la cabecera, que no se editan aquí.
            ...(layersEl.current ? { layerManager: { appendTo: layersEl.current, root: '[data-gjs-type="mj-body"]' } } : {}),
            colorPicker: {
                showPalette: true,
                showInput: true,
                showInitial: true,
                preferredFormat: 'hex',
                chooseText: translate('templates.editor.colorChoose'),
                cancelText: translate('templates.editor.colorCancel'),
                palette: [
                    [brandColor, INK, '#374151', '#6b7280', '#e5e7eb', '#f9fafb', '#ffffff'],
                    ['#4f46e5', '#2563eb', '#0891b2', '#059669', '#65a30d', '#25d366'],
                    ['#d97706', '#ea580c', '#dc2626', '#db2777', '#9333ea', '#f59e0b'],
                ],
            },
            plugins: [
                (e) =>
                    grapesjsMjml(e, {
                        resetBlocks: true,
                        // Los tamaños son los de `EMAIL_DEVICES` y se eligen en la barra de arriba del lienzo.
                        resetDevices: false,
                        blocks: [],
                        useCustomTheme: false,
                        columnsPadding: '0',
                        imagePlaceholderSrc: '',
                        customComponents: [headInCanvas],
                        i18n: { es: mjmlEs },
                    }),
                liquidPlugin(translate),
            ],
            ...(projectData ? { projectData } : {}),
        });
        if (!projectData) editor.setComponents(mjml && mjml.trim() !== '' ? mjml : BLANK_EMAIL_MJML);

        // El contexto de los bloques sigue el estilo del correo (`retheme`): uno nuevo no desentona con el resto.
        let ctx: BlockContext = { brand: brandColor, onBrand: textOn(brandColor), origin: window.location.origin, t: translate };
        ctxRef.current = ctx;
        const offered = blocksFor(business ?? { store: true, services: true });
        rethemeRef.current = (snapshot, style) => {
            const look = blockLook(snapshot, style, brandColor);
            ctx = { ...ctx, ...look };
            ctxRef.current = ctx;
            for (const block of offered) editor.Blocks.get(block.id).set('content', block.content(ctx));
        };
        for (const block of offered) {
            editor.Blocks.add(block.id, {
                label: translate(`templates.blocks.items.${block.id}`),
                category: {
                    id: block.category,
                    label: translate(`templates.blocks.categories.${block.category}`),
                    order: BLOCK_CATEGORIES.indexOf(block.category),
                    open: block.category !== 'sections',
                },
                media: iconSvg(block.icon),
                content: block.content(ctx),
                attributes: { title: translate(`templates.blocks.items.${block.id}`) },
            });
        }

        let droppedAt: number | null = null;
        editor.on('block:drag:stop', (component, block) => {
            droppedAt = Date.now();
            if (readOnly || !component) return;
            if (block.getId() === VIDEO_BLOCK_ID) {
                setVideo({
                    place: (picked) => {
                        if (!component.parent()) return;
                        const [placed] = component.replaceWith(videoContent(ctx, picked));
                        if (placed) editor.select(placed);
                    },
                });
                return;
            }
            if (block.getId() !== CAROUSEL_BLOCK_ID) return;
            setCarousel({
                place: (choice, title) => {
                    // Si ya lo quitaron del correo mientras elegían, no se vuelve a poner.
                    if (!component.parent()) return;
                    const [placed] = component.replaceWith(carouselContent(ctx, choice, title));
                    if (placed) editor.select(placed);
                },
            });
        });
        /** Lee otra vez el estilo de todo el correo (al abrir, al deshacer y al volver a «Correo»). */
        const readDoc = () => {
            const { snapshot } = docSnapshot(editor);
            const style = readDocStyle(snapshot);
            appliedRef.current = style;
            setDocStyle(style);
            syncCanvasDocStyle(editor);
            rethemeRef.current(snapshot, style);
        };
        // Al hacer clic en un bloque del correo se abre su estilo; al soltar uno nuevo se sigue en «Bloques».
        editor.on('component:toggled', () => {
            const has = editor.getSelected() !== undefined;
            setSelected(has);
            const chain = selectionPath(editor);
            pathRef.current = new Map(chain.map((c) => [c.cid, c]));
            setPath(chain.map((c) => ({ id: c.cid, label: c.getName() })));
            if (has) setTab((current) => tabOnSelect(current, { justDropped: droppedRecently(droppedAt, Date.now()) }));
            else if (docTimer.current === undefined) readDoc();
        });
        editor.on('change:device', () => setDeviceState(deviceFromName(editor.getDevice())));
        editor.on(`run:${OUTLINE_COMMAND}`, () => setOutlines(true));
        editor.on(`stop:${OUTLINE_COMMAND}`, () => setOutlines(false));

        if (readOnly) {
            editor.Commands.run('core:preview');
        }

        const syncHistory = () => setHistory({ undo: editor.UndoManager.hasUndo(), redo: editor.UndoManager.hasRedo() });
        let timer: ReturnType<typeof setTimeout> | undefined;
        let ready = false;
        editor.on('load', () => {
            ready = true;
            // Lo de abrir la plantilla no cuenta como un cambio que se pueda deshacer.
            editor.UndoManager.clear();
            syncHistory();
            readDoc();
        });
        editor.on('update', () => {
            if (!ready) return;
            syncHistory();
            clearTimeout(timer);
            timer = setTimeout(() => onChangeRef.current(compile(editor)), 500);
        });
        editor.on('undo redo', () => {
            syncHistory();
            // Un cambio del panel que todavía no se aplicaba ya no corresponde a lo que hay en el correo.
            clearTimeout(docTimer.current);
            docTimer.current = undefined;
            // Deshacer un cambio de «Estilo del correo» vuelve atrás la cabecera, que el lienzo no vuelve a pintar solo.
            const style = readDocStyle(docSnapshot(editor).snapshot);
            if (!sameStyle(style, appliedRef.current)) {
                editor.trigger(HEAD_CHANGED);
                editor.getWrapper()?.findType('mj-body')[0]?.view?.render();
                editor.refresh({ tools: true });
            }
            readDoc();
        });
        editorRef.current = editor;

        // GrapesJS guarda dónde está el lienzo en la página y solo lo vuelve a medir si se mueve la ventana; la app se
        // desplaza dentro de un contenedor, así que el recuadro del bloque bajo el mouse salía corrido. Se vuelve a medir
        // con cualquier desplazamiento de la página (no del lienzo, que GrapesJS ya sigue) y al cambiar de tamaño.
        let frame = 0;
        const remeasure = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => editor.refresh({ tools: true }));
        };
        document.addEventListener('scroll', remeasure, { capture: true, passive: true });
        window.addEventListener('resize', remeasure);
        const resizes = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(remeasure);
        resizes?.observe(container.current);

        return () => {
            clearTimeout(timer);
            clearTimeout(docTimer.current);
            cancelAnimationFrame(frame);
            document.removeEventListener('scroll', remeasure, { capture: true });
            window.removeEventListener('resize', remeasure);
            resizes?.disconnect();
            editor.destroy();
            editorRef.current = null;
        };
        // Se crea una sola vez por plantilla: el padre cambia la `key` al abrir otra.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Con la pantalla completa, Esc vuelve; y el lienzo se vuelve a medir al cambiar de tamaño.
    useEffect(() => {
        editorRef.current?.refresh();
        if (!expanded) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape' && !document.querySelector('[role="dialog"], [role="menu"]')) setExpanded(false);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [expanded]);

    /** Un cambio del panel «Estilo del correo»: se ve al instante en el panel y se aplica al correo un momento después. */
    const changeDocStyle = useCallback((next: DocStyle) => {
        setDocStyle(next);
        clearTimeout(docTimer.current);
        docTimer.current = setTimeout(() => {
            docTimer.current = undefined;
            const editor = editorRef.current;
            if (!editor) return;
            const { snapshot, nodes } = docSnapshot(editor);
            const edits = planDocStyle(snapshot, appliedRef.current, next);
            appliedRef.current = next;
            if (hasEdits(edits)) applyDocEdits(editor, nodes, edits, () => editor.trigger(HEAD_CHANGED));
            rethemeRef.current(snapshot, next);
        }, 150);
    }, []);

    const pickInPath = useCallback((id: string) => {
        const component = pathRef.current.get(id);
        if (component) editorRef.current?.select(component);
    }, []);

    const pickRoot = useCallback(() => {
        editorRef.current?.select();
        setTab('style');
    }, []);

    const changeDevice = useCallback((next: EmailDevice) => {
        setDeviceState(next);
        editorRef.current?.runCommand(deviceCommand(next));
    }, []);

    /** El correo de la IA armado con el estilo del correo abierto y compilado, para la vista previa (sin tocar el lienzo). */
    const composeAi = useCallback(
        (email: AiEmail): string => {
            const editor = editorRef.current;
            const ctx = ctxRef.current;
            if (!editor || !ctx) return '';
            const doc = withBodyContent(String(editor.runCommand('mjml-code') ?? ''), aiEmailBody(email.sections, ctx, aiCategory(category)));
            const result = editor.runCommand('mjml-code-to-html', { mjml: doc }) as { html?: string } | undefined;
            return result?.html ?? '';
        },
        [category],
    );

    /** «Usar este correo»: reemplaza el contenido del correo (la cabecera y el fondo se quedan) en un solo paso de deshacer. */
    const applyAi = useCallback(
        (email: AiEmail, withSubject: boolean) => {
            const editor = editorRef.current;
            const ctx = ctxRef.current;
            const body = editor?.getWrapper()?.findType('mj-body')[0];
            if (!editor || !ctx || !body) return;
            editor.select();
            body.components(aiEmailBody(email.sections, ctx, aiCategory(category)));
            editor.refresh({ tools: true });
            if (withSubject) onSubjectLines?.(aiSubjectLine(email));
            setTab('blocks');
            toast.success(t('templates.ai.used'));
        },
        [category, onSubjectLines, t],
    );

    const insertVariable = useCallback((expr: string) => {
        const editor = editorRef.current;
        const rte = editor?.RichTextEditor.globalRte;
        if (!editor || !editor.getEditing() || !rte) return false;
        // Como ficha: al terminar de editar el texto vuelve a leerse como Liquid (`prepareForCanvas`).
        rte.insertHTML(expr);
        return true;
    }, []);

    useImperativeHandle(ref, () => ({
        insertVariable,
        setDevice: changeDevice,
        output: () => (editorRef.current ? compile(editorRef.current) : null),
    }));

    const runCommand = (command: string) => {
        editorRef.current?.runCommand(command);
    };
    const toggleOutlines = () => {
        const editor = editorRef.current;
        if (!editor) return;
        if (editor.Commands.isActive(OUTLINE_COMMAND)) editor.stopCommand(OUTLINE_COMMAND);
        else editor.runCommand(OUTLINE_COMMAND);
    };

    return (
        <div
            data-device={device}
            className={cn(
                'igr-email-canvas igr:flex igr:flex-col igr:overflow-hidden igr:border igr:bg-card',
                expanded ? 'igr:fixed igr:inset-0 igr:z-50 igr:h-dvh' : 'igr:h-full igr:min-h-[560px] igr:rounded-xl igr:shadow-xs',
                readOnly && 'is-readonly',
            )}
        >
            <div role="toolbar" aria-label={t('templates.editor.toolbar.label')} className="igr:flex igr:h-12 igr:shrink-0 igr:items-center igr:gap-1 igr:border-b igr:px-2 igr:sm:px-3">
                <SegmentedControl
                    value={device}
                    onChange={changeDevice}
                    label={t('templates.preview.device')}
                    size="sm"
                    iconOnly={phone}
                    className="igr:shrink-0"
                    options={[
                        { value: 'desktop', label: t('templates.preview.desktop'), icon: Monitor },
                        { value: 'mobile', label: t('templates.preview.mobile'), icon: Smartphone },
                    ]}
                />
                {!readOnly ? (
                    <>
                        <span className="igr:mx-1.5 igr:h-5 igr:w-px igr:bg-border" aria-hidden />
                        <ToolButton label={t('templates.editor.toolbar.undo')} icon={Undo2} onClick={() => runCommand('core:undo')} disabled={!history.undo} />
                        <ToolButton label={t('templates.editor.toolbar.redo')} icon={Redo2} onClick={() => runCommand('core:redo')} disabled={!history.redo} />
                    </>
                ) : null}
                <div className="igr:ml-auto igr:flex igr:items-center igr:gap-1">
                    {aiReady ? (
                        phone ? (
                            <ToolButton label={t('templates.ai.open')} icon={Sparkles} onClick={() => setAiOpen(true)} />
                        ) : (
                            <Button type="button" size="sm" variant="ghost" className="igr:text-brand igr:hover:text-brand" onClick={() => setAiOpen(true)}>
                                <Sparkles />
                                {t('templates.ai.open')}
                            </Button>
                        )
                    ) : null}
                    {!readOnly ? (
                        <>
                            <VariablePicker
                                size={phone ? 'icon' : 'sm'}
                                onPick={(expr) => {
                                    if (!insertVariable(expr)) {
                                        void navigator.clipboard.writeText(expr).catch(() => undefined);
                                        toast.success(t('templates.variables.copied'));
                                    }
                                }}
                            />
                            <span className="igr:mx-1 igr:h-5 igr:w-px igr:bg-border" aria-hidden />
                            <ToolButton label={t('templates.editor.toolbar.outlines')} icon={SquareDashed} onClick={toggleOutlines} pressed={outlines} />
                        </>
                    ) : null}
                    <ToolButton label={t('templates.editor.toolbar.code')} icon={CodeXml} onClick={() => runCommand('export-template')} />
                    <ToolButton
                        label={expanded ? t('templates.editor.toolbar.collapse') : t('templates.editor.toolbar.expand')}
                        icon={expanded ? Minimize2 : Maximize2}
                        onClick={() => setExpanded((v) => !v)}
                        pressed={expanded}
                    />
                </div>
            </div>
            {!readOnly ? <SelectionPath items={path} onPick={pickInPath} onRoot={pickRoot} /> : null}
            <div className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col igr:md:flex-row">
                <div className="igr-email-stage igr:relative igr:min-h-[420px] igr:min-w-0 igr:flex-1">
                    <div ref={container} className="igr:absolute igr:inset-0" />
                </div>
                <Tabs
                    value={tab}
                    onValueChange={(v) => setTab(v as EditorTab)}
                    className={cn(
                        'igr-email-panel igr:flex igr:h-[380px] igr:shrink-0 igr:flex-col igr:border-t igr:bg-card igr:md:h-auto igr:md:w-[296px] igr:md:border-t-0 igr:md:border-l igr:xl:w-[332px]',
                        readOnly && 'igr:hidden',
                    )}
                >
                    <TabsList aria-label={t('templates.editor.tabs.label')} className="igr:gap-0 igr:px-1.5">
                        {EDITOR_TABS.map((key) => {
                            const Icon = TAB_ICON[key];
                            return (
                                <TabsTrigger key={key} value={key} className="igr:flex-1 igr:justify-center igr:gap-1.5 igr:px-2 igr:py-2.5 igr:inline-flex igr:items-center">
                                    <Icon className="igr:size-3.5" aria-hidden />
                                    {t(`templates.editor.tabs.${key}`)}
                                </TabsTrigger>
                            );
                        })}
                    </TabsList>
                    {/* Los paneles de GrapesJS viven siempre montados (se ocultan); sin el bloque elegido, una ayuda. */}
                    <TabsContent value="blocks" forceMount className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0 igr:data-[state=inactive]:hidden">
                        <p className="igr:px-4 igr:pt-3 igr:pb-1 igr:text-xs igr:leading-relaxed igr:text-muted-foreground">{t('templates.editor.canvasHelp')}</p>
                        <div ref={blocksEl} />
                    </TabsContent>
                    <TabsContent value="style" forceMount className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0 igr:data-[state=inactive]:hidden">
                        {selected ? null : <DocumentStylePanel value={docStyle} brand={brand ?? null} onChange={changeDocStyle} />}
                        <div ref={styleEl} className={selected ? undefined : 'igr:hidden'} />
                    </TabsContent>
                    <TabsContent value="settings" forceMount className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0 igr:data-[state=inactive]:hidden">
                        {selected ? null : <PickHint>{t('templates.editor.settingsEmpty')}</PickHint>}
                        <div ref={traitsEl} className={selected ? undefined : 'igr:hidden'} />
                    </TabsContent>
                    <TabsContent value="layers" forceMount className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0 igr:data-[state=inactive]:hidden">
                        <div ref={layersEl} />
                    </TabsContent>
                </Tabs>
            </div>
            {aiOpen ? (
                <AiEmailDialog
                    open
                    onOpenChange={setAiOpen}
                    category={category}
                    business={workspace.name}
                    compose={composeAi}
                    onUse={applyAi}
                    canFillSubject={onSubjectLines !== undefined}
                />
            ) : null}
            {video ? (
                <VideoLinkDialog
                    open
                    onOpenChange={(open) => {
                        if (!open) setVideo(null);
                    }}
                    onPick={video.place}
                />
            ) : null}
            {carousel ? (
                <CarouselSourceDialog
                    open
                    onOpenChange={(open) => {
                        if (!open) setCarousel(null);
                    }}
                    onPick={carousel.place}
                />
            ) : null}
        </div>
    );
});

export default EmailCanvas;
