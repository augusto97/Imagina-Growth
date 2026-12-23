import { Sparkles } from 'lucide-react';
import { IconTile } from '@/components/ui/icon-tile';
import type { MarkSize } from '@/components/ui/mark-tile';
import { type Service, ServiceMark } from '@/components/ui/service-mark';

const LOGO: Readonly<Record<string, Service>> = { anthropic: 'claude', gemini: 'gemini', openrouter: 'openrouter' };

/** El logo de un proveedor de IA, junto a su nombre. OpenAI no tiene uno exacto: lleva un ícono del mismo tamaño para que la lista quede pareja. */
export function AiProviderMark({ provider, size = 'md' }: { provider: string; size?: MarkSize }) {
    const service = LOGO[provider];
    return service ? <ServiceMark service={service} size={size} /> : <IconTile icon={Sparkles} tone="slate" size={size} />;
}
