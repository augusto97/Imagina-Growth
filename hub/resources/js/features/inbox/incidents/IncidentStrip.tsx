import { MessagesSquare, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { ListFilters } from '../api';
import { type Incident, useIncidents } from './api';
import { useKnown } from './IncidentActions';

/** Dos problemas a la vez son dos; con más, los de más personas: lo demás está en «Ahora». */
const SHOWN = 2;

/** «Ver los chats»: justo esos, abiertos y cerrados. Al quitarlo vuelve a las abiertas (`widened`). */
export const incidentFilters = (incident: Pick<Incident, 'id'>): Partial<ListFilters> => ({ status: 'all', widened: true, incident: incident.id });

/**
 * «12 personas escriben porque el cupón NAVIDAD no funciona · Empezó a las 10:40 a. m.» (0.93.0), una línea delgada arriba de la bandeja, sin tapar nada. La
 * cifra se pone al día sola. La X es «Ya lo sé»: para quien la toca no vuelve a salir. `showing`: el que ya se está viendo en la lista, que se
 * explica ahí (`IncidentHead`).
 */
export function IncidentStrip({ showing, onShow, className }: { showing?: string | undefined; onShow: (filters: Partial<ListFilters>) => void; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const incidents = useIncidents(workspace.id, useCan('useInbox')).data?.data ?? [];
    const { know, pending } = useKnown();
    const rows = incidents.filter((i) => !i.known && i.id !== showing).slice(0, SHOWN);
    if (rows.length === 0) return null;
    return (
        // Una región y no `status`: la cifra cambia cada minuto y el lector de pantalla la leería cada vez.
        <section aria-label={t('inboxIncidents.title')} className={cn('igr:shrink-0 igr:divide-y igr:divide-warning-line igr:border-b igr:border-warning-line igr:bg-warning-soft', className)}>
            {rows.map((incident) => (
                <div key={incident.id} className="igr:flex igr:min-h-9 igr:items-center igr:gap-2 igr:py-0.5 igr:pr-1.5 igr:pl-3 igr:text-caption igr:pointer-coarse:min-h-11 igr:md:pl-4">
                    <MessagesSquare className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    <p className="igr:line-clamp-2 igr:min-w-0 igr:flex-1 igr:md:line-clamp-1">
                        <span className="igr:font-medium igr:text-foreground">{incident.title}</span>
                        <span className="igr:text-muted-foreground igr:max-md:hidden"> · {t('inboxIncidents.started', { when: incident.started })}</span>
                    </p>
                    {incident.chats > 0 ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            className="igr:h-7 igr:shrink-0 igr:px-2 igr:text-caption igr:font-medium igr:text-foreground"
                            aria-label={t('inboxIncidents.seeLabel', { name: incident.name })}
                            onClick={() => onShow(incidentFilters(incident))}
                        >
                            {t('inboxIncidents.see')}
                        </Button>
                    ) : null}
                    <Button
                        size="icon"
                        variant="ghost"
                        className="igr:size-7 igr:shrink-0 igr:text-muted-foreground"
                        aria-label={t('inboxIncidents.knownLabel', { name: incident.name })}
                        title={t('inboxIncidents.known')}
                        disabled={pending}
                        onClick={() => know(incident)}
                    >
                        <X aria-hidden />
                    </Button>
                </div>
            ))}
        </section>
    );
}
