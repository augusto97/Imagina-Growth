import { Globe, Store } from 'lucide-react';
import type { SitePlatform } from '@/api/types';
import { IconTile } from '@/components/ui/icon-tile';
import type { MarkSize } from '@/components/ui/mark-tile';
import { ServiceMark } from '@/components/ui/service-mark';
import { isShop, isWordPress } from './logic';

/** El dibujo de una plataforma al elegirla: su logo si lo tenemos; si no, una tienda o una web. */
export function PlatformMark({ platform, size }: { platform: SitePlatform; size?: MarkSize }) {
    if (isWordPress(platform)) return <ServiceMark service={platform === 'woocommerce' ? 'woocommerce' : 'wordpress'} size={size} />;
    return <IconTile icon={isShop(platform) ? Store : Globe} size={size} />;
}
