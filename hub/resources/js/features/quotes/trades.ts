import { Bug, Grid2x2, GraduationCap, Hammer, MonitorSmartphone, PaintRoller, ReceiptText, SprayCan, Sprout, Truck, UtensilsCrossed, type LucideIcon } from 'lucide-react';
import type { IconTone } from '@/components/ui/icon-tile';

/**
 * Cómo se ve cada oficio en «Empieza con tu oficio» (0.84.0): un ícono y un tono, por la clave de su plantilla (`QuoteTemplates` del
 * hub). El emoji que manda el hub ya no se usa aquí; los de cada pregunta y opción los elige el negocio y siguen en su página.
 */
const TRADES: Record<string, { icon: LucideIcon; tone: IconTone }> = {
    pintura: { icon: PaintRoller, tone: 'violet' },
    limpieza: { icon: SprayCan, tone: 'sky' },
    pisos: { icon: Grid2x2, tone: 'amber' },
    jardineria: { icon: Sprout, tone: 'emerald' },
    mudanzas: { icon: Truck, tone: 'orange' },
    fumigacion: { icon: Bug, tone: 'rose' },
    diseno_web: { icon: MonitorSmartphone, tone: 'indigo' },
    catering: { icon: UtensilsCrossed, tone: 'teal' },
    reparaciones: { icon: Hammer, tone: 'slate' },
    clases: { icon: GraduationCap, tone: 'violet' },
};

/** El ícono de un oficio; una plantilla que esta versión no conoce lleva el de una cotización. */
export function tradeLook(key: string): { icon: LucideIcon; tone: IconTone } {
    return TRADES[key] ?? { icon: ReceiptText, tone: 'slate' };
}
