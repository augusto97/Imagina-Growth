import { X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import type { ListFilters } from '../api';
import { closedChips } from '../outcomes/closedFilter';
import { waitLimit } from './now';

/**
 * Encima de la lista, lo que la recorta cuando se llega desde una cifra de «Ahora» (0.88.0): «Chats de Laura», «Esperan hace más de 15
 * minutos». Cada uno se quita con un toque. A diferencia de los demás filtros no se eligen aquí, así que no van dentro de «Filtros».
 */
export function FigureChips({ filters, onChange }: { filters: ListFilters; onChange: (patch: Partial<ListFilters>) => void }) {
    const { t, i18n } = useTranslation();
    const chips: { key: string; label: string; clear: Partial<ListFilters> }[] = [];
    if (filters.assignee === 'none' && filters.team && filters.teamName) {
        chips.push({ key: 'queue', label: t('inboxNow.filter.queue', { name: filters.teamName }), clear: { assignee: undefined, team: undefined } });
    } else if (filters.assignee) {
        const label = filters.assignee === 'none' ? t('inboxNow.filter.nobody') : filters.assigneeName ? t('inboxNow.filter.of', { name: filters.assigneeName }) : t('inboxNow.filter.ofSomeone');
        chips.push({ key: 'assignee', label, clear: { assignee: undefined, assigneeName: undefined } });
    }
    if (filters.waited) chips.push({ key: 'waited', label: t('inboxNow.filter.waited', { time: waitLimit(filters.waited, t) }), clear: { waited: undefined } });
    if (filters.ai_alone) chips.push({ key: 'ai', label: t('inboxNow.filter.aiAlone'), clear: { ai_alone: undefined } });
    chips.push(...closedChips(filters, t, i18n.language));
    if (chips.length === 0) return null;
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:border-b igr:px-3 igr:py-2 igr:pointer-coarse:gap-3 igr:pointer-coarse:py-3">
            {chips.map(({ key, label, clear }) => (
                <Badge key={key} variant="brand" className="igr:max-w-full igr:gap-1">
                    <span className="igr:truncate">{label}</span>
                    <button
                        type="button"
                        onClick={() => onChange(clear)}
                        aria-label={t('inboxNow.filter.clear', { name: label })}
                        className="igr:relative igr:-mr-1 igr:rounded-sm igr:p-0.5 igr:outline-none igr:after:absolute igr:after:-inset-2 igr:hover:bg-primary/15 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:after:-inset-3"
                    >
                        <X className="igr:size-3" aria-hidden />
                    </button>
                </Badge>
            ))}
        </div>
    );
}
