import { type LucideIcon, ShoppingBag, Target, Users } from 'lucide-react';
import type { IconTone } from '@/components/ui/icon-tile';
import type { BaseSource } from './api';

/** El ícono y el color de cada fuente, los mismos en la tarjeta y en el asistente. */
export const SOURCE_LOOK: Record<BaseSource, { icon: LucideIcon; tone: IconTone }> = {
    contacts: { icon: Users, tone: 'indigo' },
    leads: { icon: Target, tone: 'violet' },
    orders: { icon: ShoppingBag, tone: 'amber' },
};
