import { Globe, LayoutDashboard, Megaphone, MessageCircle, MessagesSquare, Users, type LucideIcon } from 'lucide-react';
import { useContext, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { IconTone } from '@/components/ui/icon-tile';
import { itemVisible, navContext, type NavItem } from '@/components/layout/nav';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { strategyStyle } from '../presentation';
import type { StrategySummary } from '../types';
import { ScopeProvider, STAGE, type ShowcaseScope } from './kit';
import { SCENES } from './Scenes';
import { CANVAS_H, CANVAS_W, SAMPLE_PERCENT, strategyScene, strategyVariant, toolScene, toolVariant, type SceneSpec, type ShowcasePlace, type ShowcaseVariant } from './scenes';

/*
 * La vista previa de lo que pone a funcionar una estrategia o una herramienta (0.26.1): una maqueta propia por tipo de
 * escena (`Scenes.tsx`), en miniatura en las tarjetas y grande en la hoja de detalle y el asistente. Es decorativa
 * (`aria-hidden`): el nombre y la promesa ya dicen lo mismo en texto; la versión grande lleva un pie en palabras.
 */

export type ShowcaseSize = 'card' | 'large';

const PLACE_ICON: Record<ShowcasePlace, LucideIcon> = {
    web: Globe,
    whatsapp: MessageCircle,
    chats: MessagesSquare,
    team: Users,
    ads: Megaphone,
    panel: LayoutDashboard,
};

/**
 * El escenario: un lienzo fijo de 320 × 144 escalado al ancho disponible (sin saltos: guarda la proporción desde el
 * primer pintado y se muestra cuando ya midió). En jsdom, sin medidas, se pinta a escala 1.
 */
export function ShowcaseStage({ spec, scope, className, rounded = true }: { spec: SceneSpec; scope: ShowcaseScope; className?: string; rounded?: boolean }) {
    const { t } = useTranslation();
    const ref = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState<number | null>(null);
    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;
        const measure = () => setScale(el.clientWidth > 0 ? el.clientWidth / CANVAS_W : 1);
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    const Scene = SCENES[spec.scene];
    const PlaceIcon = PLACE_ICON[spec.place];
    return (
        <div
            ref={ref}
            aria-hidden
            data-scene={spec.scene}
            data-variant={scope.variant}
            className={cn('igr:relative igr:w-full igr:overflow-hidden igr:select-none', STAGE[scope.tone], rounded && 'igr:rounded-xl', className)}
            style={{ aspectRatio: `${CANVAS_W} / ${CANVAS_H}` }}
        >
            <div
                className="igr:absolute igr:inset-0 igr:text-foreground/[0.08]"
                style={{
                    backgroundImage: 'radial-gradient(currentColor 1px, transparent 1.2px)',
                    backgroundSize: '14px 14px',
                    maskImage: 'radial-gradient(ellipse at 50% 40%, black 30%, transparent 80%)',
                    WebkitMaskImage: 'radial-gradient(ellipse at 50% 40%, black 30%, transparent 80%)',
                }}
            />
            <div
                className="igr:absolute igr:top-0 igr:left-0 igr:origin-top-left"
                style={{ width: CANVAS_W, height: CANVAS_H, transform: `scale(${scale ?? 1})`, visibility: scale === null ? 'hidden' : undefined }}
            >
                <ScopeProvider value={scope}>
                    <Scene spec={spec} />
                </ScopeProvider>
                <span className="igr:absolute igr:top-[9px] igr:left-[10px] igr:flex igr:items-center igr:gap-[3px] igr:rounded-full igr:bg-card/90 igr:px-[5px] igr:py-[2.5px] igr:text-[5.8px] igr:leading-[7px] igr:font-semibold igr:text-foreground igr:shadow-[0_1px_3px_rgb(15_23_42/0.12)] igr:ring-1 igr:ring-border igr:backdrop-blur-sm">
                    <PlaceIcon style={{ width: 6.5, height: 6.5 }} strokeWidth={2.4} className="igr:text-muted-foreground" />
                    {t(`strategies.showcase.place.${spec.place}`)}
                </span>
            </div>
        </div>
    );
}

/** La versión grande: el escenario con su pie («Así le llega a tu cliente por WhatsApp.»). */
function Figure({ spec, scope, size, className }: { spec: SceneSpec; scope: ShowcaseScope; size: ShowcaseSize; className?: string }) {
    const { t } = useTranslation();
    if (size === 'card') {
        return <ShowcaseStage spec={spec} scope={scope} rounded={false} className={className} />;
    }
    return (
        <figure className={className}>
            <ShowcaseStage spec={spec} scope={scope} className="igr:ring-1 igr:ring-border/70" />
            <figcaption className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t(`strategies.showcase.caption.${spec.place}`)}</figcaption>
        </figure>
    );
}

interface ScopeBase {
    currency: string;
    locale: string;
    business: string;
    store: boolean;
}

/**
 * La moneda, el idioma, el nombre y si hay tienda (la misma regla del menú que `useAudience`). Es decorativa: fuera del
 * espacio de trabajo no falla, se pinta con lo de fábrica (pesos colombianos, tienda).
 */
function useScopeBase(store?: boolean): ScopeBase {
    const workspace = useContext(WorkspaceContext)?.workspace;
    return {
        currency: workspace?.currency ?? 'COP',
        locale: workspace?.locale ?? 'es-CO',
        business: workspace?.name ?? '',
        store: store ?? (workspace ? itemVisible({ audience: 'store' }, navContext(workspace)) : true),
    };
}

export interface StrategyShowcaseProps {
    strategy: Pick<StrategySummary, 'key' | 'goal' | 'business_types'>;
    size?: ShowcaseSize;
    className?: string;
    /** El descuento que da (0.84.0): 0, ninguno; null, no es un porcentaje; sin el dato, el de fábrica. */
    percent?: number | null;
}

/** La vista previa de una estrategia del catálogo (tarjeta, hoja de detalle, asistente). */
export function StrategyShowcase({ strategy, size = 'card', className, percent }: StrategyShowcaseProps) {
    const base = useScopeBase();
    const { icon, tone } = strategyStyle(strategy);
    const spec = strategyScene(strategy.key, strategy.goal);
    const variant: ShowcaseVariant = strategyVariant(strategy, { store: base.store });
    const given = percent === undefined ? (spec.percent ?? SAMPLE_PERCENT) : percent;
    return <Figure spec={spec} size={size} className={className} scope={{ variant, tone, icon, currency: base.currency, locale: base.locale, business: base.business, percent: given }} />;
}

export interface ToolShowcaseProps {
    item: Pick<NavItem, 'key' | 'group' | 'audience' | 'icon' | 'tone'>;
    size?: ShowcaseSize;
    className?: string;
    tone?: IconTone;
    /** ¿Hay tienda? Por defecto, lo que dice el espacio de trabajo (la pestaña «Herramientas» pasa el suyo). */
    store?: boolean;
}

/** La vista previa de una herramienta de Estrategias (pestaña «Herramientas»). */
export function ToolShowcase({ item, size = 'card', className, tone, store }: ToolShowcaseProps) {
    const base = useScopeBase(store);
    const spec = toolScene(item.key, item.group);
    const variant = toolVariant(item, { store: base.store });
    return <Figure spec={spec} size={size} className={className} scope={{ variant, tone: tone ?? item.tone ?? 'indigo', icon: item.icon, currency: base.currency, locale: base.locale, business: base.business, percent: spec.percent ?? SAMPLE_PERCENT }} />;
}
