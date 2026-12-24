import {
    BedDouble,
    Building2,
    Dumbbell,
    GraduationCap,
    Hammer,
    PaintRoller,
    PawPrint,
    Scale,
    Shirt,
    Sparkles,
    SprayCan,
    Stethoscope,
    Store,
    Toothbrush,
    Utensils,
    Wrench,
    type LucideIcon,
} from 'lucide-react';

/** Los iconos que puede pedir un oficio en `icon` (`resources/kits/*.json`). Uno nuevo se agrega aquí: la prueba de los oficios lee esta lista. */
const ICONS: Record<string, LucideIcon> = {
    toothbrush: Toothbrush,
    sparkles: Sparkles,
    stethoscope: Stethoscope,
    dumbbell: Dumbbell,
    'paw-print': PawPrint,
    shirt: Shirt,
    'spray-can': SprayCan,
    hammer: Hammer,
    utensils: Utensils,
    'bed-double': BedDouble,
    'graduation-cap': GraduationCap,
    building: Building2,
    wrench: Wrench,
    scale: Scale,
    'paint-roller': PaintRoller,
};

export function kitIcon(name: string): LucideIcon {
    return ICONS[name] ?? Store;
}
