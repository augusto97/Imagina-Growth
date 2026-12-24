import { AtSign } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { HelpTip } from '@/components/ui/help-tip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import type { ConversationDetail } from '../types';
import { showNote } from './noteBus';

/**
 * A quien solo nombraron en el chat (0.88.0): quién lo nombró, quién lo lleva y la nota a un toque. La ayuda dice hasta cuándo puede
 * abrirlo y qué le toca a quien lo lleva, para que nadie busque un botón que aquí no está.
 */
export function GuestBar({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const mention = c.mention;
    if (!mention?.guest) return null;
    const carries = c.assignee?.name ? t('named.guest.carries', { name: c.assignee.name }) : c.team ? t('named.guest.queue', { name: c.team.name }) : t('named.guest.nobody');
    return (
        <div role="note" aria-label={t('named.guest.label')} className="igr:flex igr:min-h-10 igr:items-center igr:gap-2 igr:border-b igr:px-3 igr:py-1 igr:text-support igr:md:px-4">
            <AtSign className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
            {/* Sin ancho, quién lo lleva baja a otro renglón en vez de cortarse; el punto queda en el margen, que no se ve. */}
            <div className="igr:min-w-0 igr:flex-1 igr:overflow-hidden">
                <p className="igr:-ml-3 igr:flex igr:flex-wrap">
                    <span className="igr:pl-3 igr:font-medium igr:break-words igr:text-foreground">{mention.by ? t('named.row', { name: mention.by }) : t('named.guest.label')}</span>{' '}
                    <span className="igr:relative igr:pl-3 igr:text-muted-foreground">
                        <span className="igr:absolute igr:left-1" aria-hidden>
                            ·
                        </span>
                        {carries}
                    </span>
                </p>
            </div>
            <HelpTip
                label={t('named.guest.helpLabel')}
                content={mention.until ? t('named.guest.help', { until: formatDate(mention.until, workspace.locale, workspace.timezone) }) : t('named.guest.helpNoDate')}
            />
            <Button size="sm" variant="ghost" className="igr:h-7 igr:shrink-0 igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10 igr:pointer-coarse:text-support" onClick={() => showNote(c.id, mention.note)}>
                {t('named.goToNote')}
            </Button>
        </div>
    );
}
