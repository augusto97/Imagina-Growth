import { Cake, Camera, Crown, Gem, Medal, MessageSquareText, Package, Percent, Ticket, Truck, UserPlus, UserRoundCheck, Wallet, type LucideIcon } from 'lucide-react';
import type { IconTone } from '@/components/ui/icon-tile';
import { cn } from '@/lib/cn';
import { tierTone, type TierTone } from './preview';
import type { FixedReason, RewardKind } from './types';

/* Iconos y colores de Fidelización (0.61.0): los mismos en el asistente, las recompensas y los niveles. */

export const REWARD_ICON: Record<RewardKind, { icon: LucideIcon; tone: IconTone }> = {
    coupon_fixed: { icon: Ticket, tone: 'indigo' },
    coupon_percent: { icon: Percent, tone: 'violet' },
    free_shipping: { icon: Truck, tone: 'sky' },
    free_product: { icon: Package, tone: 'emerald' },
    wallet: { icon: Wallet, tone: 'amber' },
};

export const FIXED_ICON: Record<FixedReason, { icon: LucideIcon; tone: IconTone }> = {
    signup: { icon: UserPlus, tone: 'indigo' },
    birthday: { icon: Cake, tone: 'rose' },
    review: { icon: MessageSquareText, tone: 'sky' },
    review_media: { icon: Camera, tone: 'violet' },
    profile: { icon: UserRoundCheck, tone: 'emerald' },
};

const MEDAL: Record<TierTone, { from: string; to: string; icon: LucideIcon }> = {
    bronze: { from: '#a8643a', to: '#e2a878', icon: Medal },
    silver: { from: '#7c8594', to: '#d5dae2', icon: Medal },
    gold: { from: '#b7860b', to: '#f3cd5c', icon: Crown },
    platinum: { from: '#4b6584', to: '#b8c7da', icon: Crown },
    diamond: { from: '#4f46e5', to: '#a5b4fc', icon: Gem },
};

/** La medalla de un nivel según su lugar (bronce, plata, oro…). */
export function TierMedal({ index, count, size = 'md', className }: { index: number; count: number; size?: 'sm' | 'md' | 'lg'; className?: string }) {
    const m = MEDAL[tierTone(index, count)];
    const Icon = m.icon;
    return (
        <span
            aria-hidden
            className={cn(
                'igr:inline-flex igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:text-white igr:shadow-sm igr:ring-2 igr:ring-white/70 igr:dark:ring-white/10',
                size === 'sm' ? 'igr:size-7' : size === 'lg' ? 'igr:size-11' : 'igr:size-9',
                className,
            )}
            style={{ background: `linear-gradient(135deg, ${m.to}, ${m.from})` }}
        >
            <Icon className={size === 'sm' ? 'igr:size-3.5' : size === 'lg' ? 'igr:size-5' : 'igr:size-4'} strokeWidth={2.25} />
        </span>
    );
}

/** El color de la medalla (para barras y bordes). */
export function tierColor(index: number, count: number): string {
    return MEDAL[tierTone(index, count)].from;
}
