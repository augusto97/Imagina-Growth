import { BellOff, CalendarHeart, Gem, type LucideIcon } from 'lucide-react';
import type { Preset } from './api';

const PRESET_ICONS: Record<Preset, LucideIcon> = { high_value_at_risk: Gem, buying_soon: CalendarHeart, disengaged: BellOff };

export function presetIcon(preset: Preset): LucideIcon {
    return PRESET_ICONS[preset];
}
