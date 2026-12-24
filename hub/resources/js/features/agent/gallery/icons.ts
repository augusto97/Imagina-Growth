import { AppWindow, BookOpen, Contact, FilePen, FileSearch, KanbanSquare, type LucideIcon, Megaphone, Plug, Table2, Ticket, Wrench, Workflow, Zap } from 'lucide-react';
import type { IconTone } from '@/components/ui/icon-tile';

export interface GalleryIcon {
    icon: LucideIcon;
    tone: IconTone;
}

/** El dibujo de cada una: por el `icon` de su archivo (`resources/actions/*.json`) o por su clave, las que no son un archivo. */
export const GALLERY_ICONS: Record<string, GalleryIcon> = {
    sheet_lookup: { icon: FileSearch, tone: 'emerald' },
    sheet_append: { icon: FilePen, tone: 'emerald' },
    mcp: { icon: AppWindow, tone: 'brand' },
    own: { icon: Wrench, tone: 'slate' },
    table: { icon: Table2, tone: 'sky' },
    notebook: { icon: BookOpen, tone: 'slate' },
    zap: { icon: Zap, tone: 'orange' },
    workflow: { icon: Workflow, tone: 'violet' },
    megaphone: { icon: Megaphone, tone: 'rose' },
    board: { icon: KanbanSquare, tone: 'indigo' },
    contact: { icon: Contact, tone: 'amber' },
    ticket: { icon: Ticket, tone: 'amber' },
};

/** Uno que esta versión no conoce no deja la lista en blanco. */
export const galleryIcon = (key: string): GalleryIcon => GALLERY_ICONS[key] ?? { icon: Plug, tone: 'slate' };
