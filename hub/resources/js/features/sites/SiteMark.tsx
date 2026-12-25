import { Globe, Store } from 'lucide-react';
import type { Site } from '@/api/types';
import { IconTile } from '@/components/ui/icon-tile';
import type { MarkSize } from '@/components/ui/mark-tile';
import { ServiceMark } from '@/components/ui/service-mark';

/** El dibujo de una web conectada (0.95.0): el logo de WordPress o de WooCommerce si tiene el plugin; si no, una tienda o una web cualquiera. */
export function SiteMark({ site, size }: { site: Pick<Site, 'platform' | 'install'>; size?: MarkSize }) {
    if (site.install === 'plugin' && (site.platform === 'woocommerce' || site.platform === 'wordpress')) return <ServiceMark service={site.platform} size={size} />;
    return <IconTile icon={site.platform === 'shopify' || site.platform === 'tiendanube' || site.platform === 'woocommerce' ? Store : Globe} size={size} />;
}
