import { useState } from 'react';
import { StaleLine } from '@/components/StaleLine';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton, SkeletonCard } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import type { ListFilters } from '../api';
import { IncidentsCard } from '../incidents/IncidentsCard';
import { useStatusClock } from '../statusClock';
import { ActionsCard, TransfersCard } from './ActionsCard';
import { useInboxNow } from './api';
import { HandOverDialog } from './HandOverDialog';
import { type Figure, figureFilters, type NowPerson } from './now';
import { PeopleCard } from './PeopleCard';
import { AiCard, TeamsCard, WatchCard } from './SideCards';
import { WaitingCard } from './WaitingCard';

/**
 * La pestaña «Ahora» de Conversaciones (0.88.0, docs/diseno/equipo-en-orden.md §5): si hay que hacer algo en este momento, y a la mano para
 * hacerlo. Quién espera, qué atiende la IA y quién atiende; cada cifra abre esos mismos chats en la lista (`onShow`). La ve quien ve
 * todos los chats, si atienden dos personas o más.
 */
export function NowTab({ onShow }: { onShow: (filters: Partial<ListFilters>) => void }) {
    const { workspace } = useWorkspace();
    const query = useInboxNow(workspace.id);
    const now = query.data;
    // Los tiempos se cuentan con el reloj del hub: el del aparato puede ir corrido.
    const clock = useStatusClock(now === undefined ? 0 : Date.parse(now.at) - query.dataUpdatedAt);
    const [handing, setHanding] = useState<NowPerson | null>(null);
    const show = (figure: Figure) => onShow(figureFilters(figure));
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (now === undefined) {
        return (
            <div className="igr:space-y-4" aria-busy>
                <Skeleton className="igr:h-16 igr:w-full igr:rounded-xl" />
                <div className={COLUMNS}>
                    <SkeletonCard lines={6} />
                    <SkeletonCard lines={6} />
                </div>
            </div>
        );
    }
    return (
        <div className="igr:space-y-4">
            <StaleLine query={query} className="igr:mb-0" />
            <IncidentsCard onShow={onShow} />
            <ActionsCard now={now} clock={clock} onShow={show} onHandOver={setHanding} />
            <TransfersCard transfers={now.transfers} clock={clock} />
            <div className={COLUMNS}>
                <div className="igr:min-w-0 igr:space-y-4">
                    <WaitingCard now={now} clock={clock} onShow={show} />
                    <AiCard ai={now.ai} onShow={show} />
                </div>
                <div className="igr:min-w-0 igr:space-y-4">
                    <PeopleCard now={now} clock={clock} onShow={show} onHandOver={setHanding} />
                    <TeamsCard teams={now.teams} clock={clock} onShow={show} />
                    <WatchCard watch={now.watch} />
                </div>
            </div>
            {handing !== null ? (
                <HandOverDialog
                    key={handing.id}
                    from={handing}
                    now={now}
                    clock={clock}
                    onChoose={() => {
                        setHanding(null);
                        show({ of: 'open', person: handing });
                    }}
                    onClose={() => setHanding(null)}
                />
            ) : null}
        </div>
    );
}

const COLUMNS = 'igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]';
