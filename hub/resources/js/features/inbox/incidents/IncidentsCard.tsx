import { MessagesSquare } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { ListFilters } from '../api';
import { useIncidents } from './api';
import { IncidentActions, useKnown } from './IncidentActions';
import { incidentFilters } from './IncidentStrip';

/**
 * «Muchos escriben por lo mismo» en «Ahora» (0.93.0, docs/diseno/reglas-y-ritmo.md §4), encima de lo demás: es lo que está llenando la bandeja.
 * Salen también los que ya sabe quien mira, porque aquí se viene a ver cómo va todo; sin ninguno no hay tarjeta.
 */
export function IncidentsCard({ onShow }: { onShow: (filters: Partial<ListFilters>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const incidents = useIncidents(workspace.id).data?.data ?? [];
    const { know, pending } = useKnown();
    if (incidents.length === 0) return null;
    return (
        <Card role="region" aria-label={t('inboxIncidents.title')} className="igr:overflow-hidden">
            <ul className="igr:divide-y">
                {incidents.map((i, n) => (
                    <li key={i.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2.5 igr:px-4 igr:py-3.5 igr:sm:px-5">
                        <MessagesSquare className="igr:size-5 igr:shrink-0 igr:self-start igr:text-warning-icon igr:sm:mt-0.5" aria-hidden />
                        <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                            <p className="igr:text-body igr:font-semibold igr:text-pretty igr:text-foreground">{i.title}</p>
                            <p className="igr:text-support igr:text-pretty igr:text-muted-foreground">
                                {t('inboxIncidents.started', { when: i.started })} · {i.usual === 0 ? t('inboxIncidents.usualNone') : t('inboxIncidents.usual', { count: i.usual })}
                            </p>
                            {i.moment !== null ? (
                                <p className="igr:text-support igr:text-pretty igr:break-words igr:text-foreground">{t('inboxIncidents.says', { text: i.moment.text, until: i.moment.until })}</p>
                            ) : null}
                        </div>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:max-sm:w-full igr:max-sm:pl-8">
                            <IncidentActions incident={i} lead={n === 0} />
                            <Button size="sm" variant="outline" aria-label={t('inboxIncidents.seeLabel', { name: i.name })} onClick={() => onShow(incidentFilters(i))}>
                                {t('inboxIncidents.see')}
                            </Button>
                            {i.known ? null : (
                                <Button size="sm" variant="ghost" aria-label={t('inboxIncidents.knownLabel', { name: i.name })} disabled={pending} onClick={() => know(i)}>
                                    {t('inboxIncidents.known')}
                                </Button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </Card>
    );
}
