import { Blocks, type LucideIcon, NotebookText, Plug, Workflow, Zap } from 'lucide-react';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import type { AppService } from './apps';

/* Con qué se reconoce cada app: sin su logo, un ícono y un color que son siempre los mismos. El nombre va siempre al lado. */

const MARKS: Record<AppService, { icon: LucideIcon; tone: IconTone }> = {
    zapier: { icon: Zap, tone: 'orange' },
    make: { icon: Blocks, tone: 'violet' },
    n8n: { icon: Workflow, tone: 'rose' },
    notion: { icon: NotebookText, tone: 'slate' },
    other: { icon: Plug, tone: 'sky' },
};

export function AppMark({ service, size }: { service: AppService; size?: 'sm' | 'md' }) {
    const mark = MARKS[service];
    return <IconTile icon={mark.icon} tone={mark.tone} size={size} />;
}
