import { AtSign } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Chip } from '@/components/ui/chip';
import { cn } from '@/lib/cn';
import type { ConversationSummary } from '../types';

/* «Te nombraron» en la lista (0.88.0): la ficha que lo avisa y abre la vista, y la marca de la fila. */

/** Se ve mientras falte alguno por ver o con la vista puesta: el mismo botón la quita, como «Te preguntan». */
export function MentionedChip({ active, count, onChange }: { active: boolean; count: number; onChange: (active: boolean) => void }) {
    const { t } = useTranslation();
    if (!active && count === 0) return null;
    return (
        <Chip pressed={active} icon={AtSign} count={count > 0 ? count : undefined} onClick={() => onChange(!active)} className={cn(!active && 'igr:border-primary/35 igr:text-foreground')}>
            {t('named.view')}
        </Chip>
    );
}

/** ¿La fila lo dice? Hasta que abre el chat. Siempre, si lo lleva otra persona o está en «Te nombraron»: es por lo que está en la lista. */
export function marksMention({ mention }: Pick<ConversationSummary, 'mention'>, inView: boolean): boolean {
    return Boolean(mention) && (inView || mention?.guest === true || !mention?.seen);
}

/** «Ana te nombró», sin recuadro. Lo que falta por ver, con el color de la marca, como lo no leído. */
export function MentionRowMark({ c }: { c: Pick<ConversationSummary, 'mention'> }) {
    const { t } = useTranslation();
    if (!c.mention) return null;
    const { by, seen } = c.mention;
    return (
        <span className={cn('igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption', seen ? 'igr:text-muted-foreground' : 'igr:font-medium igr:text-primary')}>
            <AtSign className="igr:size-3.5 igr:shrink-0" aria-hidden />
            <span className="igr:truncate">{by ? t('named.row', { name: by }) : t('named.view')}</span>
        </span>
    );
}
