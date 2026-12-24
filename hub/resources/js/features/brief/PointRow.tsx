import { Bot, CircleDot, Lightbulb, Plug, Rocket, Wallet, Workflow, type LucideIcon } from 'lucide-react';
import { useId, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { Button } from '@/components/ui/button';
import { CARD_ROW } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { cn } from '@/lib/cn';
import { fixHref, inWorkspace } from './api';
import { preloadFixSheet } from './FixHost';
import type { BriefPoint, FixState } from './types';

/** Un punto de un módulo que no está aquí lleva el ícono de reserva. */
const ICONS: Record<string, LucideIcon> = { setup: Plug, money: Wallet, flows: Workflow, strategy: Rocket, agent: Bot, insights: Lightbulb };

/**
 * Un punto de «Para hoy» (0.89.0), igual en el Inicio y en «Pregúntale a la IA»: qué pasa, por qué importa y un botón que dice lo que hace.
 * El color solo marca lo que está perdiendo dinero ahora. El botón abre el arreglo listo (`FixHost`) o, si se arregla en otra pantalla, lleva a ella.
 * Con espacio (la tarjeta de arriba es un `@container`), el botón va a la derecha y la fila queda baja.
 */
export function PointRow({
    point,
    base,
    lead = false,
    onOpen,
    menu,
    className,
}: {
    point: BriefPoint;
    base: string;
    /** El primero de la lista lleva el botón lleno: por ahí se empieza. */
    lead?: boolean;
    onOpen?: () => void;
    menu?: ReactNode;
    className?: string;
}) {
    const { t } = useTranslation();
    const { pathname } = useLocation();
    const title = useId();
    const opensSheet = point.fix.kind !== 'link';
    // Desde el Inicio la hoja suma un paso al historial: cerrarla es volver atrás. Desde otra pantalla, cerrarla deja en el Inicio.
    const state: FixState | undefined = opensSheet && pathname.replace(/\/$/, '') === base ? { fix: true, title: point.title } : undefined;
    const preload = opensSheet ? preloadFixSheet : undefined;
    return (
        <li className={cn(CARD_ROW, 'igr:items-start igr:py-3.5 igr:@2xl:items-center', className)}>
            <IconTile icon={ICONS[point.group] ?? CircleDot} tone={point.urgency === 'losing' ? 'amber' : 'slate'} size="sm" className="igr:mt-0.5 igr:@2xl:mt-0" />
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:items-start igr:gap-2.5 igr:@2xl:flex-row igr:@2xl:items-center igr:@2xl:gap-6">
                <div className="igr:w-full igr:min-w-0 igr:@2xl:flex-1">
                    <p id={title} className="igr:text-body igr:font-medium igr:text-pretty igr:break-words igr:text-foreground">
                        {point.title}
                    </p>
                    {point.why === '' ? null : <p className="igr:mt-0.5 igr:line-clamp-3 igr:text-support igr:break-words igr:text-muted-foreground">{point.why}</p>}
                    {point.requested_by === null ? null : <p className="igr:mt-1 igr:text-support igr:font-medium igr:text-foreground">{t('brief.requestedBy', { name: point.requested_by })}</p>}
                </div>
                <Button asChild size="sm" variant={lead ? 'default' : 'outline'} className="igr:max-w-full igr:shrink-0">
                    <Link
                        to={opensSheet ? fixHref(base, point.key) : inWorkspace(base, point.fix.to)}
                        state={state}
                        aria-describedby={title}
                        onClick={onOpen}
                        onPointerEnter={preload}
                        onFocus={preload}
                    >
                        <span className="igr:truncate">{point.action}</span>
                    </Link>
                </Button>
            </div>
            {menu}
        </li>
    );
}
