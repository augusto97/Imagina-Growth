import { Lock, Sparkles, Star, type LucideIcon } from 'lucide-react';
import { createContext, useContext, type CSSProperties, type ReactNode } from 'react';
import type { IconTone } from '@/components/ui/icon-tile';
import { cn } from '@/lib/cn';
import { WA_BAR, WA_CHAT, WA_FAINT, WA_LINK, WA_OWN, WA_SURFACE } from '@/features/templates/waColors';
import { CANVAS_H, CANVAS_W, sampleAmount, type ShowcaseVariant } from './scenes';

/*
 * Las piezas de las maquetas de Estrategias (`Scenes.tsx`): un lienzo fijo de 320 × 144 que `Showcase` escala al ancho
 * de la tarjeta o de la hoja, así cada escena se dibuja una vez con medidas fijas. Todo con los tokens del panel (claro
 * y oscuro), salvo lo de WhatsApp, que imita sus colores a propósito como `MessageMock` (no cambian con el modo oscuro:
 * es lo que verá la persona en su teléfono). Sin imágenes ni marcas reales. Las piezas solo de tienda (carrito, precio,
 * pedido) llevan `data-part` para las pruebas: con la variante de servicios no se pintan.
 */

export interface ShowcaseScope {
    variant: ShowcaseVariant;
    currency: string;
    locale: string;
    /** El nombre del negocio (encabezado del chat, el mapa). */
    business: string;
    tone: IconTone;
    /** El ícono de la estrategia o de la herramienta (lo que dispara el mensaje, el mosaico de la escena). */
    icon: LucideIcon;
    /** El cupón que se ve (0.84.0): su porcentaje, 0 si no da uno o null si no es un porcentaje. */
    percent: number | null;
}

const ScopeContext = createContext<ShowcaseScope>({ variant: 'store', currency: 'COP', locale: 'es-CO', business: '', tone: 'indigo', icon: Sparkles, percent: 10 });

export const ScopeProvider = ScopeContext.Provider;

export function useScope(): ShowcaseScope {
    return useContext(ScopeContext);
}

/** Un monto de ejemplo en la moneda del negocio, sin decimales (es una maqueta). */
export function useMoney(): (cop: number) => string {
    const { currency, locale } = useScope();
    return (cop: number) => {
        const amount = sampleAmount(cop, currency);
        try {
            return new Intl.NumberFormat(locale, { style: 'currency', currency, maximumFractionDigits: 0 }).format(amount);
        } catch {
            return `${currency} ${amount}`;
        }
    };
}

export function useNumber(): (n: number) => string {
    const { locale } = useScope();
    return (n: number) => new Intl.NumberFormat(locale).format(n);
}

/* Tonos: el fondo del escenario y los mosaicos pequeños, con las clases escritas completas para que Tailwind las vea. */

export const STAGE: Record<IconTone, string> = {
    indigo: 'igr:bg-indigo-50 igr:dark:bg-indigo-400/[0.07]',
    violet: 'igr:bg-violet-50 igr:dark:bg-violet-400/[0.07]',
    sky: 'igr:bg-sky-50 igr:dark:bg-sky-400/[0.07]',
    emerald: 'igr:bg-emerald-50 igr:dark:bg-emerald-400/[0.07]',
    amber: 'igr:bg-amber-50 igr:dark:bg-amber-400/[0.07]',
    rose: 'igr:bg-rose-50 igr:dark:bg-rose-400/[0.07]',
    teal: 'igr:bg-teal-50 igr:dark:bg-teal-400/[0.07]',
    orange: 'igr:bg-orange-50 igr:dark:bg-orange-400/[0.07]',
    slate: 'igr:bg-muted/70',
    brand: 'igr:bg-brand-soft/70',
};

const TILE: Record<IconTone, string> = {
    indigo: 'igr:bg-indigo-100 igr:text-indigo-700 igr:dark:bg-indigo-400/15 igr:dark:text-indigo-300',
    violet: 'igr:bg-violet-100 igr:text-violet-700 igr:dark:bg-violet-400/15 igr:dark:text-violet-300',
    sky: 'igr:bg-sky-100 igr:text-sky-700 igr:dark:bg-sky-400/15 igr:dark:text-sky-300',
    emerald: 'igr:bg-emerald-100 igr:text-emerald-700 igr:dark:bg-emerald-400/15 igr:dark:text-emerald-300',
    amber: 'igr:bg-amber-100 igr:text-amber-700 igr:dark:bg-amber-400/15 igr:dark:text-amber-300',
    rose: 'igr:bg-rose-100 igr:text-rose-700 igr:dark:bg-rose-400/15 igr:dark:text-rose-300',
    teal: 'igr:bg-teal-100 igr:text-teal-700 igr:dark:bg-teal-400/15 igr:dark:text-teal-300',
    orange: 'igr:bg-orange-100 igr:text-orange-700 igr:dark:bg-orange-400/15 igr:dark:text-orange-300',
    slate: 'igr:bg-muted igr:text-muted-foreground',
    brand: 'igr:brand-gradient igr:text-primary-foreground',
};

/** Una caja con posición absoluta en el lienzo (medidas del lienzo). */
export function At({ x, y, w, h, className, style, children }: { x: number; y: number; w?: number; h?: number; className?: string; style?: CSSProperties; children?: ReactNode }) {
    return (
        <div className={cn('igr:absolute', className)} style={{ left: x, top: y, width: w, height: h, ...style }}>
            {children}
        </div>
    );
}

/** Una línea de texto de relleno. */
export function Bar({ w, h = 4, className }: { w: number | string; h?: number; className?: string }) {
    return <div className={cn('igr:shrink-0 igr:rounded-full igr:bg-foreground/10', className)} style={{ width: w, height: h }} />;
}

/** Un ícono de Lucide a la medida del lienzo. */
export function Ico({ icon: Icon, size = 8, className, stroke = 2.2 }: { icon: LucideIcon; size?: number; className?: string; stroke?: number }) {
    return <Icon className={cn('igr:shrink-0', className)} style={{ width: size, height: size }} strokeWidth={stroke} />;
}

/** Un mosaico pequeño con el tono de la estrategia (o el que se pida). */
export function Tile({ icon, size = 14, tone, className }: { icon?: LucideIcon; size?: number; tone?: IconTone; className?: string }) {
    const scope = useScope();
    return (
        <span className={cn('igr:inline-flex igr:shrink-0 igr:items-center igr:justify-center igr:rounded-[4px]', TILE[tone ?? scope.tone], className)} style={{ width: size, height: size }}>
            <Ico icon={icon ?? scope.icon} size={Math.round(size * 0.55)} />
        </span>
    );
}

const SHADOW = 'igr:shadow-[0_6px_18px_-8px_rgb(30_27_75/0.28)] igr:dark:shadow-[0_6px_18px_-8px_rgb(0_0_0/0.6)]';

/** Una tarjeta del panel (fondo de tarjeta, borde y sombra corta). */
export function Card({ x, y, w, h, className, children }: { x: number; y: number; w: number; h?: number; className?: string; children?: ReactNode }) {
    return (
        <At x={x} y={y} w={w} h={h} className={cn('igr:rounded-[7px] igr:border igr:border-border igr:bg-card', SHADOW, className)}>
            {children}
        </At>
    );
}

/** Una ventana del navegador: los tres puntos, la barra de la dirección y el cuerpo (`children`, en posición absoluta). */
export function Browser({ x, y, w, h, children, className }: { x: number; y: number; w: number; h: number; children?: ReactNode; className?: string }) {
    return (
        <At x={x} y={y} w={w} h={h} className={cn('igr:overflow-hidden igr:rounded-[7px] igr:border igr:border-border igr:bg-card', SHADOW, className)}>
            <div className="igr:flex igr:h-[13px] igr:items-center igr:gap-[3px] igr:border-b igr:border-border igr:bg-muted/70 igr:px-[6px]">
                <span className="igr:size-[4px] igr:rounded-full igr:bg-foreground/15" />
                <span className="igr:size-[4px] igr:rounded-full igr:bg-foreground/15" />
                <span className="igr:size-[4px] igr:rounded-full igr:bg-foreground/15" />
                <span className="igr:mx-auto igr:flex igr:h-[7px] igr:w-[38%] igr:items-center igr:gap-[2px] igr:rounded-full igr:bg-card igr:px-[3px]">
                    <Ico icon={Lock} size={4} className="igr:text-muted-foreground" />
                    <Bar w="60%" h={2.5} />
                </span>
            </div>
            <div className="igr:relative" style={{ height: h - 13 }}>
                {children}
            </div>
        </At>
    );
}

const HUES = [22, 205, 152, 330, 45, 265];

/** La foto de un producto: un degradado con una silueta suave (sin imágenes). */
export function ProductImage({ hue = 0, className, style }: { hue?: number; className?: string; style?: CSSProperties }) {
    const h = HUES[hue % HUES.length];
    return (
        <div
            className={cn('igr:relative igr:overflow-hidden igr:rounded-[4px]', className)}
            style={{ background: `linear-gradient(140deg, hsl(${h} 75% 88%), hsl(${h} 55% 72%))`, ...style }}
        >
            <div className="igr:absolute igr:inset-x-[28%] igr:top-[26%] igr:bottom-[18%] igr:rounded-[35%] igr:bg-white/55" />
        </div>
    );
}

/** Un precio de ejemplo (solo tienda). */
export function Price({ cop, className }: { cop: number; className?: string }) {
    const money = useMoney();
    const { variant } = useScope();
    if (variant === 'services') {
        return null;
    }
    return (
        <span data-part="price" className={cn('igr:font-semibold igr:tabular-nums', className)}>
            {money(cop)}
        </span>
    );
}

/** Un producto de la tienda: foto, nombre de relleno y precio. */
export function Product({ hue, cop, w, imageH }: { hue: number; cop: number; w: number; imageH: number }) {
    return (
        <div className="igr:flex igr:flex-col igr:gap-[3px]" style={{ width: w }}>
            <ProductImage hue={hue} style={{ height: imageH }} />
            <Bar w="80%" h={3} />
            <Price cop={cop} className="igr:text-[5.5px] igr:leading-none igr:text-foreground" />
        </div>
    );
}

/**
 * La página de fondo del sitio: tienda (portada y productos con precio) o servicios (portada con botón y tres
 * servicios). `w` y `h` son las del cuerpo del navegador. `dim` la oscurece (debajo de un popup).
 */
export function SiteBody({ w, h, dim = false, products = 4 }: { w: number; h: number; dim?: boolean; products?: number }) {
    const { variant } = useScope();
    const pad = 9;
    const inner = w - pad * 2;
    const gap = 6;
    const tileW = (inner - gap * (products - 1)) / products;
    return (
        <div className="igr:absolute igr:inset-0 igr:overflow-hidden" style={{ width: w, height: h }}>
            <div className="igr:flex igr:items-center igr:justify-between igr:px-[9px] igr:pt-[6px]">
                <div className="igr:flex igr:items-center igr:gap-[4px]">
                    <span className="igr:size-[7px] igr:rounded-[2px] igr:bg-primary/70" />
                    <Bar w={22} h={3.5} className="igr:bg-foreground/20" />
                </div>
                <div className="igr:flex igr:items-center igr:gap-[5px]">
                    <Bar w={12} h={2.5} />
                    <Bar w={12} h={2.5} />
                    <Bar w={12} h={2.5} />
                    {variant === 'store' ? <span data-part="cart" className="igr:size-[6px] igr:rounded-[2px] igr:border igr:border-foreground/25" /> : null}
                </div>
            </div>
            {variant === 'store' ? (
                <>
                    <div className="igr:mx-[9px] igr:mt-[7px] igr:flex igr:h-[34px] igr:items-center igr:justify-between igr:rounded-[5px] igr:bg-muted igr:px-[9px]">
                        <div className="igr:flex igr:flex-col igr:gap-[3px]">
                            <Bar w={58} h={4.5} className="igr:bg-foreground/25" />
                            <Bar w={40} h={3} />
                            <span className="igr:mt-[2px] igr:h-[7px] igr:w-[26px] igr:rounded-[3px] igr:bg-foreground/80" />
                        </div>
                        <ProductImage hue={4} style={{ width: 44, height: 26 }} />
                    </div>
                    <div className="igr:mx-[9px] igr:mt-[7px] igr:flex" style={{ gap }}>
                        {Array.from({ length: products }, (_, i) => (
                            <Product key={i} hue={i} cop={[89900, 129900, 59900, 149900, 74900][i % 5] ?? 89900} w={tileW} imageH={Math.max(24, h - 76)} />
                        ))}
                    </div>
                </>
            ) : (
                <>
                    <div className="igr:mx-[9px] igr:mt-[8px] igr:flex igr:items-center igr:justify-between igr:gap-[8px]">
                        <div className="igr:flex igr:flex-col igr:gap-[3px]">
                            <Bar w={70} h={5} className="igr:bg-foreground/25" />
                            <Bar w={56} h={5} className="igr:bg-foreground/25" />
                            <Bar w={62} h={3} />
                            <span className="igr:mt-[3px] igr:h-[8px] igr:w-[34px] igr:rounded-[3px] igr:bg-primary/80" />
                        </div>
                        <div className="igr:h-[34px] igr:flex-1 igr:rounded-[5px] igr:bg-gradient-to-br igr:from-emerald-200/70 igr:to-sky-200/70 igr:dark:from-emerald-400/25 igr:dark:to-sky-400/25" style={{ maxWidth: 70 }} />
                    </div>
                    <div className="igr:mx-[9px] igr:mt-[9px] igr:flex" style={{ gap }}>
                        {Array.from({ length: 3 }, (_, i) => (
                            <div key={i} className="igr:flex igr:flex-1 igr:flex-col igr:gap-[3px] igr:rounded-[5px] igr:border igr:border-border igr:p-[5px]">
                                <span className="igr:size-[8px] igr:rounded-full igr:bg-primary/25" />
                                <Bar w="70%" h={3} className="igr:bg-foreground/20" />
                                <Bar w="90%" h={2.5} />
                            </div>
                        ))}
                    </div>
                </>
            )}
            {dim ? <div className="igr:absolute igr:inset-0 igr:bg-slate-900/25 igr:dark:bg-black/40" /> : null}
        </div>
    );
}

/* WhatsApp: colores fijos a propósito (los de la app). */

function initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);
    return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase() || '·';
}

/** El celular con el chat de WhatsApp del negocio. Sale por abajo del lienzo (`h` mayor que lo que se ve). */
export function Phone({ x, y, w = 116, h = 160, title, children }: { x: number; y: number; w?: number; h?: number; title?: string; children?: ReactNode }) {
    const { business } = useScope();
    const name = title ?? business;
    return (
        <At x={x} y={y} w={w} h={h} className={cn('igr:overflow-hidden igr:rounded-[15px] igr:border-[3.5px] igr:border-slate-900 igr:bg-slate-900 igr:dark:border-slate-600', SHADOW)}>
            <div className={cn('igr:flex igr:h-[20px] igr:items-center igr:gap-[4px] igr:px-[5px]', WA_BAR)}>
                <span className="igr:grid igr:size-[11px] igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-white/25 igr:text-[4.5px] igr:font-semibold">{initials(name)}</span>
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:truncate igr:text-[6px] igr:leading-[7px] igr:font-semibold">{name}</p>
                    <span className="igr:mt-[1.5px] igr:block igr:h-[2.5px] igr:w-[26px] igr:rounded-full igr:bg-white/45" />
                </div>
            </div>
            <div className={cn('igr:flex igr:h-full igr:flex-col igr:gap-[3px] igr:p-[5px]', WA_CHAT)}>{children}</div>
        </At>
    );
}

/** Una burbuja del chat: del negocio (blanca, a la izquierda) o del cliente (verde, a la derecha). */
export function Bubble({ from = 'business', time, children, className, ai = false, aiLabel }: { from?: 'business' | 'customer'; time?: string; children: ReactNode; className?: string; ai?: boolean; aiLabel?: string }) {
    return (
        <div
            className={cn(
                'igr:max-w-[90%] igr:px-[5px] igr:py-[3.5px] igr:text-[5.8px] igr:leading-[8px] igr:shadow-[0_0.5px_0.6px_rgb(0_0_0/0.14)]',
                from === 'business' ? cn('igr:self-start igr:rounded-[6px] igr:rounded-tl-[1.5px]', WA_SURFACE) : cn('igr:self-end igr:rounded-[6px] igr:rounded-tr-[1.5px]', WA_OWN),
                className,
            )}
        >
            {ai && aiLabel ? (
                <span className="igr:mb-[2px] igr:flex igr:items-center igr:gap-[2px] igr:text-[4.6px] igr:font-semibold igr:text-[#5b4bd8] igr:dark:text-[#b3a8ff]">
                    <Ico icon={Sparkles} size={5} />
                    {aiLabel}
                </span>
            ) : null}
            {children}
            {time ? <span className={cn('igr:float-right igr:mt-[2px] igr:ml-[5px] igr:text-[4.3px] igr:leading-[6px]', from === 'business' ? WA_FAINT : 'igr:text-[#667781] igr:dark:text-white/60')}>{time}</span> : null}
        </div>
    );
}

/** Los botones de respuesta rápida debajo de un mensaje del negocio. */
export function WaButtons({ labels }: { labels: string[] }) {
    return (
        <div className="igr:flex igr:w-[90%] igr:flex-col igr:gap-[2px] igr:self-start">
            {labels.map((label) => (
                <span key={label} className={cn('igr:block igr:truncate igr:rounded-[5px] igr:py-[3px] igr:text-center igr:text-[5.6px] igr:leading-[7px] igr:font-medium igr:shadow-[0_0.5px_0.6px_rgb(0_0_0/0.14)]', WA_SURFACE, WA_LINK)}>
                    {label}
                </span>
            ))}
        </div>
    );
}

/** Lo que dispara un mensaje (una tarjeta pequeña con su ícono). */
export function Note({ x, y, w, icon, title, sub, tone }: { x: number; y: number; w: number; icon?: LucideIcon; title: string; sub?: string; tone?: IconTone }) {
    return (
        <Card x={x} y={y} w={w} className="igr:flex igr:items-center igr:gap-[5px] igr:p-[6px]">
            <Tile icon={icon} size={15} tone={tone} />
            <div className="igr:min-w-0">
                <p className="igr:text-[6.2px] igr:leading-[8px] igr:font-semibold igr:text-foreground">{title}</p>
                {sub ? <p className="igr:mt-[1px] igr:text-[5.2px] igr:leading-[7px] igr:text-muted-foreground">{sub}</p> : null}
            </div>
        </Card>
    );
}

/** Una flecha punteada de un punto a otro, con una curva suave (`bend`). */
export function Arrow({ from, to, bend = 0, className }: { from: [number, number]; to: [number, number]; bend?: number; className?: string }) {
    const [x1, y1] = from;
    const [x2, y2] = to;
    const cx = (x1 + x2) / 2;
    const cy = (y1 + y2) / 2 + bend;
    const angle = Math.atan2(y2 - cy, x2 - cx);
    const head = 3.2;
    const a1 = angle + Math.PI * 0.8;
    const a2 = angle - Math.PI * 0.8;
    return (
        <svg className={cn('igr:pointer-events-none igr:absolute igr:inset-0 igr:text-foreground/30', className)} width={CANVAS_W} height={CANVAS_H} viewBox={`0 0 ${CANVAS_W} ${CANVAS_H}`} fill="none">
            <circle cx={x1} cy={y1} r={1.6} fill="currentColor" />
            <path d={`M ${x1} ${y1} Q ${cx} ${cy} ${x2} ${y2}`} stroke="currentColor" strokeWidth={0.9} strokeDasharray="2.2 2.2" strokeLinecap="round" />
            <path
                d={`M ${x2 + Math.cos(a1) * head} ${y2 + Math.sin(a1) * head} L ${x2} ${y2} L ${x2 + Math.cos(a2) * head} ${y2 + Math.sin(a2) * head}`}
                stroke="currentColor"
                strokeWidth={0.9}
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    );
}

/** Cinco estrellas (las `filled` primeras, llenas). */
export function Stars({ size = 6, filled = 5, className }: { size?: number; filled?: number; className?: string }) {
    return (
        <span className={cn('igr:inline-flex igr:items-center igr:gap-[1px]', className)}>
            {Array.from({ length: 5 }, (_, i) => (
                <Star key={i} className={i < filled ? 'igr:fill-amber-400 igr:text-amber-400' : 'igr:fill-foreground/10 igr:text-foreground/10'} style={{ width: size, height: size }} strokeWidth={0} />
            ))}
        </span>
    );
}

const AVATAR = ['igr:bg-rose-200 igr:text-rose-800', 'igr:bg-sky-200 igr:text-sky-800', 'igr:bg-amber-200 igr:text-amber-800', 'igr:bg-emerald-200 igr:text-emerald-800', 'igr:bg-violet-200 igr:text-violet-800'];

/** Una persona de ejemplo: un círculo con sus iniciales. */
export function Avatar({ name, size = 12, index = 0, className }: { name: string; size?: number; index?: number; className?: string }) {
    return (
        <span
            className={cn('igr:grid igr:shrink-0 igr:place-items-center igr:rounded-full igr:font-semibold igr:ring-1 igr:ring-card', AVATAR[index % AVATAR.length], className)}
            style={{ width: size, height: size, fontSize: size * 0.4 }}
        >
            {initials(name)}
        </span>
    );
}

/** Un botón lleno del sitio o del panel (color de la marca). */
export function Cta({ children, className }: { children: ReactNode; className?: string }) {
    return <span className={cn('igr:block igr:truncate igr:rounded-[4px] igr:bg-primary igr:px-[5px] igr:py-[3px] igr:text-center igr:text-[5.6px] igr:leading-[7px] igr:font-semibold igr:text-primary-foreground', className)}>{children}</span>;
}

/** Un campo de formulario con su texto de ejemplo. */
export function Field({ children, className }: { children: ReactNode; className?: string }) {
    return <span className={cn('igr:block igr:truncate igr:rounded-[4px] igr:border igr:border-border igr:bg-card igr:px-[5px] igr:py-[2.5px] igr:text-[5.4px] igr:leading-[7px] igr:text-muted-foreground', className)}>{children}</span>;
}

/** Una pastilla pequeña (estado, etiqueta). */
export function Pill({ children, className }: { children: ReactNode; className?: string }) {
    return <span className={cn('igr:inline-flex igr:items-center igr:gap-[2px] igr:rounded-full igr:px-[4px] igr:py-[1.5px] igr:text-[4.8px] igr:leading-[6px] igr:font-semibold', className)}>{children}</span>;
}
